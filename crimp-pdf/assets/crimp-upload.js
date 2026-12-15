/* Capture-phase DOM PDF compression before WordPress uploads + stats recording. */
(function () {
	'use strict';

	const config = window.crimpPdfConfig || {};
	const settings = config.settings || window.crimpSettings || {};
	if (!settings.autoCompress) {
		return;
	}

	const TIMEOUT_MS = 180_000;
	const MIN_SAVING_RATIO = 0.05;
	const STATS_TTL_MS = 120_000;
	const TOAST_AUTO_HIDE_MS = 4000;

	const activeWorkers = new Set();
	const pendingStats = new Map();
	let jobSequence = 0;
	let toastNode = null;
	let toastTextNode = null;
	let toastTimer = null;

	const supportsPopover =
		typeof HTMLElement !== 'undefined' &&
		Object.prototype.hasOwnProperty.call(HTMLElement.prototype, 'popover');

	function isPdf(file) {
		if (!file) return false;
		const name = typeof file.name === 'string' ? file.name : '';
		return file.type === 'application/pdf' || /\.pdf$/i.test(name);
	}

	function formatBytes(bytes) {
		if (bytes < 1024) return `${bytes} B`;
		const units = ['KB', 'MB', 'GB'];
		let value = bytes / 1024;
		let unit = 0;
		while (value >= 1024 && unit < units.length - 1) {
			value /= 1024;
			unit += 1;
		}
		return `${value.toFixed(value >= 10 ? 0 : 1)} ${units[unit]}`;
	}

	function getToastNode() {
		if (toastNode && document.contains(toastNode)) return toastNode;
		toastNode = document.createElement('div');
		toastNode.id = 'crimp-upload-toast';
		toastNode.className = 'crimp-upload-toast';
		toastNode.setAttribute('role', 'status');
		toastNode.setAttribute('aria-live', 'polite');
		toastNode.hidden = true;
		if (supportsPopover) {
			toastNode.setAttribute('popover', 'manual');
		}

		toastTextNode = document.createElement('span');
		toastTextNode.className = 'crimp-upload-toast-text';

		const dismissBtn = document.createElement('button');
		dismissBtn.type = 'button';
		dismissBtn.className = 'crimp-upload-toast-dismiss';
		dismissBtn.setAttribute('aria-label', 'Dismiss notification');
		dismissBtn.textContent = '×';
		if (supportsPopover) {
			dismissBtn.setAttribute('popovertarget', 'crimp-upload-toast');
			dismissBtn.setAttribute('popovertargetaction', 'hide');
		}
		dismissBtn.addEventListener('click', hideToast);

		toastNode.appendChild(toastTextNode);
		toastNode.appendChild(dismissBtn);
		(document.body || document.documentElement).appendChild(toastNode);
		return toastNode;
	}

	function showToast(message, autoHideMs) {
		window.clearTimeout(toastTimer);
		toastTimer = null;
		const node = getToastNode();
		toastTextNode.textContent = message;
		node.hidden = false;
		if (supportsPopover && typeof node.showPopover === 'function') {
			try {
				if (!node.matches(':popover-open')) {
					node.showPopover();
				}
			} catch (err) {
				// Fall back to standard fixed positioning if popover fails.
			}
		}
		if (autoHideMs > 0) {
			toastTimer = window.setTimeout(hideToast, autoHideMs);
		}
	}

	function hideToast() {
		window.clearTimeout(toastTimer);
		toastTimer = null;
		if (!toastNode) return;
		if (supportsPopover && typeof toastNode.hidePopover === 'function') {
			try {
				if (toastNode.matches(':popover-open')) {
					toastNode.hidePopover();
				}
			} catch (err) {
				// Ignore if already closed.
			}
		}
		toastNode.hidden = true;
	}

	function normalizeFilename(name) {
		if (typeof name !== 'string' || !name) return '';
		let base = name.split(/[\\/]/).pop().split(/[?#]/)[0];
		try {
			base = decodeURIComponent(base);
		} catch (err) {
			// Keep raw basename if malformed URI encoding.
		}
		return base
			.toLowerCase()
			.replace(/\.pdf$/i, '')
			.replace(/[^a-z0-9]+/g, '-')
			.replace(/^-+|-+$/g, '');
	}

	function prunePendingStats(now) {
		for (const [key, entry] of pendingStats.entries()) {
			if (now - entry.createdAt > STATS_TTL_MS) {
				pendingStats.delete(key);
			}
		}
	}

	function storePendingStat(filename, originalBytes, compressedBytes, preset) {
		const key = normalizeFilename(filename);
		if (!key) return;
		const now = Date.now();
		prunePendingStats(now);
		pendingStats.set(key, {
			originalBytes,
			compressedBytes,
			preset,
			createdAt: now,
		});
	}

	function consumePendingStat(filename) {
		const key = normalizeFilename(filename);
		if (!key) return null;
		const now = Date.now();
		prunePendingStats(now);
		if (pendingStats.has(key)) {
			const entry = pendingStats.get(key);
			pendingStats.delete(key);
			return entry;
		}
		// Match WordPress wp_unique_filename() suffixes like "-1", "-2".
		const withoutSuffix = key.replace(/-\d+$/, '');
		if (withoutSuffix !== key && pendingStats.has(withoutSuffix)) {
			const entry = pendingStats.get(withoutSuffix);
			pendingStats.delete(withoutSuffix);
			return entry;
		}
		return null;
	}

	function sendStats(attachmentId, filename) {
		const id = Number(attachmentId);
		if (!Number.isInteger(id) || id < 1 || !config.restUrl || !config.nonce) return;
		const stat = consumePendingStat(filename);
		if (!stat) return;

		const url = `${config.restUrl.replace(/\/+$/, '')}/stats/${id}`;
		fetch(url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': config.nonce,
			},
			body: JSON.stringify({
				original_bytes: stat.originalBytes,
				compressed_bytes: stat.compressedBytes,
				preset: stat.preset,
			}),
		}).catch(() => {
			// Background stats failure must not disrupt the upload flow.
		});
	}

	function terminateWorker(worker) {
		if (!worker) return;
		activeWorkers.delete(worker);
		worker.terminate();
	}

	function compressPdf(file) {
		if (!isPdf(file) || typeof Worker === 'undefined' || !config.workerUrl || typeof file.arrayBuffer !== 'function') {
			return Promise.resolve({ file, compressed: false });
		}

		const minBytes = (Number(settings.minSizeKb) || 0) * 1024;
		if (minBytes > 0 && typeof file.size === 'number' && file.size < minBytes) {
			return Promise.resolve({ file, compressed: false, skippedReason: 'min_size' });
		}

		showToast(`Crimp: Compressing ${file.name}…`, 0);

		return new Promise((resolve) => {
			let worker;
			let settled = false;
			const jobId = `crimp-${Date.now()}-${++jobSequence}`;
			let timer = window.setTimeout(() => finish({ file, compressed: false }), TIMEOUT_MS);

			function resetTimer() {
				if (settled) return;
				window.clearTimeout(timer);
				timer = window.setTimeout(() => finish({ file, compressed: false }), TIMEOUT_MS);
			}

			function finish(outcome) {
				if (settled) return;
				settled = true;
				window.clearTimeout(timer);
				terminateWorker(worker);
				resolve(outcome);
			}

			try {
				worker = new Worker(config.workerUrl);
				activeWorkers.add(worker);
			} catch (err) {
				finish({ file, compressed: false });
				return;
			}

			worker.onmessage = (event) => {
				const message = event.data;
				if (!message || message.id !== jobId) return;
				if (message.type === 'progress') {
					resetTimer();
					return;
				}
				if (message.type === 'error') {
					finish({ file, compressed: false });
					return;
				}
				if (message.type !== 'result' || !message.result) return;

				const result = message.result;
				if (result.status === 'skipped_protected') {
					finish({ file, compressed: false, skippedReason: 'protected' });
					return;
				}
				if (result.status !== 'compressed') {
					finish({ file, compressed: false });
					return;
				}

				const output = result.output;
				const validOutput =
					output instanceof ArrayBuffer &&
					output.byteLength > 0 &&
					result.inputBytes === file.size &&
					result.outputBytes === output.byteLength;
				const enoughSaving =
					validOutput &&
					result.inputBytes > 0 &&
					result.outputBytes < result.inputBytes * (1 - MIN_SAVING_RATIO);

				if (!validOutput || !enoughSaving) {
					finish({ file, compressed: false });
					return;
				}

				try {
					const compressedFile = new File([output], file.name, {
						type: 'application/pdf',
						lastModified: file.lastModified || Date.now(),
					});
					const preset = settings.preset || 'balanced';
					storePendingStat(file.name, file.size, compressedFile.size, preset);
					finish({
						file: compressedFile,
						compressed: true,
						originalBytes: file.size,
						compressedBytes: compressedFile.size,
					});
				} catch (err) {
					finish({ file, compressed: false });
				}
			};

			worker.onerror = () => finish({ file, compressed: false });
			worker.onmessageerror = () => finish({ file, compressed: false });

			file.arrayBuffer()
				.then((buffer) => {
					if (settled) return;
					worker.postMessage(
						{
							type: 'compress',
							id: jobId,
							buffer,
							preset: settings.preset || 'balanced',
							stripMeta: settings.stripMeta !== false,
						},
						[buffer]
					);
				})
				.catch(() => finish({ file, compressed: false }));
		});
	}

	async function processFiles(files) {
		const output = [];
		let totalOriginal = 0;
		let totalCompressed = 0;
		let compressedCount = 0;
		let protectedCount = 0;
		let minSizeCount = 0;

		for (const file of files) {
			if (!isPdf(file)) {
				output.push(file);
				continue;
			}
			try {
				const outcome = await compressPdf(file);
				output.push(outcome.file);
				if (outcome.compressed) {
					compressedCount += 1;
					totalOriginal += outcome.originalBytes;
					totalCompressed += outcome.compressedBytes;
				} else if (outcome.skippedReason === 'protected') {
					protectedCount += 1;
				} else if (outcome.skippedReason === 'min_size') {
					minSizeCount += 1;
				}
			} catch (err) {
				output.push(file);
			}
		}

		if (compressedCount > 0 && totalOriginal > 0) {
			const pct = Math.round(((totalOriginal - totalCompressed) / totalOriginal) * 100);
			showToast(
				`Crimp: Saved ${pct}% (${formatBytes(totalOriginal)} → ${formatBytes(totalCompressed)})`,
				TOAST_AUTO_HIDE_MS
			);
		} else if (protectedCount > 0) {
			showToast('Crimp: Protected PDF, ignored.', TOAST_AUTO_HIDE_MS);
		} else if (minSizeCount > 0) {
			showToast(`Crimp: Skipped (under ${settings.minSizeKb} KB).`, TOAST_AUTO_HIDE_MS);
		} else {
			hideToast();
		}

		return output;
	}

	function buildDataTransfer(files, Win) {
		const DT = (Win && Win.DataTransfer) || window.DataTransfer;
		const dt = new DT();
		for (const file of files) {
			dt.items.add(file);
		}
		return dt;
	}

	async function handleFileInputChange(e) {
		const target = e.target;
		if (!target || target.tagName !== 'INPUT' || target.type !== 'file') return;

		if (target._crimpBypass) {
			target._crimpBypass = false;
			return;
		}

		const files = Array.from(target.files || []);
		if (!files.some(isPdf)) return;

		e.stopImmediatePropagation();

		const doc = target.ownerDocument || document;
		const Win = doc.defaultView || window;

		try {
			const processed = await processFiles(files);
			const dt = buildDataTransfer(processed, Win);
			target.files = dt.files;
		} catch (err) {
			hideToast();
		}

		target._crimpBypass = true;
		if (target._valueTracker && typeof target._valueTracker.setValue === 'function') {
			target._valueTracker.setValue('');
		}
		const EventCtor = (Win && Win.Event) || window.Event;
		target.dispatchEvent(new EventCtor('change', { bubbles: true }));
	}

	async function handleFileDrop(e) {
		if (e._crimpBypass) return;
		const dtIn = e.dataTransfer;
		if (!dtIn || !dtIn.files || !dtIn.files.length) return;

		const files = Array.from(dtIn.files);
		if (!files.some(isPdf)) return;

		e.preventDefault();
		e.stopImmediatePropagation();

		const target = e.target;
		if (!target) return;

		const doc = target.ownerDocument || document;
		const Win = doc.defaultView || window;
		let dt = dtIn;

		try {
			const processed = await processFiles(files);
			dt = buildDataTransfer(processed, Win);
		} catch (err) {
			hideToast();
		}

		const DragEventCtor = (Win && Win.DragEvent) || window.DragEvent;
		const newEvent = new DragEventCtor('drop', {
			bubbles: true,
			cancelable: true,
			dataTransfer: dt,
		});
		newEvent._crimpBypass = true;
		target.dispatchEvent(newEvent);
	}

	function bindDocument(doc) {
		if (!doc || doc._crimpBound) return;
		doc._crimpBound = true;
		doc.addEventListener('change', handleFileInputChange, true);
		doc.addEventListener('drop', handleFileDrop, true);
	}

	function bindEditorIframe(iframe) {
		if (!iframe || !iframe.matches || !iframe.matches('iframe[name="editor-canvas"]')) return;
		try {
			if (iframe.contentDocument) {
				bindDocument(iframe.contentDocument);
			}
		} catch (err) {
			// Ignore cross-origin iframes.
		}
		if (!iframe._crimpLoadBound) {
			iframe._crimpLoadBound = true;
			iframe.addEventListener('load', () => {
				try {
					if (iframe.contentDocument) {
						bindDocument(iframe.contentDocument);
					}
				} catch (err) {
					// Ignore cross-origin iframes.
				}
			});
		}
	}

	function observeEditorIframes() {
		document.querySelectorAll('iframe[name="editor-canvas"]').forEach(bindEditorIframe);

		const root = document.body;
		if (!root || typeof MutationObserver === 'undefined') return;

		const observer = new MutationObserver((mutations) => {
			for (const mutation of mutations) {
				for (const node of mutation.addedNodes) {
					if (!node || node.nodeType !== 1) continue;
					if (node.matches('iframe[name="editor-canvas"]')) {
						bindEditorIframe(node);
					} else if (typeof node.querySelectorAll === 'function') {
						node.querySelectorAll('iframe[name="editor-canvas"]').forEach(bindEditorIframe);
					}
				}
			}
		});
		observer.observe(root, { childList: true, subtree: true });
	}

	function hookWpUploaderSuccess() {
		const proto = window.wp && window.wp.Uploader && window.wp.Uploader.prototype;
		if (!proto || typeof proto.success !== 'function' || proto.success.__crimpStatsHooked) return;

		const originalSuccess = proto.success;
		const wrappedSuccess = function (attachment) {
			try {
				if (attachment && typeof attachment.get === 'function') {
					const id = attachment.get('id');
					const filename = attachment.get('filename');
					if (id && filename) {
						sendStats(id, filename);
					}
				}
			} catch (err) {
				// Never interfere with WordPress uploader success handling.
			}
			return originalSuccess.apply(this, arguments);
		};
		wrappedSuccess.__crimpStatsHooked = true;
		proto.success = wrappedSuccess;
	}

	function attachPluploadStats(uploader) {
		if (!uploader || uploader.__crimpStatsAttached || typeof uploader.bind !== 'function') return;
		uploader.__crimpStatsAttached = true;
		uploader.bind('FileUploaded', (up, file, res) => {
			try {
				const raw = res && typeof res.response === 'string' ? res.response.trim() : '';
				if (/^\d+$/.test(raw) && file && file.name) {
					sendStats(parseInt(raw, 10), file.name);
				}
			} catch (err) {
				// Ignore parse errors on non-numeric responses.
			}
		});
	}

	function hookPluploadStats() {
		if (window.uploader) {
			attachPluploadStats(window.uploader);
		}
		const proto = window.plupload && window.plupload.Uploader && window.plupload.Uploader.prototype;
		if (!proto || typeof proto.init !== 'function' || proto.init.__crimpStatsHooked) return;

		const originalInit = proto.init;
		const wrappedInit = function () {
			const result = originalInit.apply(this, arguments);
			attachPluploadStats(this);
			return result;
		};
		wrappedInit.__crimpStatsHooked = true;
		proto.init = wrappedInit;
	}

	function isMediaPostRequest(options) {
		if (!options) return false;
		const method = typeof options.method === 'string' ? options.method.toUpperCase() : 'GET';
		if (method !== 'POST') return false;
		const target = typeof options.path === 'string'
			? options.path
			: (typeof options.url === 'string' ? options.url : '');
		return /(?:^|\/)wp\/v2\/media(?:\/?(?:[?&].*)?)?$/.test(target);
	}

	function hookApiFetchStats() {
		const apiFetch = window.wp && window.wp.apiFetch;
		if (!apiFetch || typeof apiFetch.use !== 'function' || apiFetch.__crimpStatsHooked) return;
		apiFetch.__crimpStatsHooked = true;

		apiFetch.use((options, next) => {
			const result = next(options);
			if (isMediaPostRequest(options) && result && typeof result.then === 'function') {
				result.then((response) => {
					if (response && response.id) {
						const filename =
							response.source_url ||
							(response.media_details && response.media_details.file) ||
							response.slug ||
							'';
						if (filename) {
							sendStats(response.id, filename);
						}
					}
				}).catch(() => {});
			}
			return result;
		});
	}

	function installStatsHooks() {
		hookWpUploaderSuccess();
		hookPluploadStats();
		hookApiFetchStats();
	}

	function init() {
		bindDocument(document);
		observeEditorIframes();
		installStatsHooks();
		if (window.jQuery) {
			window.jQuery(installStatsHooks);
		}
		window.setTimeout(installStatsHooks, 0);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init, { once: true });
	} else {
		init();
	}

	window.addEventListener('pagehide', () => {
		activeWorkers.forEach(terminateWorker);
		activeWorkers.clear();
		hideToast();
	});
})();

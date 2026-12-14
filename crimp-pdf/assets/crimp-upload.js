/* Local PDF compression before WordPress starts its normal upload request. */
(function () {
	'use strict';

	const config = window.crimpPdfConfig || {};
	const settings = config.settings || {};
	const TIMEOUT_MS = 60_000;
	const MIN_SAVING_RATIO = 0.05;
	const activeWorkers = new Set();
	const preparedPluploadFiles = new WeakSet();
	const preparedNativeFiles = new WeakSet();
	const compressedMeta = new WeakMap();
	let statusNode;
	let jobSequence = 0;

	function isPdf(file) {
		if (!file) return false;
		const name = typeof file.name === 'string' ? file.name : '';
		return file.type === 'application/pdf' || /\.pdf$/i.test(name);
	}

	function getStatusNode() {
		if (statusNode && document.contains(statusNode)) return statusNode;

		statusNode = document.createElement('div');
		statusNode.className = 'notice crimp-upload-status';
		statusNode.setAttribute('role', 'status');
		statusNode.setAttribute('aria-live', 'polite');
		statusNode.hidden = true;

		const host = document.querySelector('.media-upload-form, #plupload-upload-ui, .editor-styles-wrapper') || document.body;
		host.insertBefore(statusNode, host.firstChild);
		return statusNode;
	}

	function showStatus(message, saved) {
		const node = getStatusNode();
		node.hidden = false;
		node.classList.toggle('notice-success', Boolean(saved));
		node.classList.toggle('notice-info', !saved);
		node.textContent = message;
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

	function fallback(file, reason) {
		showStatus(reason || 'PDF kept unchanged; upload continues.', false);
		return file;
	}

	function candidateSavingsMessage(inputBytes, candidateBytes) {
		if (!Number.isFinite(inputBytes) || inputBytes < 1 || !Number.isFinite(candidateBytes)) {
			return 'Compression savings could not be verified; original upload continues.';
		}
		if (candidateBytes >= inputBytes) {
			return `Compressed candidate was not smaller (${formatBytes(inputBytes)} → ${formatBytes(candidateBytes)}); original upload continues.`;
		}
		const savedBytes = inputBytes - candidateBytes;
		const savedPercent = ((savedBytes / inputBytes) * 100).toFixed(1);
		return `Only ${savedPercent}% saved (${formatBytes(savedBytes)}); below 5%, original upload continues.`;
	}

	function unchangedReason(result, inputBytes) {
		if (result.status === 'skipped_protected') {
			return 'PDF is signed or protected; original upload continues.';
		}
		if (result.status === 'already_optimal' && result.detail === 'no_supported_changes') {
			return 'No supported streams could be reduced; original upload continues.';
		}
		if (result.status === 'already_optimal' && result.detail === 'below_savings_threshold') {
			return candidateSavingsMessage(inputBytes, result.outputBytes);
		}
		if (result.status === 'failed') {
			return `Crimp could not process this PDF${result.error ? ` (${result.error})` : ''}; original upload continues.`;
		}
		return 'PDF kept unchanged; upload continues.';
	}

	function prepareFiles(files) {
		return files.reduce((pending, file) => pending.then((prepared) =>
			compressPdf(file).then((result) => {
				prepared.push(result);
				return prepared;
			})
		), Promise.resolve([]));
	}

	function terminateWorker(worker) {
		if (!worker) return;
		activeWorkers.delete(worker);
		worker.terminate();
	}

	function compressPdf(file) {
		if (!settings.autoCompress || !isPdf(file)) {
			return Promise.resolve(file);
		}
		if (typeof Worker === 'undefined' || !config.workerUrl || typeof file.arrayBuffer !== 'function') {
			return Promise.resolve(fallback(file, 'PDF kept unchanged; local compression is unavailable. Upload continues.'));
		}

		showStatus('Compressing PDF locally…', false);
		return new Promise((resolve) => {
			let worker;
			let settled = false;
			const jobId = `crimp-${Date.now()}-${++jobSequence}`;
			const timer = window.setTimeout(() => {
				finish(fallback(file, 'PDF kept unchanged; local processing timed out. Upload continues.'));
			}, TIMEOUT_MS);

			function finish(result) {
				if (settled) return;
				settled = true;
				window.clearTimeout(timer);
				terminateWorker(worker);
				resolve(result);
			}

			try {
				worker = new Worker(config.workerUrl);
				activeWorkers.add(worker);
			} catch (error) {
				finish(fallback(file, 'PDF kept unchanged; local compression is unavailable. Upload continues.'));
				return;
			}

			worker.onmessage = (event) => {
				const message = event.data;
				if (!message || message.id !== jobId) return;
				if (message.type === 'progress') {
					if (message.stage === 'initializing' || message.stage === 'compressing') {
						showStatus('Compressing PDF locally…', false);
					}
					return;
				}
				if (message.type === 'error') {
					const reason = message.error && typeof message.error.message === 'string'
						? message.error.message
						: 'Local compression failed.';
					finish(fallback(file, `PDF kept unchanged (${reason}). Upload continues.`));
					return;
				}
				if (message.type !== 'result' || !message.result) return;

				const result = message.result;
				const output = result.output;
				const validOutput = output instanceof ArrayBuffer && output.byteLength > 0 &&
					result.inputBytes === file.size && result.outputBytes === output.byteLength;
				const enoughSaving = validOutput && result.inputBytes > 0 &&
					result.outputBytes < result.inputBytes * (1 - MIN_SAVING_RATIO);
				if (result.status === 'compressed' && !validOutput) {
					finish(fallback(file, 'Compressed output could not be verified; original upload continues.'));
					return;
				}
				if (result.status === 'compressed' && !enoughSaving) {
					finish(fallback(file, candidateSavingsMessage(result.inputBytes, result.outputBytes)));
					return;
				}
				if (result.status !== 'compressed') {
					finish(fallback(file, unchangedReason(result, file.size)));
					return;
				}

				try {
					const compressed = new File([output], file.name, {
						type: 'application/pdf',
						lastModified: file.lastModified || Date.now(),
					});
					compressedMeta.set(compressed, {
						originalBytes: file.size,
						compressedBytes: compressed.size,
						preset: settings.preset || 'balanced',
					});
					const savedBytes = file.size - compressed.size;
					const savedPercent = Math.round((savedBytes / file.size) * 100);
					showStatus(`PDF compressed locally: saved ${formatBytes(savedBytes)} (${savedPercent}%).`, true);
					finish(compressed);
				} catch (error) {
					finish(fallback(file, 'PDF kept unchanged; the browser could not create the compressed file. Upload continues.'));
				}
			};

			worker.onerror = () => finish(fallback(file, 'PDF kept unchanged; local compression failed. Upload continues.'));
			worker.onmessageerror = () => finish(fallback(file, 'PDF kept unchanged; local compression failed. Upload continues.'));

			file.arrayBuffer().then((buffer) => {
				if (settled) return;
				worker.postMessage({
					type: 'compress',
					id: jobId,
					buffer,
					preset: settings.preset || 'balanced',
					stripMeta: settings.stripMeta !== false,
				}, [buffer]);
			}).catch(() => finish(fallback(file, 'PDF kept unchanged; it could not be read locally. Upload continues.')));
		});
	}

	function wrapMediaUtilsTarget(target) {
		if (!target || typeof target.uploadMedia !== 'function' || target.uploadMedia.__crimpWrapped) return;

		const original = target.uploadMedia;
		const wrapped = function (args) {
			if (!settings.autoCompress || !args || !args.filesList) return original.apply(this, arguments);

			const files = Array.from(args.filesList);
			if (!files.some(isPdf)) return original.apply(this, arguments);

			const preparedArgs = Object.assign({}, args, { filesList: files });
			return prepareFiles(files)
				.catch(() => files)
				.then((preparedFiles) => {
					const hasCompressed = preparedFiles.some((file) => compressedMeta.has(file));
					if (!hasCompressed) {
						preparedArgs.filesList = preparedFiles;
						return original.call(this, preparedArgs);
					}
					if (preparedFiles.length === 1) {
						const meta = compressedMeta.get(preparedFiles[0]);
						preparedArgs.filesList = preparedFiles;
						preparedArgs.additionalData = Object.assign({}, preparedArgs.additionalData || {}, {
							crimp_original_bytes: meta.originalBytes,
							crimp_compressed_bytes: meta.compressedBytes,
							crimp_preset: meta.preset,
						});
						return original.call(this, preparedArgs);
					}
					return preparedFiles.reduce((chain, file) => chain.then(() => {
						const meta = compressedMeta.get(file);
						const itemArgs = Object.assign({}, args, { filesList: [file] });
						if (meta) {
							itemArgs.additionalData = Object.assign({}, args.additionalData || {}, {
								crimp_original_bytes: meta.originalBytes,
								crimp_compressed_bytes: meta.compressedBytes,
								crimp_preset: meta.preset,
							});
						}
						return original.call(this, itemArgs);
					}), Promise.resolve());
				});
		};
		wrapped.__crimpWrapped = true;
		target.uploadMedia = wrapped;
	}

	function wrapMediaUtils() {
		const mediaUtils = window.wp && window.wp.mediaUtils;
		if (!mediaUtils) return;
		wrapMediaUtilsTarget(mediaUtils);
		wrapMediaUtilsTarget(mediaUtils.utils);
	}

	function getNativePluploadFile(pluploadFile) {
		if (!pluploadFile) return null;
		if (typeof pluploadFile.getNative === 'function') {
			const nativeFile = pluploadFile.getNative();
			if (nativeFile) return nativeFile;
		}
		const source = typeof pluploadFile.getSource === 'function' ? pluploadFile.getSource() : null;
		if (source && typeof source.getSource === 'function') {
			return source.getSource();
		}
		return source;
	}

	function clearMultipartStats(up) {
		if (!up || !up.settings || !up.settings.multipart_params) return;
		delete up.settings.multipart_params.crimp_original_bytes;
		delete up.settings.multipart_params.crimp_compressed_bytes;
		delete up.settings.multipart_params.crimp_preset;
	}

	function attachPlupload(uploader) {
		if (!uploader || uploader.__crimpUploadAttached || typeof uploader.bind !== 'function') return;
		uploader.__crimpUploadAttached = true;
		uploader.bind('FileUploaded', (up) => clearMultipartStats(up));
		uploader.bind('Error', (up) => clearMultipartStats(up));
		uploader.bind('BeforeUpload', (up, pluploadFile) => {
			if (!settings.autoCompress || !pluploadFile) return;
			const nativeFile = getNativePluploadFile(pluploadFile);
			if (preparedPluploadFiles.has(pluploadFile) || (nativeFile && preparedNativeFiles.has(nativeFile))) {
				preparedPluploadFiles.add(pluploadFile);
				const meta = nativeFile ? compressedMeta.get(nativeFile) : null;
				if (meta && up && up.settings) {
					up.settings.multipart_params = Object.assign({}, up.settings.multipart_params || {}, {
						crimp_original_bytes: meta.originalBytes,
						crimp_compressed_bytes: meta.compressedBytes,
						crimp_preset: meta.preset,
					});
				} else {
					clearMultipartStats(up);
				}
				return;
			}
			if (!isPdf({ name: pluploadFile.name, type: pluploadFile.type }) || !nativeFile || typeof nativeFile.arrayBuffer !== 'function') return;

			// Defer this Plupload item until local compression finishes, then
			// replace it with a native File via Plupload's queue API so mOxie
			// builds a valid transport source.
			if (window.plupload && typeof window.plupload.QUEUED !== 'undefined') {
				pluploadFile.status = window.plupload.QUEUED;
			}
			up.stop();
			compressPdf(nativeFile).catch(() => nativeFile).then((preparedFile) => {
				if (preparedFile !== nativeFile) {
					preparedNativeFiles.add(preparedFile);
					up.removeFile(pluploadFile);
					up.addFile(preparedFile, preparedFile.name);
				} else {
					preparedPluploadFiles.add(pluploadFile);
					if (window.plupload && typeof window.plupload.QUEUED !== 'undefined') {
						pluploadFile.status = window.plupload.QUEUED;
					}
				}
				up.start();
			});
			return false;
		});
	}

	function wrapWpUploader() {
		const prototype = window.wp && window.wp.Uploader && window.wp.Uploader.prototype;
		if (!prototype || typeof prototype.init !== 'function' || prototype.init.__crimpWrapped) return;

		const originalInit = prototype.init;
		const wrappedInit = function () {
			const result = originalInit.apply(this, arguments);
			attachPlupload(this.uploader);
			return result;
		};
		wrappedInit.__crimpWrapped = true;
		prototype.init = wrappedInit;
	}

	function wrapPlupload() {
		const prototype = window.plupload && window.plupload.Uploader && window.plupload.Uploader.prototype;
		if (!prototype || typeof prototype.init !== 'function' || prototype.init.__crimpWrapped) return;

		const originalInit = prototype.init;
		const wrappedInit = function () {
			const result = originalInit.apply(this, arguments);
			attachPlupload(this);
			return result;
		};
		wrappedInit.__crimpWrapped = true;
		prototype.init = wrappedInit;
	}

	function initialize() {
		if (!settings.autoCompress) return;
		wrapMediaUtils();
		wrapPlupload();
		wrapWpUploader();
		// Some screens instantiate their uploaders after this script has run.
		window.setTimeout(() => {
			wrapPlupload();
			wrapWpUploader();
		}, 0);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', initialize, { once: true });
	} else {
		initialize();
	}

	window.addEventListener('pagehide', () => {
		activeWorkers.forEach(terminateWorker);
		activeWorkers.clear();
	});
})();

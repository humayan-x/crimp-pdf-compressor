/* Sequential worker and REST queue for existing PDF attachments. */
(function () {
	'use strict';

	const config = window.crimpPdfConfig || {};
	const settings = config.settings || {};
	const TIMEOUT_MS = 180_000;
	const MIN_SAVING = 0.05;
	const items = Array.isArray(config.items) ? config.items : [];
	let worker = null;
	let workerJobs = 0;
	let paused = false;
	let running = false;
	let skipCurrent = false;
	let currentPhase = '';
	let currentAbort = null;
	let cancelCompression = null;
	let waiters = [];
	let savedBytesTotal = 0;
	let busySingle = false;

	const controls = {
		start: document.getElementById('crimp-bulk-start'),
		pause: document.getElementById('crimp-bulk-pause'),
		resume: document.getElementById('crimp-bulk-resume'),
		skip: document.getElementById('crimp-bulk-skip'),
		progress: document.getElementById('crimp-bulk-progress'),
		message: document.getElementById('crimp-bulk-message'),
		saved: document.getElementById('crimp-bulk-saved'),
		totalSaved: document.getElementById('crimp-total-saved'),
		selectAll: document.getElementById('crimp-select-all'),
	};
	const activePreviewUrls = new Set();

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

	function setMessage(message) {
		if (controls.message) controls.message.textContent = message;
	}

	function setItemStatus(item, status, savings) {
		const row = document.getElementById(`crimp-item-${item.id}`);
		if (!row) {
			const button = document.querySelector(`.crimp-single-compress[data-crimp-id="${item.id}"]`);
			const singleStatus = button && button.nextElementSibling;
			if (singleStatus) singleStatus.textContent = ` ${status}`;
			return;
		}
		const statusCell = row.querySelector('.crimp-item-status');
		const statusText = statusCell && statusCell.querySelector('.crimp-status-text');
		const savingsCell = row.querySelector('.crimp-item-savings');
		if (statusText) statusText.textContent = status;
		else if (statusCell) statusCell.textContent = status;
		const singleStatus = row.querySelector('.crimp-single-status');
		if (singleStatus) singleStatus.textContent = ` ${status}`;
		if (savingsCell && typeof savings === 'string') savingsCell.textContent = savings;
	}

	function setSavedTotal(bytes) {
		savedBytesTotal += bytes;
		if (controls.saved) controls.saved.textContent = formatBytes(savedBytesTotal);
		if (controls.totalSaved) {
			const baseBytes = Number(controls.totalSaved.dataset.crimpBaseBytes) || 0;
			controls.totalSaved.textContent = formatBytes(baseBytes + savedBytesTotal);
		}
	}

	function terminateWorker() {
		if (!worker) return;
		worker.onmessage = null;
		worker.onerror = null;
		worker.onmessageerror = null;
		worker.terminate();
		worker = null;
		workerJobs = 0;
	}

	function getWorker() {
		if (!worker) worker = new Worker(config.workerUrl);
		return worker;
	}

	function compress(file) {
		return new Promise((resolve, reject) => {
			let settled = false;
			let activeWorker;
			const requestId = `crimp-bulk-${Date.now()}-${Math.random().toString(36).slice(2)}`;
			let timer = window.setTimeout(() => finish(new Error('Compression timed out.')), TIMEOUT_MS);

			function resetTimer() {
				if (settled) return;
				window.clearTimeout(timer);
				timer = window.setTimeout(() => finish(new Error('Compression timed out.')), TIMEOUT_MS);
			}

			function finish(error, result) {
				if (settled) return;
				settled = true;
				window.clearTimeout(timer);
				cancelCompression = null;
				if (activeWorker) {
					activeWorker.onmessage = null;
					activeWorker.onerror = null;
					activeWorker.onmessageerror = null;
				}
				if (error) {
					if (worker === activeWorker) terminateWorker();
				} else {
					workerJobs += 1;
				}
				if (error) reject(error);
				else resolve(result);
			}

			try {
				activeWorker = getWorker();
			} catch (error) {
				finish(error);
				return;
			}

			cancelCompression = () => finish(new Error('Skipped by user.'));
			activeWorker.onmessage = (event) => {
				const message = event.data;
				if (!message || message.id !== requestId) return;
				if (message.type === 'progress') {
					resetTimer();
					setMessage(`Compressing ${file.name} locally…`);
				} else if (message.type === 'error') {
					finish(new Error(message.error && message.error.message ? message.error.message : 'Compression failed.'));
				} else if (message.type === 'result' && message.result) {
					finish(null, message.result);
				}
			};
			activeWorker.onerror = () => finish(new Error('The compression worker failed.'));
			activeWorker.onmessageerror = () => finish(new Error('The worker response could not be read.'));

			file.arrayBuffer().then((buffer) => {
				if (settled) return;
				activeWorker.postMessage({
					type: 'compress',
					id: requestId,
					buffer,
					preset: settings.preset || 'balanced',
					stripMeta: settings.stripMeta !== false,
				}, [buffer]);
			}).catch((error) => finish(error));
		});
	}

	function candidateSavingsStatus(inputBytes, candidateBytes) {
		if (!Number.isFinite(inputBytes) || inputBytes < 1 || !Number.isFinite(candidateBytes)) {
			return 'Could not verify compression savings; original unchanged';
		}
		if (candidateBytes >= inputBytes) {
			return `Compressed candidate was not smaller (${formatBytes(inputBytes)} → ${formatBytes(candidateBytes)}); original unchanged`;
		}
		const savedBytes = inputBytes - candidateBytes;
		const savedPercent = ((savedBytes / inputBytes) * 100).toFixed(1);
		return `Only ${savedPercent}% saved (${formatBytes(savedBytes)}); below 5%, original unchanged`;
	}

	function fallbackStatus(result, inputBytes) {
		if (result.status === 'skipped_protected') return 'Protected PDF: unchanged';
		if (result.status === 'already_optimal' && result.detail === 'no_supported_changes') {
			return 'No supported streams could be reduced; original unchanged';
		}
		if (result.status === 'already_optimal' && result.detail === 'below_savings_threshold') {
			return candidateSavingsStatus(inputBytes, result.outputBytes);
		}
		if (result.status === 'already_optimal') return 'Already optimal: unchanged';
		if (result.status === 'failed') {
			return `Compression failed${result.error ? ` (${result.error})` : ''}; original unchanged`;
		}
		if (result.status === 'compressed') return 'Compressed output could not be verified; original unchanged';
		return 'No meaningful savings; unchanged';
	}

	async function markOptimal(item, detail) {
		if (!config.restUrl || !config.nonce || !item || !item.id) return;
		try {
			await fetch(`${config.restUrl}mark-optimal/${item.id}`, {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': config.nonce,
					'X-Crimp-Preset': settings.preset || 'balanced',
				},
				body: JSON.stringify({ detail: detail || 'already_optimal' }),
			});
		} catch (error) {
			// Best-effort status persistence; ignore network errors.
		}
	}

	async function processItem(item, row) {
		if (!item.url || typeof Worker === 'undefined' || !config.workerUrl) {
			setItemStatus(item, 'Could not start local compression; unchanged');
			return { saved: 0, status: 'failed' };
		}

		currentPhase = 'fetch';
		setItemStatus(item, 'Loading PDF…');
		setMessage(`Loading ${item.name}…`);
		currentAbort = new AbortController();
		const fetchTimer = window.setTimeout(() => currentAbort && currentAbort.abort(), TIMEOUT_MS);
		const fetchUrl = `${item.url}${item.url.includes('?') ? '&' : '?'}crimp_cb=${Date.now()}`;
		let response;
		try {
			response = await fetch(fetchUrl, {
				credentials: 'same-origin',
				cache: 'no-store',
				signal: currentAbort.signal,
			});
		} catch (error) {
			if (skipCurrent) {
				setItemStatus(item, 'Skipped: unchanged');
				return { saved: 0, status: 'skipped' };
			}
			const message = error instanceof Error ? error.message : 'Could not read PDF.';
			setItemStatus(item, `${message}; original unchanged`);
			return { saved: 0, status: 'failed' };
		} finally {
			window.clearTimeout(fetchTimer);
			currentAbort = null;
			currentPhase = '';
		}
		if (!response.ok) {
			setItemStatus(item, `Could not read PDF (HTTP ${response.status}); original unchanged`);
			return { saved: 0, status: 'failed' };
		}
		currentPhase = 'read';
		let file;
		try {
			file = new File([await response.blob()], item.name, { type: 'application/pdf' });
		} catch (error) {
			currentPhase = '';
			setItemStatus(item, 'Could not read PDF; unchanged');
			return { saved: 0, status: 'failed' };
		}
		if (skipCurrent) {
			currentPhase = '';
			setItemStatus(item, 'Skipped: unchanged');
			return { saved: 0, status: 'skipped' };
		}

		currentPhase = 'compress';
		setItemStatus(item, 'Compressing locally…');
		let result;
		try {
			result = await compress(file);
		} catch (error) {
			currentPhase = '';
			if (skipCurrent) {
				setItemStatus(item, 'Skipped: unchanged');
				return { saved: 0, status: 'skipped' };
			}
			const message = error instanceof Error ? error.message : 'Compression failed.';
			setItemStatus(item, `${message}; original unchanged`);
			return { saved: 0, status: 'failed' };
		}
		if (skipCurrent) {
			currentPhase = '';
			setItemStatus(item, 'Skipped: unchanged');
			return { saved: 0, status: 'skipped' };
		}
		const output = result.output;
		const valid = output instanceof ArrayBuffer && output.byteLength > 0 &&
			result.inputBytes === file.size && result.outputBytes === output.byteLength;
		const meaningful = valid && result.outputBytes < result.inputBytes * (1 - MIN_SAVING);
		if (result.status === 'compressed' && !valid) {
			currentPhase = '';
			setItemStatus(item, 'Compressed output failed integrity checks; original unchanged');
			return { saved: 0, status: 'failed' };
		}
		if (result.status !== 'compressed' || !meaningful) {
			currentPhase = '';
			const status = result.status === 'compressed'
				? candidateSavingsStatus(result.inputBytes, result.outputBytes)
				: fallbackStatus(result, file.size);
			setItemStatus(item, status);
			const outcome = result.status === 'already_optimal' || result.status === 'skipped_protected'
				? 'unchanged'
				: result.status === 'compressed' && valid ? 'unchanged' : 'failed';
			if (outcome === 'unchanged') {
				const detail = result.status === 'skipped_protected'
					? 'skipped_protected'
					: result.status === 'compressed'
						? 'below_savings_threshold'
						: (result.detail || 'already_optimal');
				await markOptimal(item, detail);
			}
			return { saved: 0, status: outcome };
		}

		currentPhase = 'replace';
		if (controls.skip) controls.skip.disabled = true;
		setItemStatus(item, 'Saving compressed PDF…');
		setMessage(`Saving ${item.name}…`);
		try {
			const replacement = await fetch(`${config.restUrl}replace/${item.id}`, {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					'Content-Type': 'application/pdf',
					'X-WP-Nonce': config.nonce,
					'X-Crimp-Preset': settings.preset || 'balanced',
				},
				body: output,
			});
			const rawBody = await replacement.text();
			let payload = {};
			if (rawBody) {
				try {
					payload = JSON.parse(rawBody);
				} catch (parseError) {
					if (!replacement.ok) {
						throw new Error(`WordPress returned HTTP ${replacement.status} while replacing this PDF.`);
					}
					throw new Error('WordPress returned an unexpected response while replacing this PDF.');
				}
			}
			if (!replacement.ok) throw new Error(payload.message || `WordPress could not replace this PDF (HTTP ${replacement.status}).`);
			const saved = Number(payload.bytesSaved) || (file.size - output.byteLength);
			const savedPercent = Math.round((saved / file.size) * 100);
			setItemStatus(item, `Optimized: saved ${formatBytes(saved)} (${savedPercent}%)`, `${formatBytes(saved)} (${savedPercent}%)`);
			if (row) {
				const sizeCell = row.querySelector('.crimp-current-size');
				if (sizeCell) sizeCell.textContent = formatBytes(output.byteLength);
				if (payload.backupCreated) {
					const actionsCell = row.querySelector('.crimp-item-actions') || row.querySelector('.crimp-item-status');
					if (actionsCell && !actionsCell.querySelector('.crimp-restore-btn')) {
						const restoreBtn = document.createElement('button');
						restoreBtn.type = 'button';
						restoreBtn.className = row.querySelector('.crimp-item-actions')
							? 'button button-small crimp-restore-btn'
							: 'button-link crimp-restore-btn';
						restoreBtn.dataset.crimpId = String(item.id);
						restoreBtn.dataset.crimpName = item.name || '';
						restoreBtn.dataset.crimpUrl = item.url || '';
						restoreBtn.textContent = 'Restore';
						if (!row.querySelector('.crimp-item-actions')) {
							actionsCell.appendChild(document.createTextNode(' '));
						}
						actionsCell.appendChild(restoreBtn);
					}
				}
			}
			return { saved, savedPercent, backupCreated: Boolean(payload.backupCreated), status: 'optimized' };
		} catch (error) {
			const message = error instanceof Error ? error.message : 'WordPress could not replace this PDF.';
			setItemStatus(item, `${message}; original unchanged`);
			return { saved: 0, status: 'failed' };
		} finally {
			currentPhase = '';
		}
	}

	function waitIfPaused() {
		if (!paused) return Promise.resolve();
		return new Promise((resolve) => waiters.push(resolve));
	}

	function getSelectedQueue() {
		const checkboxes = Array.from(document.querySelectorAll('.crimp-item-select'));
		if (!checkboxes.length) {
			return items.filter((item) => item.eligible && item.url);
		}
		const selectedIds = new Set(
			checkboxes.filter((box) => box.checked).map((box) => Number(box.value))
		);
		if (selectedIds.size > 0) {
			return items.filter((item) => selectedIds.has(item.id) && item.url);
		}
		return items.filter((item) => item.eligible && item.url);
	}

	function updateReadyCount() {
		const statCards = document.querySelectorAll('.crimp-stat-card .crimp-stat-value');
		if (statCards.length >= 2) {
			statCards[1].textContent = String(items.filter((entry) => entry.eligible && entry.url).length);
		}
	}

	function syncSelectionControls() {
		const checkboxes = Array.from(document.querySelectorAll('.crimp-item-select'));
		const checkedCount = checkboxes.filter((box) => box.checked).length;
		const eligibleCount = items.filter((item) => item.eligible && item.url).length;
		if (controls.selectAll) {
			controls.selectAll.checked = checkboxes.length > 0 && checkedCount === checkboxes.length;
			controls.selectAll.indeterminate = checkedCount > 0 && checkedCount < checkboxes.length;
		}
		if (controls.start && !running) {
			if (checkedCount > 0) {
				controls.start.disabled = false;
				controls.start.textContent = `Optimize selected (${checkedCount})`;
			} else {
				controls.start.disabled = eligibleCount === 0;
				controls.start.textContent = 'Optimize PDFs on this page';
			}
		}
	}

	function setControls(active) {
		const checkboxes = Array.from(document.querySelectorAll('.crimp-item-select'));
		const checkedCount = checkboxes.filter((box) => box.checked).length;
		const eligibleCount = items.filter((item) => item.eligible && item.url).length;
		if (controls.start) controls.start.disabled = active || (checkedCount === 0 && eligibleCount === 0);
		if (controls.selectAll) controls.selectAll.disabled = active;
		checkboxes.forEach((box) => {
			box.disabled = active;
		});
		if (controls.pause) controls.pause.hidden = !active || paused;
		if (controls.resume) controls.resume.hidden = !active || !paused;
		if (controls.skip) controls.skip.hidden = !active;
		if (controls.skip) controls.skip.disabled = currentPhase === 'replace';
		if (!active && controls.progress && controls.progress.value >= 100) {
			controls.progress.value = 100;
		}
	}

	async function runQueue(queue) {
		if (running || queue.length === 0) return;
		running = true;
		setControls(true);
		let done = 0;
		let optimized = 0;
		const minBytes = (Number(settings.minSizeKb) || 0) * 1024;
		for (const item of queue) {
			await waitIfPaused();
			skipCurrent = false;
			if (skipNext) {
				setItemStatus(item, 'Skipped: unchanged');
				skipNext = false;
				done += 1;
				if (controls.progress) controls.progress.value = Math.round((done / queue.length) * 100);
				continue;
			}
			if (minBytes > 0 && item.size > 0 && item.size < minBytes) {
				setItemStatus(item, `Skipped (< ${settings.minSizeKb} KB)`);
				done += 1;
				if (controls.progress) controls.progress.value = Math.round((done / queue.length) * 100);
				setMessage(`${done} of ${queue.length} PDFs processed; ${optimized} optimized.`);
				continue;
			}
			const row = document.getElementById(`crimp-item-${item.id}`);
			const result = await processItem(item, row).catch(() => ({ saved: 0, status: 'failed' }));
			if (result.saved > 0) {
				optimized += 1;
				setSavedTotal(result.saved);
			}
			if (result.status === 'optimized' || result.status === 'unchanged') {
				item.eligible = false;
				const box = row && row.querySelector('.crimp-item-select');
				if (box) box.checked = false;
				if (result.backupCreated && row) {
					const singleBtn = row.querySelector('.crimp-item-actions .crimp-single-compress');
					if (singleBtn) singleBtn.remove();
					const previewBtn = row.querySelector('.crimp-item-actions .crimp-preview-btn');
					if (previewBtn) previewBtn.remove();
				}
			}
			done += 1;
			if (controls.progress) controls.progress.value = Math.round((done / queue.length) * 100);
			setMessage(`${done} of ${queue.length} PDFs processed; ${optimized} optimized.`);
			if (workerJobs >= 20) terminateWorker();
		}
		terminateWorker();
		running = false;
		paused = false;
		setControls(false);
		updateReadyCount();
		syncSelectionControls();
		setMessage(`Finished: ${optimized} optimized, ${queue.length - optimized} unchanged or skipped.`);
	}

	let skipNext = false;
	if (controls.selectAll) {
		controls.selectAll.addEventListener('change', () => {
			const checked = controls.selectAll.checked;
			document.querySelectorAll('.crimp-item-select').forEach((box) => {
				box.checked = checked;
			});
			syncSelectionControls();
		});
	}
	document.addEventListener('change', (event) => {
		if (event.target && event.target.classList && event.target.classList.contains('crimp-item-select')) {
			syncSelectionControls();
		}
	});
	syncSelectionControls();

	if (controls.start) {
		controls.start.addEventListener('click', () => {
			const queue = getSelectedQueue();
			if (!queue.length) {
				setMessage('Select at least one PDF to optimize.');
				return;
			}
			if (controls.progress) controls.progress.value = 0;
			runQueue(queue);
		});
	}
	if (controls.pause) controls.pause.addEventListener('click', () => {
		paused = true;
		setControls(true);
		setMessage('Paused after the current PDF.');
	});
	if (controls.resume) controls.resume.addEventListener('click', () => {
		paused = false;
		setControls(true);
		waiters.splice(0).forEach((resolve) => resolve());
		setMessage('Resumed.');
	});
	if (controls.skip) controls.skip.addEventListener('click', () => {
		if (currentPhase === 'replace') return;
		if (!currentPhase) {
			skipNext = true;
			setMessage('The next PDF will be skipped.');
			return;
		}
		skipCurrent = true;
		if (currentAbort) currentAbort.abort();
		if (currentPhase === 'compress' && cancelCompression) {
			cancelCompression();
			terminateWorker();
		}
	});

	document.addEventListener('click', async (event) => {
		const button = event.target.closest('.crimp-preview-btn');
		if (!button) return;
		event.preventDefault();
		if (running || busySingle) return;
		const item = {
			id: Number(button.dataset.crimpId),
			name: button.dataset.crimpName,
			url: button.dataset.crimpUrl,
		};
		if (!item.id || !item.url) return;

		busySingle = true;
		button.disabled = true;
		button.textContent = 'Previewing…';
		setItemStatus(item, 'Compressing preview…');
		try {
			const response = await fetch(item.url, { credentials: 'same-origin' });
			if (!response.ok) {
				throw new Error(`Could not fetch PDF (HTTP ${response.status}).`);
			}
			const file = new File([await response.blob()], item.name || 'preview.pdf', { type: 'application/pdf' });
			const result = await compress(file);
			if (result.status !== 'compressed' || !(result.output instanceof ArrayBuffer) || result.outputBytes < 1) {
				setItemStatus(item, fallbackStatus(result, file.size));
				return;
			}
			if (result.outputBytes >= file.size * (1 - MIN_SAVING)) {
				setItemStatus(item, candidateSavingsStatus(file.size, result.outputBytes));
				return;
			}
			const saved = file.size - result.outputBytes;
			const pct = Math.round((saved / file.size) * 100);
			const blob = new Blob([result.output], { type: 'application/pdf' });
			const blobUrl = URL.createObjectURL(blob);
			activePreviewUrls.add(blobUrl);
			window.setTimeout(() => {
				URL.revokeObjectURL(blobUrl);
				activePreviewUrls.delete(blobUrl);
			}, 60_000);
			window.open(blobUrl, '_blank', 'noopener');
			setItemStatus(
				item,
				`Preview: ${formatBytes(file.size)} → ${formatBytes(result.outputBytes)} (${pct}% saved)`
			);
		} catch (error) {
			const message = error instanceof Error ? error.message : 'Preview failed.';
			setItemStatus(item, message);
		} finally {
			terminateWorker();
			button.disabled = false;
			button.textContent = 'Preview';
			busySingle = false;
			setMessage('Ready');
		}
	});

	document.addEventListener('click', async (event) => {
		const button = event.target.closest('.crimp-single-compress');
		if (!button) return;
		event.preventDefault();
		if (running || busySingle) return;
		const item = {
			id: Number(button.dataset.crimpId),
			name: button.dataset.crimpName,
			url: button.dataset.crimpUrl,
		};
		const row = button.closest('tr');
		const status = button.nextElementSibling;
		busySingle = true;
		button.disabled = true;
		button.textContent = 'Compressing…';
		if (status) status.textContent = ' Starting local compression…';
		const result = await processItem(item, row).catch(() => ({ saved: 0, status: 'failed' }));
		if (result.saved > 0) setSavedTotal(result.saved);
		const isBulkRow = Boolean(document.getElementById(`crimp-item-${item.id}`));
		if (result.status === 'optimized' && !isBulkRow) {
			const container = button.parentElement;
			if (container) {
				container.innerHTML = '';
				const summary = document.createElement('span');
				summary.className = 'crimp-media-summary';
				summary.textContent = `Optimized: ${formatBytes(result.saved)} (${result.savedPercent}%)`;
				container.appendChild(summary);
				if (result.backupCreated) {
					container.appendChild(document.createTextNode(' '));
					const restoreBtn = document.createElement('button');
					restoreBtn.type = 'button';
					restoreBtn.className = 'button-link crimp-restore-btn';
					restoreBtn.dataset.crimpId = String(item.id);
					restoreBtn.dataset.crimpName = item.name;
					restoreBtn.dataset.crimpUrl = item.url;
					restoreBtn.textContent = 'Restore';
					container.appendChild(restoreBtn);
				}
			}
		} else if (result.status === 'optimized' && isBulkRow) {
			const itemObj = items.find((entry) => entry.id === item.id);
			if (itemObj) {
				itemObj.eligible = false;
				itemObj.hasBackup = Boolean(result.backupCreated);
			}
			const checkbox = row && row.querySelector('.crimp-item-select');
			if (checkbox) checkbox.checked = false;
			if (result.backupCreated) {
				const previewBtn = row && row.querySelector('.crimp-item-actions .crimp-preview-btn');
				if (previewBtn) previewBtn.remove();
				button.remove();
			} else {
				button.disabled = false;
				button.textContent = 'Compressed';
			}
			updateReadyCount();
			syncSelectionControls();
		} else {
			if (result.status === 'unchanged' && isBulkRow) {
				const itemObj = items.find((entry) => entry.id === item.id);
				if (itemObj) itemObj.eligible = false;
				const checkbox = row && row.querySelector('.crimp-item-select');
				if (checkbox) checkbox.checked = false;
				updateReadyCount();
				syncSelectionControls();
			}
			button.disabled = false;
			button.textContent = result.status === 'optimized'
				? 'Compressed'
				: result.status === 'unchanged' ? 'No savings' : 'Retry compression';
		}
		busySingle = false;
		setMessage('Ready');
	});

	document.addEventListener('click', async (event) => {
		const button = event.target.closest('.crimp-restore-btn');
		if (!button) return;
		event.preventDefault();
		if (running || busySingle) return;
		const id = Number(button.dataset.crimpId);
		if (!id) return;

		busySingle = true;
		button.disabled = true;
		button.textContent = 'Restoring…';
		try {
			const response = await fetch(`${config.restUrl}restore/${id}`, {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					'X-WP-Nonce': config.nonce,
				},
			});
			const rawBody = await response.text();
			let payload = {};
			if (rawBody) {
				try {
					payload = JSON.parse(rawBody);
				} catch (parseError) {
					throw new Error(`WordPress returned HTTP ${response.status} while restoring this PDF.`);
				}
			}
			if (!response.ok) {
				throw new Error(payload.message || `Could not restore PDF (HTTP ${response.status}).`);
			}

			const bulkRow = document.getElementById(`crimp-item-${id}`);
			if (bulkRow) {
				const sizeCell = bulkRow.querySelector('.crimp-current-size');
				if (sizeCell && Number(payload.restoredBytes) > 0) {
					sizeCell.textContent = formatBytes(Number(payload.restoredBytes));
				}
				setItemStatus({ id }, 'Not optimized', '-');
				const itemObj = items.find((entry) => entry.id === id);
				const actionsCell = bulkRow.querySelector('.crimp-item-actions');
				if (actionsCell && itemObj && itemObj.url) {
					if (!actionsCell.querySelector('.crimp-preview-btn')) {
						const previewBtn = document.createElement('button');
						previewBtn.type = 'button';
						previewBtn.className = 'button button-small crimp-preview-btn';
						previewBtn.dataset.crimpId = String(id);
						previewBtn.dataset.crimpName = itemObj.name || '';
						previewBtn.dataset.crimpUrl = itemObj.url;
						previewBtn.textContent = 'Preview';
						actionsCell.appendChild(previewBtn);
						actionsCell.appendChild(document.createTextNode(' '));
					}
					if (!actionsCell.querySelector('.crimp-single-compress')) {
						const compressBtn = document.createElement('button');
						compressBtn.type = 'button';
						compressBtn.className = 'button button-small crimp-single-compress';
						compressBtn.dataset.crimpId = String(id);
						compressBtn.dataset.crimpName = itemObj.name || '';
						compressBtn.dataset.crimpUrl = itemObj.url;
						compressBtn.textContent = 'Compress';
						actionsCell.appendChild(compressBtn);
					}
				}
				button.remove();
				if (itemObj) {
					itemObj.eligible = true;
					itemObj.hasBackup = false;
				}
				const checkbox = bulkRow.querySelector('.crimp-item-select');
				if (checkbox) checkbox.checked = true;
				syncSelectionControls();
				updateReadyCount();
			} else {
				const container = button.parentElement;
				if (container) {
					const name = button.dataset.crimpName || '';
					const url = button.dataset.crimpUrl || '';
					container.innerHTML = '';
					if (url) {
						const compressBtn = document.createElement('button');
						compressBtn.type = 'button';
						compressBtn.className = 'button button-small crimp-single-compress';
						compressBtn.dataset.crimpId = String(id);
						compressBtn.dataset.crimpName = name;
						compressBtn.dataset.crimpUrl = url;
						compressBtn.textContent = 'Compress PDF';
						container.appendChild(compressBtn);
					}
					const statusSpan = document.createElement('span');
					statusSpan.className = 'crimp-single-status';
					statusSpan.setAttribute('aria-live', 'polite');
					statusSpan.textContent = ' Original restored.';
					container.appendChild(statusSpan);
				}
			}
		} catch (error) {
			button.disabled = false;
			button.textContent = 'Restore';
			const message = error instanceof Error ? error.message : 'Could not restore PDF.';
			const bulkRow = document.getElementById(`crimp-item-${id}`);
			if (bulkRow) {
				setItemStatus({ id }, message);
			} else {
				const statusSpan = button.parentElement && button.parentElement.querySelector('.crimp-single-status');
				if (statusSpan) statusSpan.textContent = ` ${message}`;
			}
		} finally {
			busySingle = false;
		}
	});

	document.querySelectorAll('.crimp-admin .notice.is-dismissible').forEach((notice) => {
		if (notice.querySelector('.notice-dismiss')) return;
		const btn = document.createElement('button');
		btn.type = 'button';
		btn.className = 'notice-dismiss';
		const sr = document.createElement('span');
		sr.className = 'screen-reader-text';
		sr.textContent = 'Dismiss this notice.';
		btn.appendChild(sr);
		btn.addEventListener('click', () => notice.remove());
		notice.appendChild(btn);
	});

	window.addEventListener('pagehide', () => {
		terminateWorker();
		activePreviewUrls.forEach((url) => URL.revokeObjectURL(url));
		activePreviewUrls.clear();
	});
})();

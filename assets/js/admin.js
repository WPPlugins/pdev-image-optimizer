(() => {
	'use strict';

	const setElementHidden = (element, hidden) => {
		if (!element) {
			return;
		}

		element.toggleAttribute('hidden', hidden);
		element.setAttribute('aria-hidden', hidden ? 'true' : 'false');
	};

	document.querySelectorAll('[data-pdev-confirm]').forEach((button) => {
		button.addEventListener('click', (event) => {
			if (!window.confirm(button.dataset.pdevConfirm || 'Continue?')) {
				event.preventDefault();
			}
		});
	});

	// REST nonces expire after 12-24 h; fetch a fresh one from core and retry once.
	const restFetch = async (url, init) => {
		const send = () =>
			fetch(url, { ...init, headers: { ...init.headers, 'X-WP-Nonce': window.pdevImageOptimizerAdmin.nonce } });
		const response = await send();
		if (response.status !== 403 || !window.ajaxurl) {
			return response;
		}
		const details = await response.clone().json().catch(() => ({}));
		if (details.code !== 'rest_cookie_invalid_nonce') {
			return response;
		}
		const nonce = await fetch(`${window.ajaxurl}?action=rest-nonce`, { credentials: 'same-origin' });
		if (!nonce.ok) {
			return response;
		}
		window.pdevImageOptimizerAdmin.nonce = await nonce.text();
		return send();
	};

	const form = document.querySelector('.pdev-image-optimizer-settings-form');
	const quality = document.querySelector('[data-pdev-image-optimizer-quality]');
	const qualityOutput = document.querySelector('[data-pdev-image-optimizer-quality-output]');
	const webpSource = document.querySelector('input[name="settings[source_formats][]"][value="webp"]');
	const formatInputs = [...document.querySelectorAll('input[name="settings[output_format]"]')];

	const updateFormatDependencies = () => {
		const format = formatInputs.find((input) => input.checked)?.value;
		if (webpSource) {
			webpSource.disabled = format === 'webp';
			if (format === 'webp') {
				webpSource.checked = false;
			}
		}
	};

	const updateToggle = () => {
		document.querySelectorAll('.pdev-image-optimizer-toggle').forEach((toggle) => {
			const input = toggle.querySelector('input');
			const label = toggle.querySelector('em');
			if (input && label) {
				label.textContent = input.checked ? 'Enabled' : 'Disabled';
			}
		});
	};

	if (quality && qualityOutput) {
		quality.addEventListener('input', () => {
			qualityOutput.value = `${quality.value}%`;
			qualityOutput.textContent = `${quality.value}%`;
		});
	}

	updateFormatDependencies();
	updateToggle();

	if (form) {
		const dirty = form.querySelector('[data-pdev-image-optimizer-dirty]');
		const reoptimizationAlert = form.querySelector('[data-pdev-image-optimizer-settings-reoptimization]');
		const reoptimizationRequired =
			reoptimizationAlert?.hasAttribute('data-pdev-image-optimizer-reoptimization-required') ?? false;
		const optimizationSignature = () =>
			JSON.stringify({
				format: formatInputs.find((input) => input.checked)?.value ?? '',
				sources: [...form.querySelectorAll('input[name="settings[source_formats][]"]')]
					.filter((input) => input.checked && !input.disabled)
					.map((input) => input.value)
					.sort(),
				quality: quality?.value ?? '',
				themeImages: form.querySelector('input[name="settings[optimize_theme_images]"]')?.checked ?? false,
			});
		const initialOptimizationSignature = optimizationSignature();
		setElementHidden(reoptimizationAlert, !reoptimizationRequired);

		form.addEventListener('input', () => {
			updateFormatDependencies();
			updateToggle();
			if (dirty) {
				dirty.textContent = 'Unsaved changes';
				dirty.classList.add('is-dirty');
			}
			if (reoptimizationAlert) {
				setElementHidden(
					reoptimizationAlert,
					!reoptimizationRequired && optimizationSignature() === initialOptimizationSignature
				);
			}
		});
	}

	const adminNotice = document.querySelector('[data-pdev-image-optimizer-admin-notice]');
	const dismissNotice = document.querySelector('[data-pdev-image-optimizer-dismiss-notice]');
	if (adminNotice && dismissNotice) {
		dismissNotice.addEventListener('click', () => adminNotice.remove());
	}

	const library = document.querySelector('[data-pdev-image-optimizer-library]');
	if (library && window.pdevImageOptimizerAdmin) {
		const start = library.querySelector('[data-pdev-image-optimizer-start]');
		const forceAll = library.querySelector('[data-pdev-image-optimizer-force-all]');
		const stopButton = library.querySelector('[data-pdev-image-optimizer-stop]');
		const summary = library.querySelector('[data-pdev-image-optimizer-library-summary]');
		const progress = library.querySelector('[data-pdev-image-optimizer-progress]');
		const totalNode = library.querySelector('[data-pdev-image-optimizer-total]');
		const optimizedNode = library.querySelector('[data-pdev-image-optimizer-optimized]');
		const pendingNode = library.querySelector('[data-pdev-image-optimizer-pending]');
		const errorsNode = library.querySelector('[data-pdev-image-optimizer-errors]');
		const log = library.querySelector('[data-pdev-image-optimizer-log]');
		const errorTools = library.querySelector('[data-pdev-image-optimizer-error-tools]');
		const errorToggle = library.querySelector('[data-pdev-image-optimizer-error-toggle]');
		const errorLog = library.querySelector('[data-pdev-image-optimizer-error-log]');
		const errorList = errorLog?.querySelector('ol');
		const retryErrors = library.querySelector('[data-pdev-image-optimizer-retry-errors]');
		const reoptimizationNotice = document.querySelector('[data-pdev-image-optimizer-reoptimization-notice]');
		const themeLibrary = document.querySelector('[data-pdev-image-optimizer-theme-library]');
		const themeSummary = document.querySelector('[data-pdev-image-optimizer-theme-summary]');
		const themeTotalNode = document.querySelector('[data-pdev-image-optimizer-theme-total]');
		const themeOptimizedNode = document.querySelector('[data-pdev-image-optimizer-theme-optimized]');
		const themePendingNode = document.querySelector('[data-pdev-image-optimizer-theme-pending]');
		const storage = document.querySelector('[data-pdev-image-optimizer-storage]');
		const storageSummary = storage?.querySelector('[data-pdev-image-optimizer-storage-summary]');
		const storageSource = storage?.querySelector('[data-pdev-image-optimizer-storage-source]');
		const storageOptimized = storage?.querySelector('[data-pdev-image-optimizer-storage-optimized]');
		const storageReduction = storage?.querySelector('[data-pdev-image-optimizer-storage-reduction]');
		const storagePercent = storage?.querySelector('[data-pdev-image-optimizer-storage-percent]');
		const storageDetails = storage?.querySelector('[data-pdev-image-optimizer-storage-details]');
		const autoStart = library.hasAttribute('data-pdev-image-optimizer-auto-start');
		let total = 0;
		let errors = 0;
		let optimized = 0;
		let pending = 0;
		let themeTotal = 0;
		let themeOptimized = 0;
		let themePending = 0;
		let currentFailures = [];
		let newRun = false;
		let forceAllRun = false;
		let runId = '';
		let activeJob = false;
		let cooldownMs = 1000;
		let transientFailures = 0;
		let lockRetries = 0;
		let running = false;
		let retrying = false;
		let stopRequested = false;
		let startLabel = start.textContent;

		// Central place for the three control buttons — keeps their enabled state
		// and the primary button's label consistent everywhere.
		const updateControls = () => {
			const empty = total + themeTotal === 0;
			start.disabled = running || empty;
			start.textContent = activeJob ? 'Continue optimization' : startLabel;
			if (stopButton) {
				stopButton.hidden = !running || retrying;
				stopButton.disabled = !running || retrying || stopRequested;
			}
			if (forceAll) {
				// Available once at least one image is optimized and no run is
				// actively in progress — including from a paused job, where
				// "Continue" and "Force optimize all" are both offered.
				forceAll.disabled = running || optimized + themeOptimized === 0;
			}
		};

		const wait = (milliseconds) =>
			new Promise((resolve) => window.setTimeout(resolve, Math.max(0, Number(milliseconds) || 0)));

		const formatBytes = (bytes) => {
			const value = Math.max(0, Number(bytes) || 0);
			if (value === 0) {
				return '0 B';
			}

			const units = ['B', 'KB', 'MB', 'GB', 'TB'];
			const index = Math.min(Math.floor(Math.log(value) / Math.log(1024)), units.length - 1);
			const amount = value / 1024 ** index;
			return `${new Intl.NumberFormat(undefined, { maximumFractionDigits: index === 0 ? 0 : 1 }).format(amount)} ${units[index]}`;
		};

		const renderStorage = (stats) => {
			if (!storageSummary || !storageSource || !storageOptimized || !storageReduction || !storagePercent || !storageDetails) {
				return;
			}

			if (!stats?.available) {
				const emptyValue = String.fromCharCode(8212);
				storageSource.textContent = emptyValue;
				storageOptimized.textContent = emptyValue;
				storageReduction.textContent = emptyValue;
				storagePercent.textContent = emptyValue;
				storageSummary.textContent = 'Complete a Media Library optimization to calculate file-size statistics.';
				storageDetails.textContent =
					'Original files are preserved. Generated sidecars use additional server storage while reducing the file size sent to compatible browsers.';
				return;
			}

			storageSource.textContent = formatBytes(stats.source_bytes);
			storageOptimized.textContent = formatBytes(stats.optimized_bytes);
			storageReduction.textContent = formatBytes(stats.reduction_bytes);
			storagePercent.textContent = `${Number(stats.reduction_percent || 0).toLocaleString(undefined, { maximumFractionDigits: 1 })}%`;
			storageSummary.textContent = stats.outdated
				? 'These statistics use previous conversion settings. Run optimization again to refresh them.'
				: `Latest completed ${String(stats.output_format || '').toUpperCase()} optimization: ${stats.files} optimized files measured.`;
			const latestRun = stats.latest_run || {};
			storageDetails.textContent = `${stats.files} sidecars use ${formatBytes(stats.additional_disk_bytes)} of server storage. The latest run converted ${latestRun.converted_files || 0} files and reduced their estimated transfer size by ${formatBytes(latestRun.reduction_bytes)} (${Number(latestRun.reduction_percent || 0).toLocaleString(undefined, { maximumFractionDigits: 1 })}%).`;
		};

		const appendLog = (message, type = 'info') => {
			log.hidden = false;
			const line = document.createElement('p');
			line.className = `is-${type}`;
			line.textContent = message;
			log.append(line);

			while (log.childElementCount > 100) {
				log.firstElementChild?.remove();
			}
			log.scrollTop = log.scrollHeight;
		};

		const appendError = (message) => {
			if (!errorToggle || !errorList) {
				return;
			}

			const item = document.createElement('li');
			item.textContent = message;
			errorList.append(item);
			if (errorTools) {
				errorTools.hidden = false;
			}
		};

		const resetErrors = () => {
			errors = 0;
			currentFailures = [];
			if (errorList) {
				errorList.innerHTML = '';
			}
			if (errorLog) {
				errorLog.hidden = true;
			}
			if (errorToggle) {
				errorToggle.setAttribute('aria-expanded', 'false');
				errorToggle.textContent = errorToggle.dataset.showLabel || 'Show errors';
			}
			if (errorTools) {
				errorTools.hidden = true;
			}
			if (retryErrors) {
				retryErrors.hidden = true;
			}
		};

		const failureMessage = (item) => {
			const reasons =
				Array.isArray(item.errors) && item.errors.length ? item.errors.join(' ') : 'Optimization failed.';
			return `${item.name} — ${reasons}`;
		};

		const renderFailures = (failureSummary) => {
			const expanded = errorToggle?.getAttribute('aria-expanded') === 'true';
			if (errorList) {
				errorList.innerHTML = '';
			}
			currentFailures = Array.isArray(failureSummary?.items) ? failureSummary.items : [];
			currentFailures.forEach((item) => appendError(failureMessage(item)));
			errors = currentFailures.length;
			if (retryErrors) {
				retryErrors.hidden = currentFailures.length === 0;
			}
			if (currentFailures.length === 0) {
				if (errorTools) {
					errorTools.hidden = true;
				}
				if (errorLog) {
					errorLog.hidden = true;
				}
				if (errorToggle) {
					errorToggle.setAttribute('aria-expanded', 'false');
					errorToggle.textContent = errorToggle.dataset.showLabel || 'Show errors';
				}
			} else if (errorLog) {
				errorLog.hidden = !expanded;
			}
		};

		errorToggle?.addEventListener('click', () => {
			if (!errorLog) {
				return;
			}

			const expanded = errorToggle.getAttribute('aria-expanded') === 'true';
			errorToggle.setAttribute('aria-expanded', String(!expanded));
			errorToggle.textContent = expanded
				? errorToggle.dataset.showLabel || 'Show errors'
				: errorToggle.dataset.hideLabel || 'Hide errors';
			errorLog.hidden = expanded;
		});

		const request = async (method, body, endpoint = window.pdevImageOptimizerAdmin.endpoint) => {
			const response = await restFetch(endpoint, {
				method,
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json' },
				body: body ? JSON.stringify(body) : undefined,
			});
			if (!response.ok) {
				const details = await response.json().catch(() => ({}));
				const error = new Error(details.message || `HTTP ${response.status}`);
				error.status = response.status;
				error.code = details.code;
				throw error;
			}
			return response.json();
		};

		const render = () => {
			const allItems = total + themeTotal;
			const completedItems = optimized + themeOptimized;
			const percent = allItems > 0 ? Math.min(100, Math.round((completedItems / allItems) * 100)) : 0;
			progress.style.width = `${percent}%`;
			totalNode.textContent = String(total);
			optimizedNode.textContent = String(optimized);
			pendingNode.textContent = String(pending);
			errorsNode.textContent = String(errors);
			if (themeLibrary) {
				themeTotalNode.textContent = String(themeTotal);
				themeOptimizedNode.textContent = String(themeOptimized);
				themePendingNode.textContent = String(themePending);
				themeSummary.textContent = `${themeOptimized} of ${themeTotal} theme images are optimized; ${themePending} are waiting.`;
			}
			updateControls();
		};

		const logItems = (items) => {
			items.forEach((item) => {
				if (!item.optimized) {
					appendLog(`${item.name} — optimization failed.`, 'error');
					return;
				}

				const location = item.type === 'theme' ? 'Theme image' : `Attachment #${item.id}`;
				appendLog(
					`${location}: ${item.name} — ${item.converted} files converted, ${item.skipped} already optimal.`,
					'success'
				);
			});
		};

		const logResultErrors = (result) => {
			if (Array.isArray(result.errors)) {
				result.errors.forEach((message) => appendLog(message, 'error'));
			}
		};

		const finishStop = () => {
			stopRequested = false;
			running = false;
			activeJob = true;
			appendLog('Optimization stopped. Progress is saved — click Continue optimization to resume.', 'scan');
			summary.textContent = `${optimized} of ${total} attachments are optimized; optimization is paused.`;
			updateControls();
		};

		const runBatch = async () => {
			if (stopRequested) {
				finishStop();
				return;
			}
			try {
				const result = await request('POST', {
					new_run: newRun,
					force_all: forceAllRun,
					run_id: runId,
				});
				// Only clear the one-shot flags once a batch has actually landed,
				// so a 409/transient retry still re-sends them.
				newRun = false;
				forceAllRun = false;
				activeJob = !result.done;
				transientFailures = 0;
				lockRetries = 0;
				cooldownMs = Number(result.job?.cooldown_ms ?? result.performance?.cooldown_ms ?? 1000);
				total = result.total;
				themeTotal = result.theme.total;

				if (result.status) {
					optimized = result.status.optimized;
					pending = result.status.pending;
					themeTotal = result.status.theme.total;
					themeOptimized = result.status.theme.optimized;
					themePending = result.status.theme.pending;
					renderStorage(result.status.storage);
				} else {
					optimized += result.optimized_attachments;
					pending = Math.max(0, total - optimized);
					themeOptimized += result.theme.optimized;
					themePending = Math.max(0, themeTotal - themeOptimized);
				}

				if (result.already_optimized > 0) {
					appendLog(`Checked and skipped ${result.already_optimized} already optimized attachments.`, 'scan');
				}
				if (result.theme.already_optimized > 0) {
					appendLog(`Checked and skipped ${result.theme.already_optimized} already optimized theme images.`, 'scan');
				}

				logItems([...result.items, ...result.theme.items]);
				logResultErrors(result);
				renderFailures(result.failures);
				if (result.performance) {
					appendLog(
						`Batch completed in ${(Number(result.performance.duration_ms || 0) / 1000).toFixed(1)} s; ` +
							`${result.performance.scanned} of ${result.total} attachments checked; ` +
							`next batch: ${result.performance.batch_limit} image(s), ${cooldownMs} ms cooldown.`,
						'scan'
					);
				}

				render();
				if (result.done) {
					summary.textContent =
						pending === 0 && themePending === 0
							? window.pdevImageOptimizerAdmin.i18n.complete
							: `${pending + themePending} images still require attention.`;
					if (!result.status?.reoptimization_required && reoptimizationNotice) {
						reoptimizationNotice.remove();
					}
					running = false;
					stopRequested = false;
					startLabel = 'Optimize again';
					updateControls();
					return;
				}
				if (stopRequested) {
					finishStop();
					return;
				}
				summary.textContent = `${optimized} of ${total} attachments are optimized; optimization is in progress.`;
				await wait(cooldownMs);
				await runBatch();
			} catch (error) {
				const status = Number(error?.status || 0);
				const jobRunning = activeJob || running;

				// Retry a busy worker, but never restart a replaced run.
				if (status === 409 && error.code !== 'pdev_run_replaced' && lockRetries < 15) {
					lockRetries += 1;
					appendLog(
						`Another optimization batch is still finishing (HTTP 409). Waiting 8 s (attempt ${lockRetries} of 15).`,
						'scan'
					);
					summary.textContent = 'Waiting for the current optimization batch to finish…';
					await wait(8000);
					await runBatch();
					return;
				}

				// 5xx / 429, or a dropped connection (status 0) while a batch is
				// still running server-side, are transient: back off and retry.
				const transient =
					[429, 500, 502, 503, 504].includes(status) || (status === 0 && jobRunning);
				if (transient && transientFailures < 3) {
					transientFailures += 1;
					const backoff = Math.min(15000, 3000 * 2 ** (transientFailures - 1));
					const label = status === 0 ? 'connection interrupted' : `HTTP ${status}`;
					appendLog(`Server is temporarily busy (${label}). Retrying in ${backoff / 1000} s.`, 'scan');
					summary.textContent = `The server is resting before retry ${transientFailures} of 3.`;
					await wait(backoff);
					await runBatch();
					return;
				}

				errors += 1;
				render();
				const message =
					error instanceof Error
						? `${window.pdevImageOptimizerAdmin.i18n.failed} ${error.message}`
						: window.pdevImageOptimizerAdmin.i18n.failed;
				appendLog(message, 'error');
				appendError(message);
				summary.textContent = window.pdevImageOptimizerAdmin.i18n.failed;
				running = false;
				stopRequested = false;
				updateControls();
			}
		};

		const startOptimization = (forceNewRun = false, forceAllImages = false) => {
			if (running) {
				return;
			}

			running = true;
			stopRequested = false;
			newRun = forceNewRun || forceAllImages || !activeJob;
			forceAllRun = forceAllImages;
			transientFailures = 0;
			lockRetries = 0;
			if (newRun) {
				runId = Array.from(crypto.getRandomValues(new Uint8Array(16)), (byte) => byte.toString(16).padStart(2, '0')).join('');
				resetErrors();
				log.innerHTML = '';
			}
			if (forceAllImages) {
				// A forced run re-optimizes every file from scratch — reset the
				// counters now instead of leaving them at the previous totals,
				// which made the progress bar look already complete.
				optimized = 0;
				themeOptimized = 0;
				pending = total;
				themePending = themeTotal;
				activeJob = false;
				renderStorage(null);
			}
			updateControls();
			summary.textContent = window.pdevImageOptimizerAdmin.i18n.working;
			appendLog(window.pdevImageOptimizerAdmin.i18n.scanning, 'scan');
			if (storageSummary) {
				storageSummary.textContent = 'Statistics will update when optimization completes.';
			}
			render();
			runBatch();
		};

		const applyStatus = (result) => {
			total = result.total;
			optimized = result.optimized;
			pending = result.pending;
			themeTotal = result.theme.total;
			themeOptimized = result.theme.optimized;
			themePending = result.theme.pending;
			activeJob = Boolean(result.job?.active);
			runId = result.job?.run_id || '';
			cooldownMs = Number(result.job?.cooldown_ms ?? 1000);
			renderFailures(result.failures);
			renderStorage(result.storage);
			render();
		};

		const retryFailedImages = async () => {
			if (running || !retryErrors || currentFailures.length === 0) {
				return;
			}

			const queue = [...currentFailures];
			running = true;
			retrying = true;
			updateControls();
			start.disabled = true;
			if (forceAll) {
				forceAll.disabled = true;
			}
			retryErrors.disabled = true;
			summary.textContent = window.pdevImageOptimizerAdmin.i18n.retrying;
			appendLog(window.pdevImageOptimizerAdmin.i18n.retrying, 'scan');

			try {
				let busyRetries = 0;
				for (let index = 0; index < queue.length; index += 2) {
					let result;
					try {
						result = await request(
							'POST',
							{ items: queue.slice(index, index + 2) },
							window.pdevImageOptimizerAdmin.retryEndpoint
						);
					} catch (error) {
						if (error.status !== 409 || busyRetries >= 15) {
							throw error;
						}
						busyRetries += 1;
						index -= 2;
						appendLog(`Another image operation is still running (HTTP 409). Waiting 8 s (attempt ${busyRetries} of 15).`, 'scan');
						await wait(8000);
						continue;
					}
					busyRetries = 0;
					logItems(result.items);
					logResultErrors(result);
					renderFailures(result.failures);
					render();
					summary.textContent = `${window.pdevImageOptimizerAdmin.i18n.retrying} ${Math.min(
						index + 2,
						queue.length
					)} / ${queue.length}`;
					await wait(1000);
				}

				const status = await request('GET');
				applyStatus(status);
				summary.textContent =
					currentFailures.length === 0
						? window.pdevImageOptimizerAdmin.i18n.retryComplete
						: `${window.pdevImageOptimizerAdmin.i18n.retryComplete} ${currentFailures.length} images still failed.`;
			} catch (error) {
				errors += 1;
				const message =
					error instanceof Error
						? `${window.pdevImageOptimizerAdmin.i18n.failed} ${error.message}`
						: window.pdevImageOptimizerAdmin.i18n.failed;
				appendLog(message, 'error');
				appendError(message);
				summary.textContent = window.pdevImageOptimizerAdmin.i18n.failed;
			} finally {
				running = false;
				retrying = false;
				render();
				updateControls();
				retryErrors.disabled = false;
			}
		};

		appendLog(window.pdevImageOptimizerAdmin.i18n.scanning, 'scan');
		request('GET')
			.then((result) => {
				applyStatus(result);
				summary.textContent = `${optimized} of ${total} attachments are optimized; ${pending} are waiting.`;
				if (!result.reoptimization_required && reoptimizationNotice) {
					reoptimizationNotice.remove();
				}
				appendLog(
					`Status loaded: ${optimized} of ${total} attachments and ${themeOptimized} of ${themeTotal} theme images are optimized.`,
					'scan'
				);
				updateControls();
				if (activeJob) {
					summary.textContent = `${optimized} of ${total} attachments are optimized; the previous job can be continued.`;
				}
				if (autoStart) {
					if (total + themeTotal > 0) {
						startOptimization(!activeJob);
					}
				}
			})
			.catch(() => {
				summary.textContent = window.pdevImageOptimizerAdmin.i18n.failed;
			});

		start.addEventListener('click', () => startOptimization(false));
		forceAll?.addEventListener('click', () => {
			if (forceAll.disabled) {
				return;
			}
			if (forceAll.dataset.confirm && !window.confirm(forceAll.dataset.confirm)) {
				return;
			}
			startOptimization(true, true);
		});
		stopButton?.addEventListener('click', () => {
			if (!running || stopRequested) {
				return;
			}
			stopRequested = true;
			stopButton.disabled = true;
			summary.textContent = 'Finishing the current image, then stopping…';
		});
		retryErrors?.addEventListener('click', retryFailedImages);
	}

	const thumbnails = document.querySelector('[data-pdev-image-optimizer-thumbnails]');
	if (thumbnails && window.pdevImageOptimizerAdmin) {
		const buttons = [...thumbnails.querySelectorAll('[data-pdev-thumbnail-action]')];
		const summary = thumbnails.querySelector('[data-pdev-thumbnail-summary]');
		const progress = thumbnails.querySelector('[data-pdev-thumbnail-progress]');
		const totalNode = thumbnails.querySelector('[data-pdev-thumbnail-total]');
		const scannedNode = thumbnails.querySelector('[data-pdev-thumbnail-scanned]');
		const missingNode = thumbnails.querySelector('[data-pdev-thumbnail-missing]');
		const missingAttachmentsNode = thumbnails.querySelector('[data-pdev-thumbnail-missing-attachments]');
		const obsoleteNode = thumbnails.querySelector('[data-pdev-thumbnail-obsolete]');
		const obsoleteAttachmentsNode = thumbnails.querySelector('[data-pdev-thumbnail-obsolete-attachments]');
		const errorsNode = thumbnails.querySelector('[data-pdev-thumbnail-errors]');
		const log = thumbnails.querySelector('[data-pdev-thumbnail-log]');
		const optimizationNotice = thumbnails.querySelector('[data-pdev-thumbnail-optimization-required]');
		let report = {
			total: 0,
			processed: 0,
			missing: 0,
			missingAttachments: 0,
			obsolete: 0,
			obsoleteAttachments: 0,
			changed: 0,
			created: 0,
			removed: 0,
			failed: 0,
		};
		// An interrupted run resumes from the last processed attachment ID.
		let thumbnailMode = '';
		let thumbnailCursor = 0;

		const thumbnailRequest = async (method, body) => {
			const response = await restFetch(window.pdevImageOptimizerAdmin.thumbnailEndpoint, {
				method,
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/json' },
				body: body ? JSON.stringify(body) : undefined,
			});
			if (!response.ok) {
				const details = await response.json().catch(() => ({}));
				const error = new Error(details.message || `HTTP ${response.status}`);
				error.status = response.status;
				throw error;
			}
			return response.json();
		};

		const appendThumbnailLog = (message, type = 'scan') => {
			log.hidden = false;
			const line = document.createElement('p');
			line.className = `is-${type}`;
			line.textContent = message;
			log.append(line);
			while (log.childElementCount > 100) {
				log.firstElementChild?.remove();
			}
			log.scrollTop = log.scrollHeight;
		};

		const renderThumbnailReport = () => {
			const percent =
				report.total > 0 ? Math.min(100, Math.round((report.processed / report.total) * 100)) : 0;
			progress.style.width = `${percent}%`;
			totalNode.textContent = String(report.total);
			scannedNode.textContent = String(report.processed);
			missingNode.textContent = String(report.missing);
			missingAttachmentsNode.textContent = `${report.missingAttachments} attachments`;
			obsoleteNode.textContent = String(report.obsolete);
			obsoleteAttachmentsNode.textContent = `${report.obsoleteAttachments} attachments`;
			errorsNode.textContent = String(report.failed);
		};

		const setThumbnailButtonsDisabled = (disabled) => {
			buttons.forEach((button) => {
				button.disabled = disabled || report.total === 0;
			});
		};

		const resetThumbnailReport = () => {
			report = {
				...report,
				processed: 0,
				missing: 0,
				missingAttachments: 0,
				obsolete: 0,
				obsoleteAttachments: 0,
				changed: 0,
				created: 0,
				removed: 0,
				failed: 0,
			};
			log.innerHTML = '';
			log.hidden = true;
			renderThumbnailReport();
		};

		const logThumbnailItems = (items, mode) => {
			items.forEach((item) => {
				if (item.errors.length) {
					appendThumbnailLog(`${item.name} — ${item.errors.join(' ')}`, 'error');
					return;
				}
				if (mode === 'scan' && (item.missing.length || item.obsolete.length)) {
					const details = [];
					if (item.missing.length) {
						details.push(`missing: ${item.missing.join(', ')}`);
					}
					if (item.obsolete.length) {
						details.push(`obsolete: ${item.obsolete.join(', ')}`);
					}
					appendThumbnailLog(`${item.name} — ${details.join('; ')}`, 'scan');
					return;
				}
				if (mode !== 'scan' && item.changed) {
					appendThumbnailLog(
						`${item.name} — ${item.created} thumbnails generated and ${item.removed} obsolete files removed. Optimization is required.`,
						'success'
					);
				}
			});
		};

		const runThumbnailOperation = async (mode, button) => {
			if (mode === 'force' && !window.confirm(button.dataset.confirm || 'Continue?')) {
				return;
			}

			if (mode !== thumbnailMode || thumbnailCursor === 0) {
				resetThumbnailReport();
				thumbnailMode = mode;
				thumbnailCursor = 0;
			}
			setThumbnailButtonsDisabled(true);
			summary.textContent =
				mode === 'scan'
					? window.pdevImageOptimizerAdmin.i18n.thumbnailScan
					: mode === 'missing'
						? 'Generating missing thumbnails…'
						: 'Regenerating all thumbnails…';
			let retries = 0;

			try {
				for (;;) {
					let result;
					try {
						result = await thumbnailRequest('POST', {
							mode,
							cursor: thumbnailCursor,
							limit: mode === 'scan' ? 5 : 1,
						});
					} catch (error) {
						// Same backoff as the bulk flow: wait out a busy lock, retry transient failures.
						const status = Number(error?.status || 0);
						const transient = status === 0 || status === 429 || status >= 500;
						if ((status === 409 && retries < 15) || (transient && retries < 3)) {
							retries += 1;
							const backoff = status === 409 ? 8000 : Math.min(15000, 3000 * 2 ** (retries - 1));
							const label = status === 0 ? 'connection interrupted' : `HTTP ${status}`;
							appendThumbnailLog(`Server is temporarily busy (${label}). Retrying in ${backoff / 1000} s.`);
							await new Promise((resolve) => window.setTimeout(resolve, backoff));
							continue;
						}
						throw error;
					}
					retries = 0;
					thumbnailCursor = result.cursor;
					report.total = result.total ?? report.total;
					report.processed += result.processed;
					report.missing += result.missing;
					report.missingAttachments += result.attachments_missing;
					report.obsolete += result.obsolete;
					report.obsoleteAttachments += result.attachments_obsolete;
					report.changed += result.changed;
					report.created += result.created;
					report.removed += result.removed;
					report.failed += result.failed;
					if (result.optimization_required && optimizationNotice) {
						setElementHidden(optimizationNotice, false);
					}
					logThumbnailItems(result.items, mode);
					renderThumbnailReport();
					summary.textContent = `${report.processed} of ${report.total} image attachments processed.`;
					if (result.done) {
						thumbnailCursor = 0;
						break;
					}
					if (mode !== 'scan') {
						await new Promise((resolve) => window.setTimeout(resolve, 750));
					}
				}

				if (mode === 'scan') {
					summary.textContent = `Scan complete: ${report.missing} missing and ${report.obsolete} obsolete thumbnails found.`;
				} else {
					summary.textContent = `${window.pdevImageOptimizerAdmin.i18n.thumbnailDone} ${report.changed} attachments changed, ${report.created} thumbnails generated, ${report.removed} obsolete files removed. Run Media Library optimization to generate WebP or AVIF files.`;
				}
			} catch (error) {
				report.failed += 1;
				const message =
					error instanceof Error
						? `${window.pdevImageOptimizerAdmin.i18n.failed} ${error.message}`
						: window.pdevImageOptimizerAdmin.i18n.failed;
				appendThumbnailLog(message, 'error');
				if (thumbnailCursor > 0) {
					appendThumbnailLog('Progress is saved — click the same button again to resume.');
				}
				summary.textContent = window.pdevImageOptimizerAdmin.i18n.failed;
				renderThumbnailReport();
			} finally {
				setThumbnailButtonsDisabled(false);
			}
		};

		thumbnailRequest('GET')
			.then((result) => {
				report.total = result.total;
				setElementHidden(optimizationNotice, !result.optimization_required);

				if (result.report) {
					report = {
						...report,
						total: result.report.total,
						processed: result.report.processed,
						missing: result.report.missing,
						missingAttachments: result.report.attachments_missing,
						obsolete: result.report.obsolete,
						obsoleteAttachments: result.report.attachments_obsolete,
						failed: result.report.failed,
					};
					log.innerHTML = '';
					logThumbnailItems(result.report.items || [], 'scan');
					renderThumbnailReport();
					summary.textContent = `Last scan: ${report.missing} missing and ${report.obsolete} obsolete thumbnails found.`;
					setThumbnailButtonsDisabled(false);
					return;
				}

				renderThumbnailReport();
				summary.textContent = `${report.total} image attachments ready to scan; ${result.registered_sizes.length} thumbnail sizes are currently registered.`;
				setThumbnailButtonsDisabled(false);
			})
			.catch(() => {
				summary.textContent = window.pdevImageOptimizerAdmin.i18n.failed;
			});

		buttons.forEach((button) => {
			button.addEventListener('click', () => runThumbnailOperation(button.dataset.pdevThumbnailAction, button));
		});
	}

	const cleanup = document.querySelector('[data-pdev-image-optimizer-cleanup]');
	if (cleanup) {
		const scanButton = cleanup.querySelector('[data-pdev-cleanup-scan]');
		const scanAllButton = cleanup.querySelector('[data-pdev-cleanup-scan-all]');
		const deleteButton = cleanup.querySelector('[data-pdev-cleanup-delete]');
		const summary = cleanup.querySelector('[data-pdev-cleanup-summary]');
		const progress = cleanup.querySelector('[data-pdev-cleanup-progress]');
		const nodes = {
			scanned: cleanup.querySelector('[data-pdev-cleanup-scanned]'),
			candidates: cleanup.querySelector('[data-pdev-cleanup-candidates]'),
			bytes: cleanup.querySelector('[data-pdev-cleanup-bytes]'),
			deleted: cleanup.querySelector('[data-pdev-cleanup-deleted]'),
			current: cleanup.querySelector('[data-pdev-cleanup-current]'),
			missing: cleanup.querySelector('[data-pdev-cleanup-missing]'),
			inactive: cleanup.querySelector('[data-pdev-cleanup-inactive]'),
			skipped: cleanup.querySelector('[data-pdev-cleanup-skipped]'),
		};
		const log = cleanup.querySelector('[data-pdev-cleanup-log]');
		let report = null;
		let busy = false;

		const formatCleanupBytes = (bytes) => {
			const value = Math.max(0, Number(bytes) || 0);
			if (value < 1024) return `${value} B`;
			const units = ['KB', 'MB', 'GB', 'TB'];
			const index = Math.min(Math.floor(Math.log(value) / Math.log(1024)) - 1, units.length - 1);
			return `${(value / 1024 ** (index + 1)).toLocaleString(undefined, { maximumFractionDigits: 1 })} ${units[index]}`;
		};

		const setCleanupBusy = (value) => {
			busy = value;
			scanButton.disabled = value;
			scanAllButton.disabled = value;
			const canDelete =
				report &&
				(report.phase === 'preview' || (report.phase === 'deleting' && !report.done)) &&
				Number(report.candidates || 0) > 0;
			deleteButton.disabled = value || !canDelete;
		};

		const renderCleanup = (result) => {
			report = result;
			nodes.scanned.textContent = Number(result.scanned || 0).toLocaleString();
			nodes.candidates.textContent = Number(result.candidates || 0).toLocaleString();
			nodes.bytes.textContent = formatCleanupBytes(result.bytes || 0);
			nodes.deleted.textContent = Number(result.deleted || 0).toLocaleString();
			nodes.current.textContent = Number(result.current_format || 0).toLocaleString();
			nodes.missing.textContent = Number(result.missing_source || 0).toLocaleString();
			nodes.inactive.textContent = Number(result.inactive_format || 0).toLocaleString();
			nodes.skipped.textContent = Number(result.skipped || 0).toLocaleString();
			progress.style.width = result.done ? '100%' : '50%';
			if (result.phase === 'preview') {
				const scope = result.mode === 'all' ? 'generated' : 'obsolete';
				summary.textContent = `${result.candidates} ${scope} files (${formatCleanupBytes(result.bytes)}) are eligible for deletion.`;
			} else if (result.phase === 'deleted') {
				summary.textContent = `${result.deleted} files deleted; ${formatCleanupBytes(result.freed_bytes)} freed.`;
			} else if (result.phase === 'scanning') {
				summary.textContent = 'Scanning the uploads and theme folders for generated files…';
			}
			const errors = Array.isArray(result.errors) ? result.errors : [];
			log.hidden = errors.length === 0;
			log.textContent = errors.join('\n');
			setCleanupBusy(busy);
		};

		const cleanupRequest = async (method, suffix = '', body = null) => {
			const response = await restFetch(`${window.pdevImageOptimizerAdmin.cleanupEndpoint}${suffix}`, {
				method,
				headers: { 'Content-Type': 'application/json' },
				body: body ? JSON.stringify(body) : undefined,
			});
			const result = await response.json();
			if (!response.ok) throw new Error(result.message || `HTTP ${response.status}`);
			return result;
		};

		const failCleanup = (error) => {
			log.hidden = false;
			log.textContent = error.message || window.pdevImageOptimizerAdmin.i18n.cleanupFailed;
		};

		const runScan = async (mode) => {
			setCleanupBusy(true);
			try {
				let result = await cleanupRequest('POST', '/scan', mode === 'all' ? { mode: 'all' } : {});
				renderCleanup(result);
				while (!result.done) {
					result = await cleanupRequest('POST', '/scan', { run_id: result.run_id });
					renderCleanup(result);
					await new Promise((resolve) => window.setTimeout(resolve, 250));
				}
			} catch (error) {
				failCleanup(error);
			} finally {
				setCleanupBusy(false);
			}
		};

		scanButton.addEventListener('click', () => runScan('obsolete'));
		scanAllButton.addEventListener('click', () => runScan('all'));

		deleteButton.addEventListener('click', async () => {
			if (!report || !['preview', 'deleting'].includes(report.phase)) return;
			const template =
				report.mode === 'all'
					? window.pdevImageOptimizerAdmin.i18n.cleanupConfirmAll
					: window.pdevImageOptimizerAdmin.i18n.cleanupConfirm;
			const message = template
				.replace('%1$d', Number(report.candidates || 0).toLocaleString())
				.replace('%2$s', formatCleanupBytes(report.bytes || 0));
			if (!window.confirm(message)) return;
			setCleanupBusy(true);
			try {
				let result = await cleanupRequest('POST', '/delete', { run_id: report.run_id, confirm: true });
				renderCleanup(result);
				while (!result.done) {
					result = await cleanupRequest('POST', '/delete', { run_id: report.run_id, confirm: true });
					renderCleanup(result);
				}
			} catch (error) {
				failCleanup(error);
			} finally {
				setCleanupBusy(false);
			}
		});

		setCleanupBusy(true);
		cleanupRequest('GET')
			.then(renderCleanup)
			.catch(failCleanup)
			.finally(() => setCleanupBusy(false));
	}

	const copy = document.querySelector('[data-pdev-image-optimizer-copy]');
	const nginx = document.querySelector('[data-pdev-image-optimizer-nginx]');
	if (copy && nginx) {
		copy.addEventListener('click', async () => {
			await navigator.clipboard.writeText(nginx.textContent);
			copy.textContent = 'Copied';
		});
	}

	const diagnosticCopy = document.querySelector('[data-pdev-diagnostic-copy]');
	const diagnosticReport = document.querySelector('[data-pdev-diagnostic-report]');
	if (diagnosticCopy && diagnosticReport) {
		diagnosticCopy.addEventListener('click', async () => {
			const originalLabel = diagnosticCopy.textContent;
			try {
				await navigator.clipboard.writeText(diagnosticReport.value);
			} catch (error) {
				diagnosticReport.focus();
				diagnosticReport.select();
				document.execCommand('copy');
			}
			diagnosticCopy.textContent = diagnosticCopy.dataset.copiedLabel || 'Copied';
			window.setTimeout(() => {
				diagnosticCopy.textContent = originalLabel;
			}, 2000);
		});
	}
})();

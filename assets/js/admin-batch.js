/**
 * CertiBill — Admin Interactive Controls:
 * 1. Retroactive Paginated AJAX Batch Audit & Factur-X Generator with live progress bar.
 * 2. Outgoing Webhook Test Sender with HTTP status & HMAC signature preview.
 * 3. Seller SIREN Luhn validation & French EU VAT calculator helper.
 */
(function () {
	'use strict';

	if (typeof window.certibillAdmin === 'undefined') {
		return;
	}

	const config = window.certibillAdmin;
	let batchRunning = false;
	let batchCancelled = false;

	/**
	 * Performs an authenticated WordPress admin-ajax POST request.
	 *
	 * @param {string} action
	 * @param {Object<string, string>} payload
	 * @return {Promise<{ok: boolean, status: number, json: any}>}
	 */
	function postAjax(action, payload) {
		const body = new URLSearchParams();
		body.append('action', action);
		body.append('nonce', config.nonce);

		Object.keys(payload || {}).forEach(function (key) {
			body.append(key, String(payload[key]));
		});

		return fetch(config.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
			},
			body: body.toString()
		}).then(function (response) {
			return response.json().then(function (json) {
				return { ok: response.ok, status: response.status, json: json };
			});
		});
	}

	/**
	 * Validates a 9-digit SIREN with Luhn checksum.
	 *
	 * @param {string} siren
	 * @return {boolean}
	 */
	function isValidSiren(siren) {
		const digits = (siren || '').replace(/\D+/g, '');
		if (digits.length !== 9 || digits === '000000000') {
			return false;
		}
		let sum = 0;
		for (let i = 0; i < 9; i++) {
			let d = parseInt(digits[i], 10);
			if (i % 2 === 1) {
				d *= 2;
				if (d > 9) {
					d -= 9;
				}
			}
			sum += d;
		}
		return sum % 10 === 0;
	}

	/**
	 * Computes French EU VAT number from a valid 9-digit SIREN.
	 *
	 * @param {string} siren
	 * @return {string}
	 */
	function computeFrenchVat(siren) {
		const digits = (siren || '').replace(/\D+/g, '');
		if (!isValidSiren(digits)) {
			return '';
		}
		const key = (12 + 3 * (parseInt(digits, 10) % 97)) % 97;
		const paddedKey = key < 10 ? '0' + key : String(key);
		return 'FR' + paddedKey + digits;
	}

	/**
	 * Initializes the retroactive AJAX batch audit/generation runner.
	 */
	function initBatchRunner() {
		const startBtn = document.getElementById('certibill-batch-start-btn');
		const cancelBtn = document.getElementById('certibill-batch-cancel-btn');
		const progressWrap = document.getElementById('certibill-progress-wrap');
		const progressFill = document.getElementById('certibill-progress-fill');
		const progressText = document.getElementById('certibill-progress-text');
		const progressCounters = document.getElementById('certibill-progress-counters');
		const logEl = document.getElementById('certibill-batch-log');

		if (!startBtn || !progressWrap) {
			return;
		}

		function appendLog(line) {
			if (!logEl) {
				return;
			}
			logEl.textContent += (logEl.textContent ? '\n' : '') + line;
			logEl.scrollTop = logEl.scrollHeight;
		}

		function setRunningState(running) {
			batchRunning = running;
			startBtn.disabled = running;
			if (cancelBtn) {
				cancelBtn.hidden = !running;
			}
		}

		function runStep(jobId) {
			if (batchCancelled) {
				appendLog(config.i18n.batchCancelled);
				setRunningState(false);
				return;
			}

			postAjax('certibill_batch_step', { job_id: jobId })
				.then(function (res) {
					if (!res.ok || !res.json || !res.json.success) {
						const msg = (res.json && res.json.data && res.json.data.message)
							? res.json.data.message
							: config.i18n.batchError;
						appendLog('ERROR: ' + msg);
						setRunningState(false);
						return;
					}

					const data = res.json.data;
					progressFill.style.width = data.percent + '%';
					progressText.textContent = data.percent + '% (' + data.processed + ' / ' + data.total + ')';
					progressCounters.textContent =
						'OK: ' + data.succeeded +
						' · Warnings: ' + data.warnings +
						' · Errors: ' + data.failed +
						' · Skipped: ' + data.skipped;

					if (Array.isArray(data.logs)) {
						data.logs.forEach(appendLog);
					}

					if (data.done) {
						appendLog('--- ' + config.i18n.batchComplete + ' ---');
						setRunningState(false);
					} else {
						runStep(jobId);
					}
				})
				.catch(function () {
					appendLog('ERROR: ' + config.i18n.batchError);
					setRunningState(false);
				});
		}

		startBtn.addEventListener('click', function () {
			if (batchRunning) {
				return;
			}
			batchCancelled = false;
			setRunningState(true);
			progressWrap.hidden = false;
			progressFill.style.width = '0%';
			progressText.textContent = config.i18n.batchStarting;
			progressCounters.textContent = '';
			if (logEl) {
				logEl.textContent = '';
			}

			const modeEl = document.getElementById('certibill-batch-mode');
			const startEl = document.getElementById('certibill-batch-start');
			const endEl = document.getElementById('certibill-batch-end');
			const statusEl = document.getElementById('certibill-batch-status');
			const skipEl = document.getElementById('certibill-batch-skip-existing');

			postAjax('certibill_batch_init', {
				mode: modeEl ? modeEl.value : 'audit',
				start_date: startEl ? startEl.value : '',
				end_date: endEl ? endEl.value : '',
				statuses: statusEl ? statusEl.value : 'completed,processing',
				skip_existing: skipEl && skipEl.checked ? '1' : 'false'
			})
				.then(function (res) {
					if (!res.ok || !res.json || !res.json.success) {
						const msg = (res.json && res.json.data && res.json.data.message)
							? res.json.data.message
							: config.i18n.batchError;
						progressText.textContent = msg;
						setRunningState(false);
						return;
					}

					const initData = res.json.data;
					if (!initData.total || !initData.job_id) {
						progressFill.style.width = '100%';
						progressText.textContent = config.i18n.batchNoOrders;
						setRunningState(false);
						return;
					}

					progressText.textContent = '0% (0 / ' + initData.total + ')';
					runStep(initData.job_id);
				})
				.catch(function () {
					progressText.textContent = config.i18n.batchError;
					setRunningState(false);
				});
		});

		if (cancelBtn) {
			cancelBtn.addEventListener('click', function () {
				batchCancelled = true;
			});
		}
	}

	/**
	 * Initializes the Webhook test sender, secret copy button, and secret regenerator.
	 */
	function initWebhookControls() {
		const testBtn = document.getElementById('certibill-test-webhook-btn');
		const resultBox = document.getElementById('certibill-webhook-test-result');
		const urlInput = document.getElementById('certibill_webhook_url');
		const secretInput = document.getElementById('certibill_webhook_secret');
		const copyBtn = document.getElementById('certibill-copy-secret-btn');
		const regenBtn = document.getElementById('certibill-regen-secret-btn');

		if (copyBtn && secretInput) {
			copyBtn.addEventListener('click', function () {
				if (navigator.clipboard && navigator.clipboard.writeText) {
					navigator.clipboard.writeText(secretInput.value).then(function () {
						const orig = copyBtn.textContent;
						copyBtn.textContent = config.i18n.copied;
						setTimeout(function () {
							copyBtn.textContent = orig;
						}, 1500);
					});
				} else {
					secretInput.select();
					document.execCommand('copy');
				}
			});
		}

		if (regenBtn && secretInput) {
			regenBtn.addEventListener('click', function () {
				const bytes = new Uint8Array(24);
				if (window.crypto && window.crypto.getRandomValues) {
					window.crypto.getRandomValues(bytes);
				} else {
					for (let i = 0; i < bytes.length; i++) {
						bytes[i] = Math.floor(Math.random() * 256);
					}
				}
				secretInput.value = Array.from(bytes, function (b) {
					return b.toString(16).padStart(2, '0');
				}).join('');
			});
		}

		if (!testBtn || !resultBox) {
			return;
		}

		testBtn.addEventListener('click', function () {
			testBtn.disabled = true;
			resultBox.hidden = false;
			resultBox.className = 'certibill-webhook-result certibill-webhook-result--loading';
			resultBox.textContent = config.i18n.webhookSending;

			postAjax('certibill_test_webhook', {
				webhook_url: urlInput ? urlInput.value : '',
				webhook_secret: secretInput ? secretInput.value : ''
			})
				.then(function (res) {
					const data = (res.json && res.json.data) ? res.json.data : {};
					const success = !!(res.ok && res.json && res.json.success);

					resultBox.className = 'certibill-webhook-result ' + (success ? 'certibill-webhook-result--success' : 'certibill-webhook-result--error');
					resultBox.textContent = '';

					const msgLine = document.createElement('div');
					msgLine.style.fontWeight = '600';
					msgLine.textContent = data.message || config.i18n.webhookError;
					resultBox.appendChild(msgLine);

					if (data.signature) {
						const sigLine = document.createElement('div');
						sigLine.style.marginTop = '4px';
						sigLine.style.fontSize = '12px';
						sigLine.textContent = 'X-CertiBill-Signature: ' + data.signature;
						resultBox.appendChild(sigLine);
					}

					if (data.response_body) {
						const bodyLine = document.createElement('pre');
						bodyLine.style.marginTop = '6px';
						bodyLine.style.whiteSpace = 'pre-wrap';
						bodyLine.style.fontSize = '11px';
						bodyLine.textContent = data.response_body;
						resultBox.appendChild(bodyLine);
					}
				})
				.catch(function () {
					resultBox.className = 'certibill-webhook-result certibill-webhook-result--error';
					resultBox.textContent = config.i18n.webhookError;
				})
				.finally(function () {
					testBtn.disabled = false;
				});
		});
	}

	/**
	 * Initializes instant SIREN Luhn validation & French VAT calculation on the Company tab.
	 */
	function initCompanyHelpers() {
		const sirenInput = document.getElementById('certibill_seller_siren');
		const vatInput = document.getElementById('certibill_seller_vat_number');
		const computeBtn = document.getElementById('certibill-compute-vat-btn');
		const feedbackEl = document.getElementById('certibill-siren-feedback');

		if (!sirenInput) {
			return;
		}

		function updateSirenStatus() {
			if (!feedbackEl) {
				return;
			}
			const digits = sirenInput.value.replace(/\D+/g, '');
			if (digits.length === 0) {
				feedbackEl.style.color = '';
				return;
			}
			if (isValidSiren(digits)) {
				feedbackEl.textContent = config.i18n.sirenValid;
				feedbackEl.style.color = '#0f766e';
			} else {
				feedbackEl.textContent = config.i18n.sirenInvalid;
				feedbackEl.style.color = '#b91c1c';
			}
		}

		sirenInput.addEventListener('input', updateSirenStatus);

		if (computeBtn && vatInput) {
			computeBtn.addEventListener('click', function () {
				const computed = computeFrenchVat(sirenInput.value);
				if (computed) {
					vatInput.value = computed;
					updateSirenStatus();
				} else {
					updateSirenStatus();
				}
			});
		}
	}

	function init() {
		initBatchRunner();
		initWebhookControls();
		initCompanyHelpers();
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();

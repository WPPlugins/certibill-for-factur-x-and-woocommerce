/**
 * CertiBill — Dynamic B2B Checkout & Opt-In SIREN/SIRET Auto-Completion.
 *
 * Compatible with both Classic WooCommerce Checkout and WooCommerce Checkout Blocks.
 */
(function () {
	'use strict';

	if (typeof window.certibillCheckout === 'undefined') {
		return;
	}

	const config = window.certibillCheckout;
	let debounceTimer = null;
	let activeController = null;
	let lastQueried = '';

	/**
	 * Standard Luhn checksum validation for 9-digit SIREN and 14-digit SIRET
	 * (including the official INSEE La Poste exception for SIREN 356000000).
	 *
	 * @param {string} raw
	 * @return {boolean}
	 */
	function isValidFrenchIdentifier(raw) {
		const digits = (raw || '').replace(/\D+/g, '');
		if (digits.length !== 9 && digits.length !== 14) {
			return false;
		}
		if (digits.slice(0, 9) === '000000000') {
			return false;
		}
		if (digits.length === 14 && digits.slice(0, 9) === '356000000') {
			if (checkLuhn(digits)) {
				return true;
			}
			let digitSum = 0;
			for (let i = 0; i < digits.length; i++) {
				digitSum += parseInt(digits[i], 10);
			}
			return digitSum % 5 === 0;
		}
		return checkLuhn(digits);
	}

	/**
	 * Luhn check on pure digit string.
	 *
	 * @param {string} digits
	 * @return {boolean}
	 */
	function checkLuhn(digits) {
		let sum = 0;
		const parity = digits.length % 2;
		for (let i = 0; i < digits.length; i++) {
			let d = parseInt(digits[i], 10);
			if (i % 2 === parity) {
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
	 * Sets an input or select element value safely for both Vanilla DOM and React controlled inputs.
	 *
	 * @param {HTMLElement|null} el
	 * @param {string} value
	 */
	function setFieldValue(el, value) {
		if (!el || typeof value !== 'string') {
			return;
		}
		const proto = el.tagName === 'SELECT'
			? window.HTMLSelectElement.prototype
			: window.HTMLInputElement.prototype;
		const descriptor = Object.getOwnPropertyDescriptor(proto, 'value');

		if (descriptor && typeof descriptor.set === 'function') {
			descriptor.set.call(el, value);
		} else {
			el.value = value;
		}

		el.dispatchEvent(new Event('input', { bubbles: true }));
		el.dispatchEvent(new Event('change', { bubbles: true }));
	}

	/**
	 * Resolves a checkout input element across Classic Checkout and WooCommerce Blocks.
	 *
	 * @param {string[]} selectors
	 * @return {HTMLElement|null}
	 */
	function findField(selectors) {
		for (let i = 0; i < selectors.length; i++) {
			const el = document.querySelector(selectors[i]);
			if (el) {
				return el;
			}
		}
		return null;
	}

	/**
	 * Updates or creates the status hint under the SIREN/SIRET field.
	 *
	 * @param {HTMLElement} inputEl
	 * @param {string} message
	 * @param {'loading'|'success'|'warning'|'error'|''} state
	 */
	function setLookupStatus(inputEl, message, state) {
		const container = inputEl.closest('.form-row, .wc-block-components-text-input') || inputEl.parentElement;
		if (!container) {
			return;
		}
		let statusEl = container.querySelector('.certibill-lookup-status');
		if (!message) {
			if (statusEl) {
				statusEl.remove();
			}
			return;
		}
		if (!statusEl) {
			statusEl = document.createElement('span');
			statusEl.className = 'certibill-lookup-status';
			statusEl.setAttribute('aria-live', 'polite');
			container.appendChild(statusEl);
		}
		statusEl.className = 'certibill-lookup-status' + (state ? ' certibill-lookup-status--' + state : '');
		statusEl.textContent = message;
	}

	/**
	 * Toggles visibility of B2B-only fields on Classic Checkout when Customer Type changes.
	 */
	function syncClassicB2BVisibility() {
		const typeSelect = document.getElementById('billing_certibill_customer_type');
		if (!typeSelect) {
			return;
		}
		const isBusiness = typeSelect.value === 'business';
		const b2bRows = document.querySelectorAll('.certibill-b2b-only');
		b2bRows.forEach(function (row) {
			row.classList.toggle('certibill-b2b-hidden', !isBusiness);
		});
	}

	/**
	 * Applies fetched company data from recherche-entreprises.api.gouv.fr to billing fields.
	 *
	 * @param {Object} data
	 */
	function applyCompanyData(data) {
		const companyField = findField([
			'#billing_company',
			'#billing-company',
			'input[name="billing_company"]',
			'input[autocomplete="organization"]'
		]);
		const addr1Field = findField([
			'#billing_address_1',
			'#billing-address_1',
			'input[name="billing_address_1"]'
		]);
		const addr2Field = findField([
			'#billing_address_2',
			'#billing-address_2',
			'input[name="billing_address_2"]'
		]);
		const postcodeField = findField([
			'#billing_postcode',
			'#billing-postcode',
			'input[name="billing_postcode"]'
		]);
		const cityField = findField([
			'#billing_city',
			'#billing-city',
			'input[name="billing_city"]'
		]);
		const vatField = findField([
			'#billing_certibill_vat_number',
			'input[id*="certibill-vat-number"]',
			'input[name="billing_certibill_vat_number"]'
		]);
		const countryField = findField([
			'#billing_country',
			'#billing-country'
		]);

		if (data.company_name) {
			setFieldValue(companyField, data.company_name);
		}
		if (data.address_1) {
			setFieldValue(addr1Field, data.address_1);
		}
		if (data.address_2 && addr2Field) {
			setFieldValue(addr2Field, data.address_2);
		}
		if (data.postcode) {
			setFieldValue(postcodeField, data.postcode);
		}
		if (data.city) {
			setFieldValue(cityField, data.city);
		}
		if (data.vat_number) {
			setFieldValue(vatField, data.vat_number);
		}
		if (data.country && countryField && countryField.value !== data.country) {
			setFieldValue(countryField, data.country);
			if (window.jQuery) {
				window.jQuery(countryField).trigger('change');
			}
		}
	}

	/**
	 * Queries the WordPress AJAX company lookup endpoint with the cleaned SIREN/SIRET
	 * (only when the administrator explicitly opted into auto-completion).
	 *
	 * @param {HTMLElement} inputEl
	 */
	function triggerCompanyLookup(inputEl) {
		if (!config.autocompleteEnabled) {
			return;
		}

		const digits = (inputEl.value || '').replace(/\D+/g, '');
		if (digits.length === 0) {
			lastQueried = '';
			setLookupStatus(inputEl, '', '');
			return;
		}

		if (digits.length !== 9 && digits.length !== 14) {
			return;
		}

		if (!isValidFrenchIdentifier(digits)) {
			setLookupStatus(inputEl, config.i18n.invalidLuhn, 'error');
			return;
		}

		if (digits === lastQueried) {
			return;
		}
		lastQueried = digits;

		if (activeController) {
			activeController.abort();
		}
		activeController = typeof AbortController !== 'undefined' ? new AbortController() : null;

		setLookupStatus(inputEl, config.i18n.searching, 'loading');

		const body = new URLSearchParams();
		body.append('action', 'certibill_lookup_company');
		body.append('nonce', config.nonce);
		body.append('identifier', digits);

		fetch(config.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
			},
			body: body.toString(),
			signal: activeController ? activeController.signal : undefined
		})
			.then(function (response) {
				return response.json().then(function (json) {
					return { ok: response.ok, status: response.status, json: json };
				});
			})
			.then(function (res) {
				if (res.ok && res.json && res.json.success && res.json.data) {
					applyCompanyData(res.json.data);
					if (res.json.data.is_active === false) {
						setLookupStatus(inputEl, config.i18n.closedWarn, 'warning');
					} else {
						setLookupStatus(inputEl, config.i18n.found, 'success');
					}
				} else if (res.status === 404) {
					setLookupStatus(inputEl, config.i18n.notFound, 'warning');
				} else {
					const errMsg = (res.json && res.json.data && res.json.data.message)
						? res.json.data.message
						: config.i18n.lookupError;
					setLookupStatus(inputEl, errMsg, 'error');
				}
			})
			.catch(function (err) {
				if (err && err.name === 'AbortError') {
					return;
				}
				setLookupStatus(inputEl, config.i18n.lookupError, 'error');
			});
	}

	/**
	 * Checks whether an event target is the SIREN/SIRET input (Classic or Blocks).
	 *
	 * @param {EventTarget|null} target
	 * @return {boolean}
	 */
	function isSirenInput(target) {
		if (!target || target.tagName !== 'INPUT') {
			return false;
		}
		const id = target.id || '';
		const name = target.name || '';
		return id === 'billing_certibill_siren_siret'
			|| name === 'billing_certibill_siren_siret'
			|| id.indexOf('certibill-siren-siret') !== -1;
	}

	/**
	 * Initializes delegated event listeners so both Classic Checkout and dynamic
	 * React WooCommerce Blocks work seamlessly without re-binding races.
	 */
	function init() {
		syncClassicB2BVisibility();

		document.addEventListener('change', function (event) {
			if (event.target && event.target.id === 'billing_certibill_customer_type') {
				syncClassicB2BVisibility();
			}
			if (isSirenInput(event.target)) {
				clearTimeout(debounceTimer);
				triggerCompanyLookup(event.target);
			}
		});

		document.addEventListener('input', function (event) {
			if (!isSirenInput(event.target)) {
				return;
			}
			const target = event.target;
			clearTimeout(debounceTimer);
			debounceTimer = setTimeout(function () {
				triggerCompanyLookup(target);
			}, 400);
		});
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();

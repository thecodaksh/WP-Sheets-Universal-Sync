/**
 * WP Sheets Universal Sync admin script.
 *
 * Handles dynamic rule rows, mapping rows and the "Send Test Row" button.
 */
(function () {
	'use strict';

	function getTemplateHtml(id) {
		var template = document.getElementById(id);
		return template ? template.innerHTML : '';
	}

	function replaceAll(text, search, replacement) {
		return text.split(search).join(replacement);
	}

	function updateEmptyMessage() {
		var container = document.getElementById('wpsus-rules-container');
		if (!container) {
			return;
		}
		var empty = container.querySelector('.wpsus-empty-state');
		var hasRules = container.querySelectorAll('.wpsus-rule').length > 0;
		if (hasRules && empty) {
			empty.remove();
		}
		if (!hasRules && !empty) {
			var box = document.createElement('div');
			box.className = 'wpsus-empty-state';
			var strong = document.createElement('strong');
			strong.textContent = 'No rules yet.';
			var span = document.createElement('span');
			span.textContent = 'Click "Add Rule" to create your first sync rule.';
			box.appendChild(strong);
			box.appendChild(span);
			container.appendChild(box);
		}
	}

	function addRule() {
		var container = document.getElementById('wpsus-rules-container');
		if (!container) {
			return;
		}

		var existing = container.querySelectorAll('.wpsus-rule');
		var index = existing.length;
		// Find the highest used index so deleting rules never causes duplicate names.
		existing.forEach(function (rule) {
			var current = parseInt(rule.getAttribute('data-rule-index'), 10);
			if (!isNaN(current) && current >= index) {
				index = current + 1;
			}
		});

		var html = replaceAll(getTemplateHtml('wpsus-rule-template'), '__RULE__', String(index));
		var wrapper = document.createElement('div');
		wrapper.innerHTML = html.trim();
		var ruleEl = wrapper.firstElementChild;
		if (!ruleEl) {
			return;
		}

		container.appendChild(ruleEl);
		updateEmptyMessage();

		var newPicker = ruleEl.querySelector('.wpsus-form-picker');
		if (newPicker) {
			fillFormPicker(newPicker);
		}
	}

	function addMapRow(ruleEl) {
		if (!ruleEl) {
			return;
		}
		var rows = ruleEl.querySelector('.wpsus-mapping-rows');
		if (!rows) {
			return;
		}
		var ruleIndex = ruleEl.getAttribute('data-rule-index') || '0';
		var nextMap = parseInt(rows.getAttribute('data-next-map') || '0', 10);
		if (isNaN(nextMap)) {
			nextMap = rows.querySelectorAll('.wpsus-map-row').length;
		}

		var html = getTemplateHtml('wpsus-map-template');
		html = replaceAll(html, '__RULE__', ruleIndex);
		html = replaceAll(html, '__MAP__', String(nextMap));

		var wrapper = document.createElement('div');
		wrapper.innerHTML = html.trim();
		if (wrapper.firstElementChild) {
			rows.appendChild(wrapper.firstElementChild);
		}
		rows.setAttribute('data-next-map', String(nextMap + 1));
	}

	/**
	 * Load the forms of the provider shown next to a Form ID picker.
	 *
	 * @param {HTMLSelectElement} picker Picker select.
	 */
	function fillFormPicker(picker) {
		if (!picker) {
			return;
		}
		var scope = picker.closest('.wpsus-rule') || picker.closest('form');
		var providerSelect = scope ? scope.querySelector('.wpsus-provider-select') : null;
		var label = picker.parentNode;
		var input = label ? label.querySelector('.wpsus-form-id-input') : null;
		var provider = providerSelect ? providerSelect.value : '';
		var current = input ? input.value.trim() : '';
		var currentList = current === '' || current === '*'
			? []
			: current.split(',').map(function (id) {
				return id.trim();
			}).filter(function (id) {
				return id !== '';
			});

		function reset(text) {
			picker.innerHTML = '';
			var option = new Option(text, '');
			option.disabled = true;
			picker.appendChild(option);
		}

		if (!provider || !window.wpsusAdmin) {
			picker.disabled = true;
			reset('Select a form plugin first');
			return;
		}

		var seq = (parseInt(picker.getAttribute('data-seq') || '0', 10) || 0) + 1;
		picker.setAttribute('data-seq', String(seq));
		picker.disabled = true;
		reset('Loading forms…');

		var body = new FormData();
		body.append('action', 'wpsus_get_forms');
		body.append('nonce', window.wpsusAdmin.nonce);
		body.append('provider', provider);

		fetch(window.wpsusAdmin.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: body
		})
			.then(function (response) {
				return response.json();
			})
			.then(function (json) {
				if (picker.getAttribute('data-seq') !== String(seq)) {
					return;
				}
				var forms = (json && json.success && json.data && json.data.forms) ? json.data.forms : [];
				picker.innerHTML = '';
				picker.appendChild(new Option('All forms (*)', '*'));
				forms.forEach(function (form) {
					picker.appendChild(new Option(form.title + ' (ID ' + form.id + ')', String(form.id)));
				});
				if (!forms.length) {
					var none = new Option('No forms found. Type the ID above.', '');
					none.disabled = true;
					picker.appendChild(none);
				}
				Array.prototype.forEach.call(picker.options, function (option) {
					if (option.value === '*' && current === '*') {
						option.selected = true;
					} else if (currentList.indexOf(option.value) !== -1) {
						option.selected = true;
					}
				});
				picker.disabled = false;
			})
			.catch(function () {
				if (picker.getAttribute('data-seq') !== String(seq)) {
					return;
				}
				picker.innerHTML = '';
				picker.appendChild(new Option('All forms (*)', '*'));
				var failed = new Option('Could not load forms. Type the ID above.', '');
				failed.disabled = true;
				picker.appendChild(failed);
				picker.disabled = false;
			});
	}

	function initFormPickers() {
		document.querySelectorAll('.wpsus-form-picker').forEach(function (picker) {
			fillFormPicker(picker);
		});
	}

	document.addEventListener('change', function (event) {
		var target = event.target;
		if (!target || !target.classList) {
			return;
		}

		// Provider change: reload the Form ID picker with that plugin's forms.
		if (target.classList.contains('wpsus-provider-select')) {
			var scope = target.closest('.wpsus-rule') || target.closest('form');
			var picker = scope ? scope.querySelector('.wpsus-form-picker') : null;
			if (picker) {
				fillFormPicker(picker);
			}
			return;
		}

		if (!target.classList.contains('wpsus-form-picker')) {
			return;
		}
		var label = target.parentNode;
		var input = label ? label.querySelector('.wpsus-form-id-input') : null;
		if (!input) {
			return;
		}
		var picked = Array.prototype.filter.call(target.options, function (option) {
			return option.selected && option.value !== '';
		}).map(function (option) {
			return option.value;
		});
		if (picked.indexOf('*') !== -1) {
			// "All forms" wins: clear the other picks.
			Array.prototype.forEach.call(target.options, function (option) {
				if (option.value !== '*') {
					option.selected = false;
				}
			});
			input.value = '*';
			return;
		}
		if (!picked.length) {
			return;
		}
		input.value = picked.join(',');
	});

	document.addEventListener('click', function (event) {
		var target = event.target;

		if (target && target.id === 'wpsus-add-rule') {
			event.preventDefault();
			addRule();
			return;
		}

		if (target && target.classList.contains('wpsus-remove-rule')) {
			event.preventDefault();
			var rule = target.closest('.wpsus-rule');
			if (rule) {
				rule.remove();
				updateEmptyMessage();
			}
			return;
		}

		if (target && target.classList.contains('wpsus-add-map')) {
			event.preventDefault();
			addMapRow(target.closest('.wpsus-rule'));
			return;
		}

		if (target && target.classList.contains('wpsus-remove-map')) {
			event.preventDefault();
			var row = target.closest('.wpsus-map-row');
			if (row) {
				row.remove();
			}
			return;
		}

		// Confirm before clearing logs.
		if (target && target.id === 'wpsus_clear_logs') {
			if (window.wpsusAdmin && window.wpsusAdmin.i18n && !window.confirm(window.wpsusAdmin.i18n.confirmClear)) {
				event.preventDefault();
			}
			return;
		}

		// Copy a help snippet.
		if (target && target.classList.contains('wpsus-copy')) {
			event.preventDefault();
			copySnippet(target);
			return;
		}

		// Send test row.
		if (target && target.id === 'wpsus-test-button') {
			event.preventDefault();
			sendTestRow(target);
		}
	});

	function syncConnectionPanels(root) {
		if (!root) {
			return;
		}
		var checked = root.querySelector('input[name="wpsus_settings[connection_mode]"]:checked');
		var mode = checked ? checked.value : 'oauth';
		root.querySelectorAll('.wpsus-method-panel').forEach(function (panel) {
			panel.hidden = panel.getAttribute('data-panel') !== mode;
		});
		var connected = root.getAttribute('data-wpsus-oauth-connected') === '1';
		var form = root.closest('form');
		var cont = form ? form.querySelector('[data-wpsus-continue]') : null;
		if (cont) {
			cont.hidden = (mode === 'oauth' && !connected);
		}
	}

	function initConnectionPanels() {
		document.querySelectorAll('[data-wpsus-methods]').forEach(function (root) {
			syncConnectionPanels(root);
			root.addEventListener('change', function (event) {
				if (event.target && event.target.name === 'wpsus_settings[connection_mode]') {
					syncConnectionPanels(root);
				}
			});
		});
	}

	function initAdminUi() {
		initConnectionPanels();
		initFormPickers();
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', initAdminUi);
	} else {
		initAdminUi();
	}

	function copySnippet(button) {
		var id = button.getAttribute('data-target');
		var source = id ? document.getElementById(id) : null;
		if (!source) {
			return;
		}
		var text = source.textContent || '';
		var label = button.textContent;

		function done() {
			button.textContent = (window.wpsusAdmin && window.wpsusAdmin.i18n.copied) ? window.wpsusAdmin.i18n.copied : 'Copied!';
			window.setTimeout(function () { button.textContent = label; }, 1500);
		}

		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(text).then(done, function () {});
		} else {
			var area = document.createElement('textarea');
			area.value = text;
			document.body.appendChild(area);
			area.select();
			try { document.execCommand('copy'); done(); } catch (e) {}
			document.body.removeChild(area);
		}
	}

	function sendTestRow(button) {
		if (!window.wpsusAdmin) {
			return;
		}

		var spreadsheetInput = document.getElementById('wpsus-test-spreadsheet-id');
		var sheetInput = document.getElementById('wpsus-test-sheet-name');
		var resultBox = document.getElementById('wpsus-test-result');

		var spreadsheetId = spreadsheetInput ? spreadsheetInput.value.trim() : '';
		var sheetName = sheetInput ? sheetInput.value.trim() : '';

		if (resultBox) {
			resultBox.textContent = '';
			resultBox.className = 'wpsus-test-result';
		}

		if (!spreadsheetId || !sheetName) {
			if (resultBox) {
				resultBox.textContent = (window.wpsusAdmin.i18n && window.wpsusAdmin.i18n.emptyFields) ? window.wpsusAdmin.i18n.emptyFields : 'Enter the Spreadsheet ID and Sheet name first.';
				resultBox.classList.add('is-error');
			}
			return;
		}

		button.disabled = true;
		button.classList.add('wpsus-loading');
		if (resultBox) {
			resultBox.textContent = window.wpsusAdmin.i18n.sending;
			resultBox.classList.remove('is-error', 'is-success');
		}

		var body = new FormData();
		body.append('action', 'wpsus_send_test');
		body.append('nonce', window.wpsusAdmin.nonce);
		body.append('spreadsheet_id', spreadsheetId);
		body.append('sheet_name', sheetName);

		fetch(window.wpsusAdmin.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: body
		})
			.then(function (response) {
				return response.json();
			})
			.then(function (json) {
				button.disabled = false;
				button.classList.remove('wpsus-loading');
				if (!resultBox) {
					return;
				}
				if (json && json.success) {
					resultBox.textContent = (json.data && json.data.message) ? json.data.message : window.wpsusAdmin.i18n.success;
					resultBox.classList.add('is-success');
				} else {
					var message = (json && json.data && json.data.message) ? json.data.message : window.wpsusAdmin.i18n.error;
					resultBox.textContent = message;
					resultBox.classList.add('is-error');
				}
			})
			.catch(function () {
				button.disabled = false;
				button.classList.remove('wpsus-loading');
				if (resultBox) {
					resultBox.textContent = window.wpsusAdmin.i18n.error;
					resultBox.classList.add('is-error');
				}
			});
	}
})();

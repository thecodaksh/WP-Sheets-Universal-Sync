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
		renumberRules();

		var newPicker = ruleEl.querySelector('.wpsus-form-picker');
		if (newPicker) {
			fillFormPicker(newPicker);
		}
		fillFieldSelects(ruleEl);
		updateRuleSummary(ruleEl);
		fillSpreadsheetPicker(ruleEl);
		fillTabPicker(ruleEl);
	}

	function renumberRules() {
		var container = document.getElementById('wpsus-rules-container');
		if (!container) {
			return;
		}
		container.querySelectorAll('.wpsus-rule').forEach(function (ruleEl, position) {
			var num = ruleEl.querySelector('.wpsus-rule__num');
			if (num) {
				num.textContent = String(position + 1);
			}
		});
	}

	function updateRuleSummary(ruleEl) {
		if (!ruleEl) {
			return;
		}
		var box = ruleEl.querySelector('.wpsus-rule__summary');
		if (!box) {
			return;
		}
		var providerSelect = ruleEl.querySelector('.wpsus-provider-select');
		var formInput = ruleEl.querySelector('.wpsus-form-id-input');
		var sheetInput = ruleEl.querySelector('input[name$="[sheet_name]"]');

		var provider = 'No provider';
		if (providerSelect && providerSelect.value && providerSelect.selectedIndex > -1) {
			provider = providerSelect.options[providerSelect.selectedIndex].textContent.trim();
		}
		var formId = formInput ? formInput.value.trim() : '';
		var form = (formId === '' || formId === '*') ? 'All forms' : formId;
		var sheet = sheetInput ? sheetInput.value.trim() : '';
		box.textContent = [provider, form, sheet || 'No tab'].join(' · ');
	}

	var spreadsheetsPromise = null;
	var tabsCache = {};

	function setPickerOptions(select, items, placeholderText) {
		select.innerHTML = '';
		var placeholder = new Option(placeholderText, '');
		placeholder.disabled = true;
		placeholder.selected = true;
		select.appendChild(placeholder);
		(items || []).forEach(function (item) {
			var option = new Option(item.label, item.value);
			if (item.title) {
				option.title = item.title;
			}
			select.appendChild(option);
		});
	}

	function selectMatchingOption(select, value) {
		if (!value) {
			return;
		}
		Array.prototype.forEach.call(select.options, function (option) {
			if (option.value === value) {
				option.selected = true;
			}
		});
	}

	function loadSpreadsheets() {
		if (spreadsheetsPromise) {
			return spreadsheetsPromise;
		}
		spreadsheetsPromise = new Promise(function (resolve, reject) {
			var i18n = (window.wpsusAdmin && window.wpsusAdmin.i18n) || {};
			if (!window.wpsusAdmin) {
				reject(new Error(i18n.sheetsError || 'Could not load spreadsheets.'));
				return;
			}
			var body = new FormData();
			body.append('action', 'wpsus_get_spreadsheets');
			body.append('nonce', window.wpsusAdmin.nonce);
			fetch(window.wpsusAdmin.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				body: body
			})
				.then(function (response) {
					return response.json();
				})
				.then(function (json) {
					if (json && json.success && json.data && Array.isArray(json.data.spreadsheets)) {
						resolve(json.data.spreadsheets);
						return;
					}
					var message = (json && json.data && json.data.message)
						? json.data.message
						: (i18n.sheetsError || 'Could not load spreadsheets.');
					reject(new Error(message));
				})
				.catch(function () {
					reject(new Error(i18n.sheetsError || 'Could not load spreadsheets.'));
				});
		});
		return spreadsheetsPromise;
	}

	function fillSpreadsheetPicker(ruleEl) {
		if (!ruleEl) {
			return;
		}
		var picker = ruleEl.querySelector('.wpsus-spreadsheet-picker');
		if (!picker) {
			return;
		}
		var i18n = (window.wpsusAdmin && window.wpsusAdmin.i18n) || {};
		picker.disabled = true;
		picker.title = '';
		setPickerOptions(picker, [], i18n.loadingSheets || 'Loading spreadsheets…');

		loadSpreadsheets().then(function (list) {
			var options = list.map(function (item) {
				return { value: String(item.id), label: item.name || item.id, title: item.id };
			});
			var placeholder = list.length ? (i18n.pickSheet || '— Pick a spreadsheet —') : (i18n.noSheets || 'No spreadsheets found. Paste the ID above.');
			setPickerOptions(picker, options, placeholder);
			var input = ruleEl.querySelector('.wpsus-spreadsheet-id-input');
			selectMatchingOption(picker, input ? input.value.trim() : '');
			picker.disabled = !list.length;
		}, function (error) {
			var message = (error && error.message) ? error.message : (i18n.sheetsError || 'Could not load spreadsheets.');
			picker.title = message;
			setPickerOptions(picker, [], message);
			picker.disabled = true;
		});
	}

	function fillTabPicker(ruleEl) {
		if (!ruleEl) {
			return;
		}
		var picker = ruleEl.querySelector('.wpsus-tab-picker');
		if (!picker) {
			return;
		}
		var i18n = (window.wpsusAdmin && window.wpsusAdmin.i18n) || {};
		var idInput = ruleEl.querySelector('.wpsus-spreadsheet-id-input');
		var nameInput = ruleEl.querySelector('.wpsus-sheet-name-input');
		var spreadsheetId = idInput ? idInput.value.trim() : '';
		var currentName = nameInput ? nameInput.value.trim() : '';
		picker.title = '';

		if (spreadsheetId === '') {
			setPickerOptions(picker, [], i18n.pickSheetFirst || 'Pick a spreadsheet first');
			picker.disabled = true;
			return;
		}
		if (!/^[A-Za-z0-9_-]{10,200}$/.test(spreadsheetId)) {
			setPickerOptions(picker, [], i18n.badSheetId || 'Spreadsheet ID is not valid');
			picker.disabled = true;
			return;
		}

		function applyTabs(titles) {
			var options = titles.map(function (title) {
				return { value: title, label: title };
			});
			var placeholder = titles.length ? (i18n.pickTab || '— Pick a tab —') : (i18n.noTabs || 'No tabs found. Type the tab name above.');
			setPickerOptions(picker, options, placeholder);
			selectMatchingOption(picker, currentName);
			picker.disabled = !titles.length;
		}

		if (Object.prototype.hasOwnProperty.call(tabsCache, spreadsheetId)) {
			applyTabs(tabsCache[spreadsheetId]);
			return;
		}

		var seq = (parseInt(ruleEl.getAttribute('data-tabs-seq') || '0', 10) || 0) + 1;
		ruleEl.setAttribute('data-tabs-seq', String(seq));
		picker.disabled = true;
		setPickerOptions(picker, [], i18n.loadingTabs || 'Loading tabs…');

		if (!window.wpsusAdmin) {
			picker.title = i18n.tabsError || 'Could not load tabs. Type the tab name above.';
			setPickerOptions(picker, [], picker.title);
			return;
		}

		var body = new FormData();
		body.append('action', 'wpsus_get_sheet_tabs');
		body.append('nonce', window.wpsusAdmin.nonce);
		body.append('spreadsheet_id', spreadsheetId);

		fetch(window.wpsusAdmin.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: body
		})
			.then(function (response) {
				return response.json();
			})
			.then(function (json) {
				if (ruleEl.getAttribute('data-tabs-seq') !== String(seq)) {
					return;
				}
				if (json && json.success && json.data && Array.isArray(json.data.tabs)) {
					tabsCache[spreadsheetId] = json.data.tabs;
					applyTabs(json.data.tabs);
					return;
				}
				var message = (json && json.data && json.data.message)
					? json.data.message
					: (i18n.tabsError || 'Could not load tabs. Type the tab name above.');
				picker.title = message;
				setPickerOptions(picker, [], message);
				picker.disabled = true;
			})
			.catch(function () {
				if (ruleEl.getAttribute('data-tabs-seq') !== String(seq)) {
					return;
				}
				var message = i18n.tabsError || 'Could not load tabs. Type the tab name above.';
				picker.title = message;
				setPickerOptions(picker, [], message);
				picker.disabled = true;
			});
	}

	function initSheetPickers() {
		document.querySelectorAll('.wpsus-rule').forEach(function (ruleEl) {
			fillSpreadsheetPicker(ruleEl);
			fillTabPicker(ruleEl);
		});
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
		fillFieldSelects(ruleEl);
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

	/**
	 * Fill every field picker of one rule with the fields of the selected form(s).
	 *
	 * @param {HTMLElement} ruleEl Rule block.
	 */
	function fillFieldSelects(ruleEl) {
		if (!ruleEl) {
			return;
		}
		var selects = ruleEl.querySelectorAll('.wpsus-map-source');
		if (!selects.length) {
			return;
		}
		var i18n = (window.wpsusAdmin && window.wpsusAdmin.i18n) || {};
		var providerSelect = ruleEl.querySelector('.wpsus-provider-select');
		var formInput = ruleEl.querySelector('.wpsus-form-id-input');
		var provider = providerSelect ? providerSelect.value : '';
		var formId = formInput ? formInput.value.trim() : '';

		function setOptions(fields, message) {
			Array.prototype.forEach.call(selects, function (select) {
				var current = select.value;
				select.innerHTML = '';
				select.appendChild(new Option(i18n.selectField || '— Select form field —', ''));
				(fields || []).forEach(function (field) {
					var option = new Option(
						field.label && field.label !== field.key ? field.label + ' (' + field.key + ')' : field.key,
						field.key
					);
					option.setAttribute('data-label', field.label || field.key);
					select.appendChild(option);
				});
				if (current !== '') {
					var found = false;
					Array.prototype.forEach.call(select.options, function (option) {
						if (option.value === current) {
							found = true;
						}
					});
					if (!found) {
						var saved = new Option(current + ' (' + (i18n.savedField || 'Saved field') + ')', current);
						saved.setAttribute('data-label', current);
						select.appendChild(saved);
					}
					select.value = current;
				}
				if (message) {
					var note = new Option(message, '');
					note.disabled = true;
					select.appendChild(note);
				}
				select.disabled = false;
			});
		}

		if (!provider || !window.wpsusAdmin) {
			setOptions([], i18n.pickProvider || 'Select a form plugin and form first');
			return;
		}

		var seq = (parseInt(ruleEl.getAttribute('data-fields-seq') || '0', 10) || 0) + 1;
		ruleEl.setAttribute('data-fields-seq', String(seq));
		Array.prototype.forEach.call(selects, function (select) {
			select.disabled = true;
		});

		var body = new FormData();
		body.append('action', 'wpsus_get_fields');
		body.append('nonce', window.wpsusAdmin.nonce);
		body.append('provider', provider);
		body.append('form_id', formId);

		fetch(window.wpsusAdmin.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: body
		})
			.then(function (response) {
				return response.json();
			})
			.then(function (json) {
				if (ruleEl.getAttribute('data-fields-seq') !== String(seq)) {
					return;
				}
				var fields = (json && json.success && json.data && json.data.fields) ? json.data.fields : [];
				setOptions(fields, fields.length ? '' : (i18n.noFields || 'No fields found for this form. Pick another form.'));
			})
			.catch(function () {
				if (ruleEl.getAttribute('data-fields-seq') !== String(seq)) {
					return;
				}
				setOptions([], i18n.noFields || 'No fields found for this form. Pick another form.');
			});
	}

	function initFormPickers() {
		document.querySelectorAll('.wpsus-form-picker').forEach(function (picker) {
			fillFormPicker(picker);
		});
		document.querySelectorAll('.wpsus-rule').forEach(function (ruleEl) {
			fillFieldSelects(ruleEl);
			updateRuleSummary(ruleEl);
		});
		renumberRules();
	}

	// Keep the rule number badges and the short rule summary in sync with the fields.
	document.addEventListener('input', function (event) {
		var target = event.target;
		var ruleEl = target && target.closest ? target.closest('.wpsus-rule') : null;
		if (ruleEl) {
			updateRuleSummary(ruleEl);
		}
	});

	document.addEventListener('change', function (event) {
		var target = event.target;
		var ruleEl = target && target.closest ? target.closest('.wpsus-rule') : null;
		if (!ruleEl) {
			return;
		}
		// Wait for the main change handlers to update the Form ID input.
		window.setTimeout(function () {
			updateRuleSummary(ruleEl);
		}, 0);
	});

	var formIdTimers = new WeakMap();
	var sheetIdTimers = new WeakMap();

	document.addEventListener('input', function (event) {
		var target = event.target;
		if (!target || !target.classList || !target.classList.contains('wpsus-spreadsheet-id-input')) {
			return;
		}
		var ruleEl = target.closest('.wpsus-rule');
		if (!ruleEl) {
			return;
		}
		window.clearTimeout(sheetIdTimers.get(ruleEl));
		sheetIdTimers.set(ruleEl, window.setTimeout(function () {
			fillTabPicker(ruleEl);
		}, 600));
	});

	document.addEventListener('input', function (event) {
		var target = event.target;
		if (!target || !target.classList || !target.classList.contains('wpsus-form-id-input')) {
			return;
		}
		var ruleEl = target.closest('.wpsus-rule');
		if (!ruleEl) {
			return;
		}
		window.clearTimeout(formIdTimers.get(ruleEl));
		formIdTimers.set(ruleEl, window.setTimeout(function () {
			fillFieldSelects(ruleEl);
		}, 600));
	});

	document.addEventListener('change', function (event) {
		var target = event.target;
		if (!target || !target.classList) {
			return;
		}

		// Spreadsheet picked from the list: write the ID and load its tabs.
		if (target.classList.contains('wpsus-spreadsheet-picker')) {
			var sheetRule = target.closest('.wpsus-rule');
			var sheetInput = sheetRule ? sheetRule.querySelector('.wpsus-spreadsheet-id-input') : null;
			if (sheetRule && sheetInput && target.value) {
				sheetInput.value = target.value;
				fillTabPicker(sheetRule);
			}
			return;
		}

		// Tab picked from the list: write the tab name.
		if (target.classList.contains('wpsus-tab-picker')) {
			var tabRule = target.closest('.wpsus-rule');
			var tabInput = tabRule ? tabRule.querySelector('.wpsus-sheet-name-input') : null;
			if (tabInput && target.value) {
				tabInput.value = target.value;
			}
			return;
		}

		// Typed Spreadsheet ID change: reload the tab picker.
		if (target.classList.contains('wpsus-spreadsheet-id-input')) {
			fillTabPicker(target.closest('.wpsus-rule'));
			return;
		}

		// Provider change: reload the Form ID picker with that plugin's forms.
		if (target.classList.contains('wpsus-provider-select')) {
			var scope = target.closest('.wpsus-rule') || target.closest('form');
			var picker = scope ? scope.querySelector('.wpsus-form-picker') : null;
			if (picker) {
				fillFormPicker(picker);
			}
			fillFieldSelects(target.closest('.wpsus-rule'));
			return;
		}

		// Typed Form ID change: reload the mapping field pickers.
		if (target.classList.contains('wpsus-form-id-input')) {
			fillFieldSelects(target.closest('.wpsus-rule'));
			return;
		}

		// Field picked in a mapping row: fill the column header with the field label.
		if (target.classList.contains('wpsus-map-source')) {
			var mapRow = target.closest('.wpsus-map-row');
			var headerInput = mapRow ? mapRow.querySelector('.wpsus-map-target') : null;
			if (!headerInput) {
				return;
			}
			var pickedOption = target.options[target.selectedIndex];
			var fieldLabel = pickedOption ? (pickedOption.getAttribute('data-label') || '') : '';
			var autoLabel = headerInput.getAttribute('data-auto-label') || '';
			if (headerInput.value.trim() === '' || headerInput.value === autoLabel) {
				headerInput.value = fieldLabel;
				headerInput.setAttribute('data-auto-label', fieldLabel);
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
		var ruleForFields = target.closest('.wpsus-rule');
		if (picked.indexOf('*') !== -1) {
			// "All forms" wins: clear the other picks.
			Array.prototype.forEach.call(target.options, function (option) {
				if (option.value !== '*') {
					option.selected = false;
				}
			});
			input.value = '*';
			fillFieldSelects(ruleForFields);
			return;
		}
		if (!picked.length) {
			return;
		}
		input.value = picked.join(',');
		fillFieldSelects(ruleForFields);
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
				renumberRules();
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
			return;
		}

		// Create a new spreadsheet.
		if (target && target.id === 'wpsus-create-spreadsheet-button') {
			event.preventDefault();
			createSheet(target, 'create');
			return;
		}

		// Add a tab to an existing spreadsheet.
		if (target && target.id === 'wpsus-add-sheet-button') {
			event.preventDefault();
			createSheet(target, 'add');
			return;
		}

		// Sheet columns: load, add, edit, delete, move.
		if (target && target.id === 'wpsus-columns-load') {
			event.preventDefault();
			columnsRequest(target, 'list', {});
			return;
		}

		if (target && target.id === 'wpsus-column-add') {
			event.preventDefault();
			var newInput = document.getElementById('wpsus-column-new');
			var newName = newInput ? newInput.value.trim() : '';
			if (!newName) {
				columnsMessage((window.wpsusAdmin.i18n && window.wpsusAdmin.i18n.missingColName) || 'Enter a name for the new column.', true);
				return;
			}
			columnsRequest(target, 'add', { header: newName });
			return;
		}

		if (target && target.classList.contains('wpsus-col-save')) {
			event.preventDefault();
			var saveRow = target.closest('.wpsus-col-row');
			var saveInput = saveRow ? saveRow.querySelector('.wpsus-col-name') : null;
			var saveName = saveInput ? saveInput.value.trim() : '';
			if (!saveName) {
				columnsMessage((window.wpsusAdmin.i18n && window.wpsusAdmin.i18n.missingColName) || 'Enter a name for the column.', true);
				return;
			}
			columnsRequest(target, 'edit', { index: saveRow.getAttribute('data-index'), header: saveName });
			return;
		}

		if (target && target.classList.contains('wpsus-col-delete')) {
			event.preventDefault();
			var delRow = target.closest('.wpsus-col-row');
			var confirmText = (window.wpsusAdmin.i18n && window.wpsusAdmin.i18n.confirmDeleteColumn) || 'Delete this column and all of its data?';
			if (delRow && window.confirm(confirmText)) {
				columnsRequest(target, 'delete', { index: delRow.getAttribute('data-index') });
			}
			return;
		}

		if (target && target.classList.contains('wpsus-col-move')) {
			event.preventDefault();
			var moveRow = target.closest('.wpsus-col-row');
			if (moveRow) {
				columnsRequest(target, 'move', { index: moveRow.getAttribute('data-index'), direction: target.getAttribute('data-direction') });
			}
			return;
		}

		// Sheet data: view, download, clear.
		if (target && target.id === 'wpsus-data-view') {
			event.preventDefault();
			sheetDataRequest(target, 'view');
			return;
		}

		if (target && target.id === 'wpsus-data-download') {
			event.preventDefault();
			sheetDataRequest(target, 'download');
			return;
		}

		if (target && target.id === 'wpsus-data-clear') {
			event.preventDefault();
			var clearText = (window.wpsusAdmin && window.wpsusAdmin.i18n && window.wpsusAdmin.i18n.confirmClearSheet) || 'Clear the data in this sheet? This cannot be undone.';
			if (window.confirm(clearText)) {
				sheetDataRequest(target, 'clear');
			}
		}
	});

	function columnsMessage(text, isError) {
		var box = document.getElementById('wpsus-columns-result');
		if (!box) {
			return;
		}
		box.textContent = text || '';
		box.className = 'wpsus-test-result' + (text ? (isError ? ' is-error' : ' is-success') : '');
	}

	function renderColumns(headers) {
		var list = document.getElementById('wpsus-columns-list');
		if (!list) {
			return;
		}
		var i18n = (window.wpsusAdmin && window.wpsusAdmin.i18n) || {};
		list.innerHTML = '';

		if (!headers || !headers.length) {
			var empty = document.createElement('p');
			empty.className = 'description';
			empty.textContent = i18n.noHeaders || 'No headers found in row 1 of this tab. Add a column to start.';
			list.appendChild(empty);
			return;
		}

		headers.forEach(function (name, index) {
			var row = document.createElement('div');
			row.className = 'wpsus-col-row';
			row.setAttribute('data-index', String(index));

			var input = document.createElement('input');
			input.type = 'text';
			input.className = 'wpsus-col-name';
			input.value = name;
			input.setAttribute('aria-label', 'Column header');
			row.appendChild(input);

			function addButton(label, cls, variant, extra) {
				var btn = document.createElement('button');
				btn.type = 'button';
				btn.className = 'wpsus-btn wpsus-btn--' + (variant || 'soft') + ' wpsus-btn--sm ' + cls;
				btn.textContent = label;
				if (extra) {
					Object.keys(extra).forEach(function (key) {
						if (key === 'disabled') {
							btn.disabled = extra[key];
						} else {
							btn.setAttribute(key, extra[key]);
						}
					});
				}
				row.appendChild(btn);
			}

			addButton(i18n.saveColumn || 'Save', 'wpsus-col-save', 'soft');
			addButton(i18n.moveLeft || '← Left', 'wpsus-col-move', 'ghost', { 'data-direction': 'up', disabled: index === 0 });
			addButton(i18n.moveRight || 'Right →', 'wpsus-col-move', 'ghost', { 'data-direction': 'down', disabled: index === headers.length - 1 });
			addButton(i18n.deleteColumn || 'Delete', 'wpsus-col-delete', 'danger');

			list.appendChild(row);
		});
	}

	function columnsRequest(button, op, data) {
		if (!window.wpsusAdmin) {
			return;
		}
		var i18n = window.wpsusAdmin.i18n || {};
		var idInput = document.getElementById('wpsus-col-spreadsheet-id');
		var tabInput = document.getElementById('wpsus-col-sheet-name');
		var spreadsheetId = idInput ? idInput.value.trim() : '';
		var sheetName = tabInput ? tabInput.value.trim() : '';

		if (!spreadsheetId || !sheetName) {
			columnsMessage(i18n.emptyFields || 'Enter the Spreadsheet ID and Sheet name first.', true);
			return;
		}

		if (button) {
			button.disabled = true;
			button.classList.add('wpsus-loading');
		}
		if (op === 'list') {
			columnsMessage(i18n.loadingCols || 'Loading columns…', false);
		}

		var body = new FormData();
		body.append('action', 'wpsus_columns');
		body.append('nonce', window.wpsusAdmin.nonce);
		body.append('op', op);
		body.append('spreadsheet_id', spreadsheetId);
		body.append('sheet_name', sheetName);
		Object.keys(data || {}).forEach(function (key) {
			body.append(key, data[key]);
		});

		fetch(window.wpsusAdmin.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: body
		})
			.then(function (response) {
				return response.json();
			})
			.then(function (json) {
				if (button) {
					button.disabled = false;
					button.classList.remove('wpsus-loading');
				}
				if (json && json.success) {
					var payload = json.data || {};
					renderColumns(payload.headers || []);
					if (payload.message) {
						columnsMessage(payload.message, false);
					} else {
						columnsMessage('', false);
					}
					if (op === 'add') {
						var newInput = document.getElementById('wpsus-column-new');
						if (newInput) {
							newInput.value = '';
						}
					}
				} else {
					columnsMessage((json && json.data && json.data.message) ? json.data.message : (i18n.columnsError || 'Column action failed.'), true);
				}
			})
			.catch(function () {
				if (button) {
					button.disabled = false;
					button.classList.remove('wpsus-loading');
				}
				columnsMessage(i18n.columnsError || 'Column action failed.', true);
			});
	}

	function dataMessage(text, isError) {
		var box = document.getElementById('wpsus-data-result');
		if (!box) {
			return;
		}
		box.textContent = text || '';
		box.className = 'wpsus-test-result' + (text ? (isError ? ' is-error' : ' is-success') : '');
	}

	function renderDataTable(rows) {
		var wrap = document.getElementById('wpsus-data-table');
		if (!wrap) {
			return;
		}
		var i18n = (window.wpsusAdmin && window.wpsusAdmin.i18n) || {};
		wrap.innerHTML = '';

		if (!rows || !rows.length) {
			var empty = document.createElement('p');
			empty.className = 'description';
			empty.textContent = i18n.noData || 'This tab has no data yet.';
			wrap.appendChild(empty);
			return;
		}

		var width = 0;
		rows.forEach(function (row) {
			width = Math.max(width, row.length);
		});

		var table = document.createElement('table');
		table.className = 'wpsus-table wpsus-table--compact';
		var thead = document.createElement('thead');
		var tbody = document.createElement('tbody');

		rows.forEach(function (row, rowIndex) {
			var tr = document.createElement('tr');
			for (var c = 0; c < width; c++) {
				var cell = document.createElement(rowIndex === 0 ? 'th' : 'td');
				cell.textContent = row[c] !== undefined && row[c] !== null ? String(row[c]) : '';
				tr.appendChild(cell);
			}
			if (rowIndex === 0) {
				thead.appendChild(tr);
			} else {
				tbody.appendChild(tr);
			}
		});

		table.appendChild(thead);
		table.appendChild(tbody);
		wrap.appendChild(table);
	}

	function downloadCsv(csv, filename) {
		var blob = new Blob([csv || ''], { type: 'text/csv;charset=utf-8' });
		var url = window.URL.createObjectURL(blob);
		var link = document.createElement('a');
		link.href = url;
		link.setAttribute('download', filename || 'sheet.csv');
		document.body.appendChild(link);
		link.click();
		document.body.removeChild(link);
		window.setTimeout(function () {
			window.URL.revokeObjectURL(url);
		}, 1000);
	}

	function sheetDataRequest(button, op) {
		if (!window.wpsusAdmin) {
			return;
		}
		var i18n = window.wpsusAdmin.i18n || {};
		var idInput = document.getElementById('wpsus-data-spreadsheet-id');
		var tabInput = document.getElementById('wpsus-data-sheet-name');
		var keepInput = document.getElementById('wpsus-data-keep-header');
		var spreadsheetId = idInput ? idInput.value.trim() : '';
		var sheetName = tabInput ? tabInput.value.trim() : '';

		if (!spreadsheetId || !sheetName) {
			dataMessage(i18n.emptyFields || 'Enter the Spreadsheet ID and Sheet name first.', true);
			return;
		}

		if (button) {
			button.disabled = true;
			button.classList.add('wpsus-loading');
		}
		if (op !== 'clear') {
			dataMessage(i18n.loadingData || 'Loading sheet data…', false);
		}

		var body = new FormData();
		body.append('action', 'wpsus_sheet_data');
		body.append('nonce', window.wpsusAdmin.nonce);
		body.append('op', op);
		body.append('spreadsheet_id', spreadsheetId);
		body.append('sheet_name', sheetName);
		body.append('keep_header', keepInput && keepInput.checked ? '1' : '0');

		fetch(window.wpsusAdmin.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: body
		})
			.then(function (response) {
				return response.json();
			})
			.then(function (json) {
				if (button) {
					button.disabled = false;
					button.classList.remove('wpsus-loading');
				}
				if (json && json.success) {
					var payload = json.data || {};
					if (op === 'download') {
						downloadCsv(payload.csv || '', payload.filename || 'sheet.csv');
					} else if (op === 'clear') {
						renderDataTable([]);
					} else {
						renderDataTable(payload.rows || []);
					}
					dataMessage(payload.message || '', false);
				} else {
					dataMessage((json && json.data && json.data.message) ? json.data.message : (i18n.dataError || 'Sheet data action failed. See the error above.'), true);
				}
			})
			.catch(function () {
				if (button) {
					button.disabled = false;
					button.classList.remove('wpsus-loading');
				}
				dataMessage(i18n.dataError || 'Sheet data action failed. See the error above.', true);
			});
	}

	function createSheet(button, mode) {
		if (!window.wpsusAdmin) {
			return;
		}

		var i18n = window.wpsusAdmin.i18n || {};
		var resultBox = document.getElementById('wpsus-create-result');
		var isCreate = mode === 'create';
		var titleInput = document.getElementById('wpsus-new-spreadsheet-title');
		var tabInput = document.getElementById(isCreate ? 'wpsus-new-spreadsheet-tab' : 'wpsus-add-sheet-tab');
		var idInput = isCreate ? null : document.getElementById('wpsus-add-sheet-spreadsheet-id');

		var title = titleInput ? titleInput.value.trim() : '';
		var tab = tabInput ? tabInput.value.trim() : '';
		var sheetId = idInput ? idInput.value.trim() : '';

		if (resultBox) {
			resultBox.textContent = '';
			resultBox.className = 'wpsus-test-result';
		}

		if (isCreate && !title) {
			if (resultBox) {
				resultBox.textContent = i18n.createEmpty || 'Enter a name for the new spreadsheet first.';
				resultBox.classList.add('is-error');
			}
			return;
		}
		if (!isCreate && (!sheetId || !tab)) {
			if (resultBox) {
				resultBox.textContent = i18n.addEmpty || 'Enter the Spreadsheet ID and the new tab name first.';
				resultBox.classList.add('is-error');
			}
			return;
		}
		if (isCreate && !tab) {
			tab = 'Sheet1';
		}

		button.disabled = true;
		button.classList.add('wpsus-loading');
		if (resultBox) {
			resultBox.textContent = i18n.creating || 'Working on your Google Sheet…';
		}

		var body = new FormData();
		body.append('action', 'wpsus_create_sheet');
		body.append('nonce', window.wpsusAdmin.nonce);
		body.append('mode', mode);
		body.append('title', title);
		body.append('sheet_name', tab);
		body.append('spreadsheet_id', sheetId);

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
					var data = json.data || {};
					resultBox.textContent = data.message || '';
					resultBox.classList.add('is-success');
					if (data.spreadsheet_url) {
						var link = document.createElement('a');
						link.href = data.spreadsheet_url;
						link.target = '_blank';
						link.rel = 'noopener noreferrer';
						link.textContent = ' ' + (i18n.openSheet || 'Open spreadsheet');
						resultBox.appendChild(link);
					}
					if (data.spreadsheet_id) {
						var testId = document.getElementById('wpsus-test-spreadsheet-id');
						var testTab = document.getElementById('wpsus-test-sheet-name');
						if (testId) {
							testId.value = data.spreadsheet_id;
						}
						if (testTab && data.sheet_name) {
							testTab.value = data.sheet_name;
						}
					}
				} else {
					var message = (json && json.data && json.data.message) ? json.data.message : (i18n.createError || 'Could not create the sheet. See Sync Logs for the full error.');
					resultBox.textContent = message;
					resultBox.classList.add('is-error');
				}
			})
			.catch(function () {
				button.disabled = false;
				button.classList.remove('wpsus-loading');
				if (resultBox) {
					resultBox.textContent = i18n.createError || 'Could not create the sheet. See Sync Logs for the full error.';
					resultBox.classList.add('is-error');
				}
			});
	}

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
		initSheetPickers();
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

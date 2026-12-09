(() => {
	'use strict';

	const form = document.querySelector('#tadl-page-cache-settings');
	if (!form) {
		return;
	}

	const strings = window.tadlPageCachePicker;
	const save = form.querySelector('[name="operation"][value="save"]');
	const saveUnavailable = save.disabled;
	const selectedPaths = form.querySelector('[name="paths"]');
	const scopeInputs = form.querySelectorAll('[name="scope"]');
	const scopeRows = form.querySelectorAll('[data-cache-scope]');
	const bypassQuery = form.querySelector('input[type="checkbox"][name="bypass_query"]');
	const queryRow = form.querySelector('[data-cache-query-names]');
	const queryNames = form.querySelector('[name="query_names"]');

	function updateSettings() {
		const scope = form.querySelector('[name="scope"]:checked').value;
		for (const row of scopeRows) {
			row.hidden = row.dataset.cacheScope !== scope;
		}
		queryRow.hidden = bypassQuery.checked;
		queryNames.required = !bypassQuery.checked;
		save.disabled = saveUnavailable || (scope === 'selected' && !selectedPaths.value);
	}

	function initializePicker(picker) {
		const paths = picker.querySelector('[data-serialized-paths]');
		const selectedList = picker.querySelector('[data-selected-paths]');
		const selected = new Set(Array.from(selectedList.children, (item) => item.dataset.path));
		const needsSelection = paths.name === 'paths';
		const listedHeading = picker.querySelector('[data-listed-heading]');
		const initialPaths = paths.value;
		const homepage = picker.dataset.homepage;
		const addHomepage = picker.querySelector('[data-add-homepage]');
		const exactPath = picker.querySelector('[data-cache-exact]');
		const search = picker.querySelector('[data-cache-search]');
		const results = picker.querySelector('[data-search-results]');
		const searchStatus = picker.querySelector('[data-search-status]');
		const selectionStatus = picker.querySelector('[data-selection-status]');
		let searchTimer;
		let searchVersion = 0;

		function updateResultButton(button) {
			button.disabled = selected.has(button.dataset.path);
			const available = needsSelection ? strings.add : strings.exclude;
			const listed = needsSelection ? strings.added : strings.excluded;
			const actionLabel = needsSelection ? strings.addPage : strings.excludePage;
			button.textContent = button.disabled ? listed : available;
			const label = button.disabled ? strings.addedPage : actionLabel;
			button.setAttribute('aria-label', label.replace('%s', () => button.dataset.title));
		}

		function updateSelection(message) {
			paths.value = Array.from(selected).join('\n');
			listedHeading.hidden = selectedList.hidden = selected.size === 0;
			updateSettings();
			if (addHomepage) {
				addHomepage.disabled = selected.has(homepage);
			}
			for (const button of results.querySelectorAll('button')) {
				updateResultButton(button);
			}
			selectionStatus.textContent = message || (needsSelection && selected.size === 0 ? strings.empty : '');
			if (!selectionStatus.textContent && paths.value !== initialPaths) {
				selectionStatus.textContent = strings.pending;
			}
		}

		function addRemoveButton(item) {
			const path = item.dataset.path;
			const remove = document.createElement('button');
			remove.type = 'button';
			remove.className = 'button-link';
			remove.textContent = strings.remove;
			remove.setAttribute('aria-label', strings.removePath.replace('%s', () => path));
			remove.addEventListener('click', () => {
				const neighbor = item.nextElementSibling || item.previousElementSibling;
				item.remove();
				selected.delete(path);
				updateSelection();
				(neighbor?.querySelector('button') || search).focus();
			});
			item.append(remove);
		}

		function addPath(path) {
			if (selected.has(path)) {
				updateSelection(strings.duplicatePath);
				return false;
			}
			if (selected.size >= Number(strings.limit)) {
				updateSelection(strings.full);
				return false;
			}

			const item = document.createElement('li');
			const code = document.createElement('code');
			item.dataset.path = path;
			code.textContent = path;
			item.append(code);
			addRemoveButton(item);
			selectedList.append(item);
			selected.add(path);
			updateSelection();
			return true;
		}

		function addExactPath() {
			const path = exactPath.value.trim();
			// Match the server's exact-path rules so errors can be fixed before saving.
			if (!/^\/(?:[a-z0-9_-]+(?:\/[a-z0-9_-]+)*\/?)?$/i.test(path) || !path.startsWith(homepage) ||
				/(?:^|\/)(?:wp-admin|wp-json|wp-content|wp-includes|feed)(?:\/|$)/i.test(path)) {
				updateSelection(strings.invalidPath);
				exactPath.setAttribute('aria-invalid', 'true');
				exactPath.focus();
				return;
			}
			if (addPath(path)) {
				exactPath.value = '';
			}
		}

		function renderResult({ title, path }) {
			const item = document.createElement('li');
			const page = document.createElement('div');
			const name = document.createElement('strong');
			const address = document.createElement('code');
			const button = document.createElement('button');
			name.textContent = title;
			address.textContent = path;
			page.append(name, address);
			button.type = 'button';
			button.className = 'button';
			button.dataset.path = path;
			button.dataset.title = title;
			updateResultButton(button);
			button.addEventListener('click', (event) => {
				if (addPath(path) && event.detail === 0) {
					search.focus();
				}
			});
			item.append(page, button);
			return item;
		}

		async function searchPages(term, version) {
			const body = new URLSearchParams({
				action: 'tadl_page_cache_search_pages',
				_ajax_nonce: strings.nonce,
				search: term,
			});
			searchStatus.textContent = strings.loading;
			try {
				const response = await fetch(strings.ajaxUrl, { method: 'POST', credentials: 'same-origin', body });
				const result = await response.json();
				if (!response.ok || !result.success || !Array.isArray(result.data)) {
					throw new Error('Page search failed');
				}
				if (version === searchVersion) {
					results.replaceChildren(...result.data.map(renderResult));
					results.hidden = result.data.length === 0;
					searchStatus.textContent = results.hidden ? strings.noResults : '';
				}
			} catch {
				if (version === searchVersion) {
					searchStatus.textContent = strings.searchError;
				}
			}
		}

		search.addEventListener('input', () => {
			clearTimeout(searchTimer);
			const version = ++searchVersion;
			const term = search.value.trim();
			results.replaceChildren();
			results.hidden = true;
			searchStatus.textContent = term.length === 1 ? strings.minimumSearch : '';
			if (term.length >= 2) {
				searchTimer = setTimeout(() => searchPages(term, version), 250);
			}
		});
		search.addEventListener('keydown', (event) => {
			if (event.key === 'Enter' && !event.isComposing) {
				event.preventDefault();
				results.querySelector('button:not(:disabled)')?.focus();
			}
		});
		exactPath.addEventListener('input', () => exactPath.removeAttribute('aria-invalid'));
		exactPath.addEventListener('keydown', (event) => {
			if (event.key === 'Enter' && !event.isComposing) {
				event.preventDefault();
				addExactPath();
			}
		});
		picker.querySelector('[data-add-path]').addEventListener('click', addExactPath);
		addHomepage?.addEventListener('click', (event) => {
			if (addPath(homepage) && event.detail === 0) {
				search.focus();
			}
		});
		for (const item of selectedList.children) {
			addRemoveButton(item);
		}
		updateSelection();
		picker.querySelector('[data-picker-controls]').hidden = false;
		picker.querySelector('[data-exact-path]').hidden = false;
	}

	for (const picker of form.querySelectorAll('.tadl-page-cache-picker')) {
		initializePicker(picker);
	}
	for (const scope of scopeInputs) {
		scope.addEventListener('change', updateSettings);
	}
	bypassQuery.addEventListener('change', updateSettings);
	updateSettings();
})();

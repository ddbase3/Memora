/* Memora CRM entries. Grid, dialogs and tab lifecycle use ClientStack. */
export async function initCrmEntries(root, config) {
	if (root.dataset.initialized === '1') return;
	root.dataset.initialized = '1';
	const text = config.text;
	const strings = prefix => Object.fromEntries(Object.entries(text).filter(([key]) => key.startsWith(prefix)).map(([key, value]) => [key.slice(prefix.length), value]));
	const status = root.querySelector('[data-status]');
	const lifetime = new AbortController();
	const panel = root.closest('[data-base3-tab-panel]');
	let grid, dialog, catalog, pending = false;
	let generation = 0;
	const alive = () => !lifetime.signal.aborted && root.isConnected;
	const el = (tag, value = '') => {
		const node = document.createElement(tag);
		node.textContent = String(value ?? '');
		return node;
	};
	const report = (message, error = false) => {
		if (!alive()) return;
		status.textContent = message;
		status.setAttribute('role', error ? 'alert' : 'status');
	};
	const destroy = () => {
		if (lifetime.signal.aborted) return;
		lifetime.abort();
		observer.disconnect();
		panel?.removeEventListener('base3:tab-control:unload', destroy);
		window.removeEventListener('pagehide', destroy);
		grid?.destroy();
		dialog?.destroy();
	};
	const observer = new MutationObserver(() => { if (!root.isConnected) destroy(); });
	observer.observe(document.body, { childList: true, subtree: true });
	panel?.addEventListener('base3:tab-control:unload', destroy, { once: true });
	window.addEventListener('pagehide', destroy, { once: true });

	async function post(payload, endpoint = config.endpoint) {
		if (!alive()) throw new DOMException('Aborted', 'AbortError');
		let response;
		try {
			response = await fetch(endpoint, {
				method: 'POST', credentials: 'same-origin', cache: 'no-store', signal: lifetime.signal,
				headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'Accept': endpoint === config.endpoint ? 'application/json' : '*/*' },
				body: JSON.stringify(payload)
			});
		} catch (error) {
			if (error?.name === 'AbortError') throw error;
			throw new Error(endpoint === config.endpoint ? text.request_failed : text.export_failed);
		}
		if (!alive()) throw new DOMException('Aborted', 'AbortError');
		if (endpoint !== config.endpoint) {
			if (!response.ok) throw new Error(response.status === 413 ? text.export_too_large : text.export_failed);
			return response;
		}
		let body;
		try { body = await response.json(); }
		catch (error) {
			if (error?.name === 'AbortError') throw error;
			throw new Error(text.request_failed);
		}
		if (!response.ok || body?.status !== 'ok' || !body.data) throw new Error(body?.message || text.request_failed);
		return body.data;
	}
	const cancel = () => ({ key: 'cancel', label: text.cancel, action: 'close' });
	const close = () => ({ key: 'close', label: text.close, action: 'close' });
	const saveButton = (action, label = text.save, danger = false) => ({ key: 'save', label, primary: !danger, danger, action });
	function show(title, content, buttons) {
		dialog.execute('setTitle', title);
		dialog.execute('setContent', content);
		dialog.execute('setButtons', buttons);
		dialog.execute('clearStatus');
		dialog.open();
	}
	function dialogError(error) {
		if (alive()) dialog.execute('setStatus', { message: error?.message || text.request_failed, type: 'error' });
	}
	async function mutate(payload, message, after) {
		if (pending || !alive()) return;
		pending = true;
		try {
			const result = await post(payload);
			if (!alive()) return;
			report(message);
			await grid.reload({ page: 1 });
			if (!alive()) return;
			pending = false;
			if (after) await after(result);
			else dialog.close();
		} catch (error) {
			dialogError(error);
		} finally {
			pending = false;
		}
	}
	function labelForm(form, label, input, description = '') {
		const wrapper = el('label');
		wrapper.append(el('span', label), input);
		if (description) wrapper.append(el('small', description));
		form.append(wrapper);
		return input;
	}
	function formShell() {
		const form = el('form');
		form.className = 'crm-entry-form';
		form.autocomplete = 'off';
		form.addEventListener('submit', event => { event.preventDefault(); dialog.execute('clickButton', 'save'); });
		return form;
	}
	function select(options, selected = '') {
		const input = el('select');
		for (const [value, label] of options) input.append(new Option(label, value));
		input.value = selected;
		return input;
	}
	function display(value) {
		if (value === null || value === undefined || value === '') return text.not_specified;
		if (typeof value === 'boolean') return value ? text.cs_grid_yesLabel : text.cs_grid_noLabel;
		if (typeof value === 'object') return JSON.stringify(value, null, 2);
		return String(value);
	}

	try {
		const [mg, md] = await Promise.all([
			import(new URL(config.gridUrl, document.baseURI).href),
			import(new URL(config.dialogUrl, document.baseURI).href)
		]);
		if (!alive()) { destroy(); return; }
		catalog = await post({ action: 'catalog' });
		if (!alive()) return;
		if (!Array.isArray(catalog.types) || typeof catalog.canCreate !== 'boolean') throw new Error(text.request_failed);
		dialog = md.createStandardDialog({
			id: root.id + '_dialog', size: 'large', strings: strings('cs_dialog_'),
			title: text.title, closeButtonPlugin: { label: text.close }, statusPlugin: { renderEmpty: false }, buttons: []
		});
		dialog.init();
		dialog.events.on('beforeClose', event => { if (pending) event.preventDefault(); });
		dialog.events.on('afterClose', () => { generation++; if (alive()) dialog.execute('setContent', el('div')); });

		const editType = row => row?.type !== 'file';
		async function editor(row = null, copy = false) {
			if (pending || !alive()) return;
			const token = ++generation;
			const form = formShell();
			const type = labelForm(form, text.type, select([['', text.select_type], ...catalog.types.filter(t => t !== 'file' || row?.type === 'file').map(t => [t, t])], row?.type || ''));
			type.required = true;
			type.disabled = !!row;
			const name = labelForm(form, text.name, el('input'));
			name.required = true;
			name.maxLength = 512;
			const fieldset = el('fieldset');
			fieldset.append(el('legend', text.typed_data));
			form.append(fieldset);
			const hint = el('p', copy ? text.copy_hint : text.editor_hint);
			form.append(hint);
			let inputs = [];
			let ready = false;
			let schemaRequest = 0;

			async function loadSchema() {
				const current = ++schemaRequest;
				ready = false;
				inputs = [];
				fieldset.replaceChildren(el('legend', text.typed_data));
				if (!type.value) return;
				fieldset.append(el('p', text.cs_grid_loading));
				try {
					const result = await post({ action: 'editor', ...(row ? { id: row.id, copy } : { type: type.value }) });
					if (!alive() || token !== generation || current !== schemaRequest) return;
					fieldset.replaceChildren(el('legend', text.typed_data));
					if (row) name.value = result.name || '';
					for (const field of result.fields) {
						const initial = result.data?.[field.field];
						const bool = ['bool', 'boolean'].includes(field.type);
						const numeric = ['int', 'integer', 'float', 'double', 'decimal', 'number'].includes(field.type);
						let control;
						if (bool) {
							control = select([
								...(field.nullable ? [['', text.not_specified]] : []),
								['1', text.cs_grid_yesLabel], ['0', text.cs_grid_noLabel]
							], initial == null ? (field.nullable ? '' : '0') : (initial === true || String(initial) === '1' ? '1' : '0'));
						} else {
							control = el(field.type === 'text' ? 'textarea' : 'input');
							if (control.tagName === 'INPUT') {
								control.type = numeric ? 'number' : 'text';
								if (numeric) control.step = ['int', 'integer'].includes(field.type) ? '1' : 'any';
							}
							control.value = initial == null ? '' : String(initial);
							control.required = field.required && (!row || copy);
						}
						labelForm(fieldset, field.field, control, field.description);
						inputs.push({ field, control, numeric, bool, initial: control.value });
					}
					if (inputs.length === 0) fieldset.append(el('p', text.no_fields));
					ready = true;
					dialog.execute('clearStatus');
				} catch (error) {
					if (alive() && token === generation && current === schemaRequest) {
						fieldset.replaceChildren(el('legend', text.typed_data));
						dialogError(error);
					}
				}
			}
			function save() {
				if (!ready || !form.reportValidity()) return;
				const data = {};
				for (const { field, control, numeric, bool, initial } of inputs) {
					if (row && !copy && control.value === initial) continue;
					if (control.value === '' && field.nullable) data[field.field] = null;
					else if (bool) data[field.field] = control.value === '1';
					else if (numeric) {
						const number = Number(control.value);
						if (!control.value || !Number.isFinite(number) || (['int', 'integer'].includes(field.type) && !Number.isSafeInteger(number))) {
							dialogError(new Error(text.invalid_request)); return;
						}
						data[field.field] = number;
					} else data[field.field] = control.value;
				}
				return mutate({ action: 'save', ...(row && !copy ? { id: row.id } : { type: type.value }), name: name.value, data }, text.saved);
			}
			type.addEventListener('change', loadSchema);
			show(copy ? text.duplicate : (row ? text.edit : text.new_entry), form, [cancel(), saveButton(save)]);
			if (row) await loadSchema();
		}

		function confirmAction(title, message, payload, success, danger = false) {
			if (pending) return;
			show(title, el('p', message), [cancel(), saveButton(() => mutate(payload, success), title, danger)]);
		}
		function archive(ids, value) {
			confirmAction(value ? text.archive_entry : text.restore_entry, (value ? text.archive_confirm : text.restore_confirm).replace('{count}', ids.length),
				{ action: 'archive', ids, archive: value }, text.saved);
		}
		async function relationDialog(row) {
			if (pending) return;
			const token = ++generation;
			const form = formShell();
			const list = el('ul');
			list.className = 'crm-record-list';
			const summary = el('p', text.cs_grid_loading);
			form.append(summary, list);
			let peer;
			if (row.editable) {
				peer = labelForm(form, text.peer_id, el('input'));
				peer.inputMode = 'numeric';
				peer.pattern = '[1-9][0-9]*';
				peer.required = true;
			}
			async function refresh() {
				const result = await post({ action: 'relations', id: row.id });
				if (!alive() || token !== generation) return;
				list.replaceChildren();
				summary.textContent = text.showing_count.replace('{loaded}', result.rows.length).replace('{total}', result.total);
				for (const related of result.rows) {
					const item = el('li', (related.name || related.id) + ' (' + related.id + ')');
					if (row.editable) {
						const remove = el('button', text.disconnect);
						remove.type = 'button';
						remove.className = 'mg-button';
						remove.addEventListener('click', () => mutate({ action: 'disconnect', id: row.id, peer: related.id }, text.saved, refresh));
						item.append(' ', remove);
					}
					list.append(item);
				}
			}
			const buttons = [close()];
			if (peer) buttons.push(saveButton(() => {
				if (!form.reportValidity()) return;
				return mutate({ action: 'connect', id: row.id, peer: peer.value }, text.saved, async () => { peer.value = ''; await refresh(); });
			}, text.connect));
			show(text.relations, form, buttons);
			try { await refresh(); } catch (error) { if (token === generation) dialogError(error); }
		}

		async function commentDialog(row) {
			if (pending) return;
			const token = ++generation;
			const form = formShell();
			const count = el('p', text.cs_grid_loading);
			const list = el('ol');
			list.className = 'crm-record-list';
			form.append(count, list);
			const comment = row.editable ? labelForm(form, text.comment, el('textarea')) : null;
			if (comment) { comment.required = true; comment.maxLength = 16000; }
			async function refresh() {
				const result = await post({ action: 'comments', id: row.id });
				if (!alive() || token !== generation) return;
				count.textContent = text.showing_count.replace('{loaded}', result.items.length).replace('{total}', result.count);
				list.replaceChildren();
				for (const item of result.items) {
					const node = el('li');
					node.append(el('strong', [item.fullname || item.user_id, item.datetime].filter(Boolean).join(' · ')), el('p', item.comment));
					list.append(node);
				}
			}
			const buttons = [close()];
			if (comment) buttons.push(saveButton(() => {
				if (!form.reportValidity()) return;
				return mutate({ action: 'comment', id: row.id, comment: comment.value }, text.saved, async () => { comment.value = ''; await refresh(); });
			}, text.add_comment));
			show(text.comments, form, buttons);
			try { await refresh(); } catch (error) { if (token === generation) dialogError(error); }
		}

		function detail(context) {
			const { entry, data, activity } = context.payload;
			const wrapper = el('div');
			wrapper.className = 'crm-entry-details';
			const left = el('section'), right = el('section');
			const dl = el('dl'), payload = el('dl');
			const pair = (target, key, value) => target.append(el('dt', key), el('dd', display(value)));
			left.append(el('h4', text.cs_grid_details), dl);
			right.append(el('h4', text.typed_data), payload);
			for (const key of ['id', 'uuid', 'name', 'type', 'typename', 'archive', 'dellock', 'connections', 'created', 'changed', 'tags']) pair(dl, text[key], entry[key]);
			pair(dl, text.comments, activity.comment_count);
			for (const key of ['created', 'lastchanged']) if (activity[key]) pair(dl, text[key === 'created' ? 'created_by' : 'changed_by'], [activity[key].fullname, activity[key].datetime].filter(Boolean).join(' · '));
			for (const [key, value] of Object.entries(data)) pair(payload, key, value);
			if (!Object.keys(data).length) right.append(el('p', text.no_fields));
			wrapper.append(left, right);
			return wrapper;
		}

		function requestMapping(query) {
			return {
				action: 'list', page: query.page || 1, pageSize: query.pageSize || 50,
				search: query.search || '', sort: query.sortKey || 'id', direction: query.sortDirection || 'desc',
				filters: grid?.getState().filters || {}
			};
		}
		const exportOptions = config.exportOptions;
		const canCopy = exportOptions.exporters.some(item => item.name === 'jsonreportexporter');
		async function exportRecords(request) {
			return post({ ...request, request: requestMapping(grid.getState().query) }, config.exportEndpoint);
		}
		async function copyRecords(ids, single = false) {
			try {
				const response = await exportRecords({ exporter: 'jsonreportexporter', scope: 'selected', fields: exportOptions.defaultFields, selectedRowIds: ids });
				const result = await response.json();
				if (!alive() || !Array.isArray(result.rows) || result.rows.length !== ids.length) throw new Error(text.export_failed);
				if (!navigator.clipboard || !window.isSecureContext) throw new Error(text.preset_export_clipboard_failed);
				await navigator.clipboard.writeText(JSON.stringify(single ? result.rows[0] : result.rows, null, 2));
				if (!alive()) return false;
				report(text.copied);
				return true;
			} catch (error) { report(error.message || text.export_failed, true); return false; }
		}
		async function download(request) {
			const response = await exportRecords(request);
			const blob = await response.blob();
			if (!alive()) return;
			const url = URL.createObjectURL(blob);
			const link = el('a');
			link.href = url;
			link.download = 'crm-entries.' + (request.exporter === 'csvreportexporter' ? 'csv' : 'json');
			document.body.append(link);
			try { link.click(); } finally { link.remove(); URL.revokeObjectURL(url); }
		}
		const actions = {
			name: 'crmEntryActions',
			layoutContributions: [{ zone: 'toolbar', order: 5, render() {
				const container = el('div'); container.className = 'mg-inline-buttons';
				if (catalog.canCreate) {
					const add = el('button', text.new_entry);
					add.type = 'button'; add.className = 'mg-button crm-add';
					add.addEventListener('click', () => editor());
					container.append(mg.addControlIcon(add, 'plus-lg'));
				}
				const reload = el('button', text.reload);
				reload.type = 'button'; reload.className = 'mg-button';
				reload.addEventListener('click', () => grid.reload({ page: 1 }));
				container.append(mg.addControlIcon(reload, 'arrow-clockwise'));
				return container;
			} }]
		};
		const adapter = new mg.AjaxAdapter({
			url: config.endpoint, method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
			fetchOptions: { credentials: 'same-origin', cache: 'no-store', signal: lifetime.signal },
			mapRequest: requestMapping,
			mapResponse(response) {
				if (response?.status !== 'ok' || !Array.isArray(response.data?.rows) || !Number.isInteger(response.data.total) || response.data.total < 0) throw new Error(response?.message || text.request_failed);
				return { rows: response.data.rows, total: response.data.total };
			}
		});
		const identity = (value, row) => {
			const node = el('div'); node.className = 'crm-entry-cell';
			node.append(mg.createCellLabel(value || row.id, { icon: 'file-earmark-text' }), el('small', row.id));
			return node;
		};
		const sorts = keys => ({ sortOptions: keys.map(key => ({ key, label: text[key] })) });
		const editable = context => context.row.editable === true;
		const allEditable = context => context.selectedRowIds.length <= 100 && context.selectedRows.length === context.selectedRowIds.length && context.selectedRows.every(row => row.editable === true);
		grid = new mg.ModularGrid(root.querySelector('[data-grid]'), {
			strings: strings('cs_grid_'), dataMode: 'server', adapter,
			server: { searchDebounceMs: 220, watchStateKeys: ['query', 'filters'] },
			pageSize: 50, features: { paging: false }, sort: { key: 'id', direction: 'desc' },
			layout: { type: 'stack', children: [
				{ type: 'zone', key: 'toolbar' }, { type: 'zone', key: 'filters' },
				{ type: 'view', key: 'main', className: 'mg-admin-table-view' }, { type: 'zone', key: 'footerInfo' }
			] },
			plugins: [actions, mg.SearchPlugin, mg.FiltersPlugin, mg.HeaderMenuPlugin, mg.InfoPlugin, mg.ActionStatusPlugin,
				mg.ColumnVisibilityPlugin, mg.ResetPlugin, mg.RowActionsPlugin, mg.RowDetailPlugin, mg.SelectionPlugin,
				mg.BulkActionsPlugin, mg.ExportPlugin, mg.InfiniteScrollPlugin],
			pluginOptions: {
				search: { zone: 'toolbar', order: 10, label: text.cs_grid_search, placeholder: text.search_entries },
				reset: { zone: 'toolbar', order: 20, label: text.cs_grid_reset, sections: ['query', 'filters', 'columns', 'detailView', 'selection'] },
				filters: { zone: 'filters', order: 10, stateKey: 'filters', showClearButton: true, clearLabel: text.cs_grid_clearFilters, fields: [
					{ key: 'archive', label: text.archive, type: 'select', options: [
						{ value: '', label: text.all_states }, { value: 'none', label: text.active }, { value: 'archived', label: text.archived }
					] },
					{ key: 'type', label: text.type, type: 'select', options: [{ value: '', label: text.all_types }, ...catalog.types.map(t => ({ value: t, label: t }))] },
					{ key: 'tag', label: text.tags, type: 'text', placeholder: text.filter_tag },
					{ key: 'module', label: text.module, type: 'text', placeholder: text.filter_module }
				] },
				columnVisibility: { zone: '' },
				info: { zone: 'footerInfo', order: 10, displayMode: 'loaded' },
				actionStatus: { zone: 'footerInfo', order: 20, element: status },
				rowActions: {
					headerMenu: { enabled: true, items: [{ type: 'columnVisibility', label: text.cs_grid_columns, showReset: true, resetLabel: text.cs_grid_resetColumns }] },
					items: [
						{ key: 'edit', label: text.edit, isVisible: editable, onClick: c => editor(c.row) },
						{ key: 'duplicate', icon: 'copy', label: text.duplicate, isVisible: c => catalog.canCreate && editType(c.row), onClick: c => editor(c.row, true) },
						{ key: 'relations', icon: 'link-45deg', label: text.relations, onClick: c => relationDialog(c.row) },
						{ key: 'comments', icon: 'file-earmark-text', label: text.comments, onClick: c => commentDialog(c.row) },
						{ key: 'archive', icon: 'folder', label: text.archive_entry, isVisible: c => editable(c) && !c.row.archive, onClick: c => archive([c.row.id], true) },
						{ key: 'restore', icon: 'arrow-counterclockwise', label: text.restore_entry, isVisible: c => editable(c) && c.row.archive, onClick: c => archive([c.row.id], false) },
						{ key: 'delete', label: text.delete, isVisible: editable, onClick: c => confirmAction(text.delete, text.delete_confirm.replace('{id}', c.row.id), { action: 'delete', id: c.row.id }, text.deleted, true) },
						{ key: 'copy-clipboard', group: 'export', icon: 'copy', label: text.copy_to_clipboard, visible: canCopy, onClick: c => copyRecords([c.row.id], true) }
					]
				},
				rowDetail: {
					rowIdKey: 'id', cache: false, clearOnDataReload: true, clearOnAppend: false,
					fullscreen: { label: text.fullscreen, exitLabel: text.exit_fullscreen, unavailableLabel: text.fullscreen_unavailable, onError: () => report(text.request_failed, true) },
					asyncDetail: { load: c => post({ action: 'detail', id: c.rowId }), render: detail, renderError: () => el('p', text.request_failed) }
				},
				selection: { rowIdKey: 'id', showSummary: false, selectPageLabel: text.preset_select_loaded, rowLabel: row => text.cs_grid_selected + ': ' + row.id },
				bulkActions: { zone: 'toolbar', order: 30, rowIdKey: 'id', items: [
					{ key: 'copy-selected-clipboard', label: text.copy_selected_entries, icon: 'copy', visible: canCopy, requiresLoadedRows: false, successLabel: text.copied, onClick: c => copyRecords(c.selectedRowIds) },
					{ key: 'archive-selected', icon: 'folder', label: text.archive_entry, isVisible: allEditable, onClick: c => archive(c.selectedRowIds, true) },
					{ key: 'restore-selected', icon: 'arrow-counterclockwise', label: text.restore_entry, isVisible: allEditable, onClick: c => archive(c.selectedRowIds, false) },
					{ key: 'clear-selection', icon: 'x-circle-fill', label: text.clear_selection, command: 'clearSelection' }
				] },
				export: {
					...exportOptions, zone: 'toolbar', order: 100, buttonLabel: text.cs_grid_export, defaultScope: 'selected',
					scopes: [{ key: 'selected', label: text.export_scope_selected }, { key: 'filtered', label: text.export_scope_filtered }, { key: 'all', label: text.export_scope_all }],
					labels: { formatTab: text.export_tab_format, dataTab: text.export_tab_data, fieldsTab: text.export_tab_fields, run: text.export_run,
						working: text.export_working, failed: text.export_failed, noFields: text.export_no_fields, noSelection: text.export_no_selection },
					onExport: download
				},
				infiniteScroll: { threshold: 180, pageSize: 50, containerSelector: '.mg-table-scroll' }
			},
			columns: [
				{ key: 'name', label: text.name, width: 260, headerMenu: { ...sorts(['name', 'id']), defaultSortKey: 'name' }, render: identity },
				{ key: 'archive', label: text.archive, width: 155, render: value => mg.createStatusPill(value ? text.archived : text.active, value ? 'disabled' : 'active') },
				{ key: 'typename', label: text.type, width: 175, headerMenu: sorts(['typename', 'type']), render(value, row) {
					const node = el('div'); node.className = 'crm-entry-cell';
					node.append(mg.createCellPill(value || text.not_specified, { tone: 'category' }));
					if (value !== row.type) node.append(el('small', row.type));
					return node;
				} },
				{ key: 'tags', label: text.tags, width: 200, sortable: false, render: value => mg.createCellPills(value, { limit: 3, emptyText: text.not_specified }) },
				{ key: 'connections', label: text.connections, width: 120 },
				{ key: 'changed', label: text.changed, width: 165 },
				{ key: 'created', label: text.created, width: 165 },
				{ key: 'dellock', label: text.dellock, width: 115, visible: false, render: value => value ? text.cs_grid_yesLabel : text.cs_grid_noLabel },
				{ key: 'uuid', label: text.uuid, width: 235, visible: false, sortable: false }
			]
		});
		grid.events.on('data:error', event => {
			if (event.status === 401 || event.status === 403) {
				if (!pending) dialog.close();
				report(text.denied, true);
			} else report(text.request_failed, true);
		});
		await grid.init();
	} catch (error) {
		report(error?.message === text.denied ? text.denied : text.request_failed, true);
		destroy();
	}
}

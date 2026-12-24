define(["./tools", "./panels", "./sales", "./attachments", "./canvas", "./transfer", "./review", "./layout", "./dynamic", "./delivery", "./workspace", "./resources", "./creative", "./navigation", "mage/translate", "mage/cookies"],
function (ui, panels, sales, attachments, canvas, transfers, review, layout, dynamicFactory, delivery, workspaceFactory, resourceFactory, creativeFactory, nav, $t) {
    'use strict';

    const {escape: e, t, clone, button: btn, option} = ui;
    const icon = `<svg viewBox="0 0 42 42" width="36" height="36" fill="none" aria-hidden="true">
        <rect width="42" height="42" rx="12" fill="#163D3C"/><path stroke="#C1F29C" stroke-width="2.4" stroke-linejoin="round"
        d="M8 13h26v17H8zM8 13l13 10 13-10M9 29l8-8m16 8-8-8"/></svg>`;
    const artwork = `<svg viewBox="0 0 420 224" aria-hidden="true" class="ke-art" fill="none">
        <circle cx="224" cy="135" r="118" fill="#386462"/><circle cx="224" cy="135" r="145" stroke="#52807D" stroke-dasharray="2 7"/>
        <g transform="rotate(-11 203 136)">
        <path d="M101 110L207 33l107 77v123H101z" fill="#A2D8A5"/><path d="M101 110l106 70 107-70" fill="#628F7D"/>
        <rect x="126" y="52" width="163" height="164" rx="8" fill="#F7F9EE"/>
        <path d="M146 78h44" stroke="#1B4544" stroke-width="7"/><path d="M146 102h117M146 115h94M146 128h108" stroke="#B6CBC2" stroke-width="5"/>
        <circle cx="254" cy="78" r="11" fill="#F69077"/><path d="M101 110l106 70 107-70v123H101z" fill="#BDEC99"/>
        <path d="M101 232l106-75 107 75" stroke="#78B887" stroke-width="2" fill="#D1F6AB"/></g>
        <path d="M320 58h44m-22-22v44M57 138h30M72 123v30" stroke="#EAFAAC" stroke-width="3"/>
        <circle cx="301" cy="23" r="5" fill="#F69272"/><circle cx="95" cy="43" r="8" fill="#88B891"/></svg>`;

    return function (config, root) {
        const $ = sel => root.querySelector(sel);
        const $$ = sel => Array.from(root.querySelectorAll(sel));
        const stores = config.stores;
        const events = config.events;
        const prefs = nav.preferences(config.admin, config.advancedEditor);
        const state = {assistanceProvider: config.assistanceProvider, can: config.can, permissions: config.can, stores, events, list: config.list, query: '', filter: '', status: '', doc: null,
            pins: [], mode: 'desktop', level: prefs.level, tab: 'block', index: 0, phrases: {}};
        const storeFor = id => stores.find(s => s.id === Number(id));
        const scopeName = row => row.scope === 'default' ? $t('All stores') : storeFor(row.store_id)?.name || '—';
        const status = row => row.assigned ? (row.version === row.published ? 'Assigned' : 'Changes pending') :
            row.published ? 'Published' : 'Draft';
        const selection = row => ({id: row.id, version: row.version, published: row.published, assigned: row.assigned});
        const pageSize = 20, selectionLimit = 60;
        let favorites = false, savedView = '', searchHits = null, searchToken = 0, searching = false, matching = new Set();
        let page = 0, thumbTimer, rowEpoch = 0, trigger;
        let selected = new Set(), undo = [], redo = [], saved = '', lastInput, stamp = 0, timer, tick = 0;
        let busy = false, drag = null, picker = null, dialogAction, output = null, previousFocus;
        let previewRequest, searchRequest;
        const dirty = () => state.doc && (state.inline || JSON.stringify(state.doc) !== saved);
        const discard = () => !dirty() || window.confirm($t('Discard unsaved changes?'));
        const block = () => layout.get(state.doc.design.blocks, state.index);
        const storeOptions = current => stores.map(s => option(s.id, `${s.name} · ${s.locale}`, current)).join('');
        const scopeOptions = current => option('stores', $t('Selected store view'), current) + option('default', $t('All stores (default scope)'), current);
        const scopeFields = (store, scope) => `<div class="ke-pair"><label class="ke-field"><span>${t('Design store')}</span>
            <select data-store>${storeOptions(store)}</select></label><label class="ke-field"><span>${t('Assignment scope')}</span>
            <select data-scope>${scopeOptions(scope)}</select></label></div>`;
        root.innerHTML = `<div data-body></div><div class="ke-toast" role="status" hidden></div>
            <dialog class="ke-dialog" aria-labelledby="ke-title"></dialog><input type="file" hidden data-input>`;
        const container = $('[data-body]'), dialog = $('dialog'), toast = $('.ke-toast'), input = $('[data-input]');
        let toastTimer;
        nav.bind(root);

        const transfer = transfers({api, modal, dialog, state, events, stores, storeOptions, scopeOptions, selection, home, edit, tell, run});

        const reviewer = {api, state, dialog, modal, remember, refresh, run, tell, root, events, stores, storeOptions,
            selection, dirty, edit, home, block, insert, click, admin: config.admin, canvas, storeFor};
        const dynamic = dynamicFactory(reviewer);
        const workspace = workspaceFactory(reviewer);
        const library = resourceFactory(reviewer);
        const creative = creativeFactory({...reviewer, scopeFields});
        let clipboard;
        const thumbnail = row => !row.thumb ? '' : `<button type="button" class="ke-thumb" data-act="quick" data-value="${row.id}"
            aria-label="${t('Preview')} ${e(row.name)}" style="--ke-cover:${e(row.thumb.surface)};--ke-tint:${e(row.thumb.accent)}">
            ${row.thumb.blocks.map(type => `<i class="ke-mini-${e(type)}"></i>`).join('')}</button>`;


        function tell(text, error = false) {
            clearTimeout(toastTimer);
            toast.textContent = text;
            toast.hidden = false;
            toast.classList.toggle('ke-error', error);
            toastTimer = setTimeout(() => { toast.hidden = true; }, error ? 8500 : 3500);
        }

        async function api(operation, payload = {}, file, signal) {
            const form = new FormData();
            form.set('operation', operation);
            form.set('form_key', window.FORM_KEY);
            form.set('payload', JSON.stringify(payload));
            if (file) form.set('asset', file);
            let response;
            try {
                response = await fetch(config.url, {method: 'POST', body: form, credentials: 'same-origin', signal,
                    headers: {'X-Requested-With': 'XMLHttpRequest'}});
            } catch (error) {
                if (error.name === 'AbortError') throw error;
                throw new Error($t('Connection lost. Check your connection and any changes before trying again.'));
            }
            const data = await response.json().catch(() => null);
            if (!data?.ok) {
                if (data?.message) throw new Error(data.message);
                if (response.status === 413) throw new Error($t('The upload is too large. Choose a smaller file.'));
                if (response.status === 401 || response.redirected) {
                    throw new Error($t('Sign in to Magento in another tab, then return to this page.'));
                }
                throw new Error($t('Magento could not complete the request. Check your changes before trying again.'));
            }
            return data.data;
        }

        async function run(task) {
            if (busy) return;
            try {
                trigger = document.activeElement;
                busy = true;
                root.setAttribute('aria-busy', 'true');
                container.inert = true;
                if (dialog.open) {
                    dialog.setAttribute('aria-busy', 'true');
                    for (const section of dialog.querySelectorAll(':scope > .ke-modal-main, :scope > footer')) section.inert = true;
                    const error = dialog.querySelector('[data-error]');
                    if (error) error.textContent = '';
                }
                return await task();
            } catch (error) {
                if (dialog.open) {
                    const message = dialog.querySelector('[data-error]');
                    if (message) message.textContent = error.message;
                } else tell(error.message, true);
            } finally {
                container.inert = false;
                dialog.removeAttribute('aria-busy');
                for (const section of dialog.querySelectorAll(':scope > .ke-modal-main, :scope > footer')) section.inert = false;
                const origin = trigger;
                trigger = null;
                root.removeAttribute('aria-busy');
                busy = false;
                if (origin?.isConnected && !origin.disabled && !canvas.active($('.ke-canvas iframe')) &&
                    (document.activeElement === document.body ||
                    document.activeElement === dialog) && dialog.open === dialog.contains(origin)) {
                    origin.focus({preventScroll:true});
                }
            }
        }

        function modal(title, content, accept = '', action) {
            if (!dialog.open) previousFocus = trigger && container.contains(trigger) ? trigger : document.activeElement;
            dialog.classList.remove('ke-wide');
            dialogAction = action;
            dialog.innerHTML = `<div class="ke-line"><h2 id="ke-title" tabindex="-1">${t(title)}</h2>${btn('close', '×', 'ke-quiet', '', 'aria-label="Close"')}</div>
                <div class="ke-modal-main">${content}</div><div role="alert" data-error></div>
                <footer>${btn('close', accept ? 'Cancel' : 'Close')}${accept ? btn('accept', accept, 'ke-primary') : ''}</footer>`;
            if (!dialog.open) dialog.showModal();
            dialog.scrollTop = 0;
            dialog.querySelector('.ke-modal-main').scrollTop = 0;
            dialog.querySelector('#ke-title').focus({preventScroll:true});
        }

        function persist() {
            if (!prefs.save()) tell($t('Your preference will last until this page is closed.'), true);
        }

        function resetSearch() {
            searchRequest?.abort();
            searchToken++;
            searching = false;
            searchHits = null;
            savedView = '';
        }

        function clearFilters() {
            resetSearch();
            favorites = false;
            state.filter = state.query = state.status = '';
            updateFilters();
        }

        function updateFilters() {
            $('[data-query]').value = state.query;
            $('[data-filter]').value = state.filter;
            $('[data-status]').value = state.status;
            rows(true);
        }

        function home(options = {}) {
            const returning = state.doc;
            if (options.fresh) {
                resetSearch();
                favorites = false;
                state.query = state.filter = state.status = '';
                page = 0;
            }
            tick++;
            previewRequest?.abort();
            searchRequest?.abort();
            clearTimeout(timer);
            state.doc = null;
            selected.clear();
            const empty = !state.list.length;
            const canStart = events.sales_email_order_template && stores.length;
            const repeatSearch = state.query.trim() && (searching || searchHits);
            searchHits = null;
            searching = false;
            searchToken++;
            container.innerHTML = `<div class="ke-hero ${empty ? '' : 'ke-compact'}"><div>
                <div class="ke-kicker">KRAMKIT &nbsp; / &nbsp; ${t('COMMUNICATIONS')}</div>
                <h2>${t('Email Studio')}</h2>
                ${empty ? `<p>${t('Start with order emails or choose another event. You can try a design without changing live emails.')}</p>` : ''}
                </div><div class="ke-actions">${btn('quick-start', 'Quick Start', 'ke-bright')}
                ${btn('new', '+ New design', 'ke-glass')}</div>${empty ? artwork : ''}</div>
                ${workspace.homeBar()}
                ${empty ? `<section class="ke-first"><div><h2>${t('Try your first email')}</h2>
                    <p>${t('Open an example, click the text to edit it, then check the mobile preview. Save a draft when you are ready.')}</p></div>
                    ${canStart ? btn('example','Try an order email','ke-primary') : btn('new','Browse events','ke-primary')}</section>` : ''}
                <div class="ke-library" ${empty ? 'hidden' : ''}>
                <div class="ke-line"><h2>${t('Your designs')}</h2>
                <div class="ke-actions"><button type="button" class="ke-btn ke-favorites" data-act="favorites" aria-pressed="false">
                    <span aria-hidden="true">★</span> ${t('Favorites')}</button>
                    <select aria-label="${t('Saved filters')}" data-view hidden></select>
                    ${btn('refresh', '↻', '', '', 'aria-label="Refresh" title="Refresh"')}</div></div>
                <div class="ke-filterbar">
                <input type="search" data-query maxlength="120" aria-label="${t('Search designs')}" placeholder="${t('Name, event or ID')}">
                <select data-filter aria-label="${t('Filter stores')}">${option('', $t('Every store'), state.filter)}${storeOptions(state.filter)}</select>
                <select data-status aria-label="${t('Filter status')}">${option('', $t('Any status'), state.status)}
                ${['Draft', 'Published', 'Assigned', 'Changes pending'].map(s => option(s, $t(s), state.status)).join('')}
                <optgroup label="${t('Workflow')}">${[['review','In review'],['approved','Approved'],['scheduled','Scheduled'],['failed','Needs attention']]
                    .map(([value,label]) => option(value, $t(label), state.status)).join('')}</optgroup></select></div>
                <div class="ke-actions ke-filter-actions">
                    ${btn('search-text','Include email text ↵','ke-quiet')}
                    <small role="status" data-search-status></small>
                    ${btn('save-view','Save filters','ke-quiet') + btn('remove-view','Remove saved filters','ke-quiet')}
                    ${btn('clear-filters','Clear filters','ke-quiet')}
                </div>
                <div data-bulk></div><div data-rows></div></div><h2>${t('Start with an event')}</h2>
                <div class="ke-groups">${[...new Set(Object.values(events).map(event => event.group))].map(group =>
                    `<button data-act="group" data-value="${e(group)}"><strong>${t(group)}</strong>
                    <span>${Object.values(events).filter(event => event.group === group).length} ${t('events')} &nbsp; ↗</span></button>`).join('')}</div>`;
            $('[data-query]').value = state.query;
            rows();
            const restoreFocus = () => {
                if (!returning || state.doc || dialog.open || document.activeElement !== document.body) return;
                const button = returning.id && $('[data-act="open"][data-value="' + returning.id + '"]');
                const target = button || (empty ? $('[data-act="example"]') || $('[data-act="new"]') : $('[data-query]'));
                target?.focus({preventScroll:true});
                target?.scrollIntoView({block:'nearest'});
            };
            if (repeatSearch) searchText().then(restoreFocus);
            else if (returning) requestAnimationFrame(restoreFocus);
        }

        function viewControls() {
            const select = $('[data-view]');
            select.hidden = !prefs.views.length;
            select.innerHTML = option('', $t('Saved filters'), savedView) +
                prefs.views.map((view,i) => option(i, view.name, savedView)).join('');
            const filtered = favorites || state.filter || state.status || state.query;
            $('[data-act=clear-filters]').hidden = !filtered;
            $('[data-act=save-view]').hidden = !filtered || savedView !== '' || searching;
            $('[data-act=remove-view]').hidden = savedView === '';
            $('[data-act=favorites]').setAttribute('aria-pressed', String(favorites));
            $('[data-act=search-text]').hidden = !state.query.trim() || searching || !!searchHits;
            $('[data-search-status]').textContent = searching ? $t('Searching email text…') :
                searchHits ? $t('Including saved subjects and email text') : '';
        }

        async function searchText() {
            const term = state.query.trim();
            if (!term || searching || searchHits) return;
            const token = ++searchToken;
            searching = true;
            viewControls();
            try {
                searchRequest = new AbortController();
                const ids = await api('search_text', {term}, null, searchRequest.signal);
                if (token !== searchToken || state.doc) return;
                if (!Array.isArray(ids)) throw new Error($t('Email search is unavailable. Reload the page and try again.'));
                searchHits = new Set(ids);
                searching = false;
                rows(true);
            } catch (error) {
                if (token !== searchToken || state.doc) return;
                searching = false;
                viewControls();
                tell(error.message, true);
            }
        }

        function saveView() {
            if (prefs.views.length >= 12) return tell($t('Remove a saved filter before adding another.'), true);
            modal('Save filters', ui.field('Filter name','view-name','','text','maxlength="48" autocomplete="off"') +
                `<small>${t('The search and filters will be stored in this browser for your admin account.')}</small>`,
                'Save filters', () => {
                    const name = dialog.querySelector('[data-field=view-name]').value.trim();
                    if (!name || prefs.views.some(v => v.name.toLowerCase() === name.toLowerCase())) {
                        throw new Error($t('Enter a unique filter name.'));
                    }
                    savedView = String(prefs.views.length);
                    prefs.views.push({name,query:state.query,store:state.filter,status:state.status,favorites,content:!!searchHits});
                    persist();
                    dialog.close();
                    viewControls();
                });
            dialog.querySelector('input').focus();
        }

        function useView(index) {
            if (index === '') return clearFilters();
            const view = prefs.views[+index];
            if (!view) return;
            resetSearch();
            savedView = index;
            state.query = view.query.slice(0,120);
            if (view.store && !storeFor(view.store)) {
                state.filter = view.store;
                const unknown = document.createElement('option');
                unknown.value = view.store;
                unknown.textContent = $t('Unavailable store');
                $('[data-filter]').append(unknown);
            } else state.filter = view.store;
            state.status = view.status;
            favorites = !!view.favorites;
            updateFilters();
            if (view.content) searchText();
        }

        function updateSelection() {
            const boxes = $$('[data-select]'), all = $('[data-all]');
            const chosen = boxes.filter(box => box.checked).length;
            const full = selected.size >= selectionLimit;
            for (const box of boxes) box.disabled = full && !box.checked;
            if (all) {
                all.checked = chosen === boxes.length;
                all.indeterminate = chosen > 0 && !all.checked;
                all.disabled = full && !chosen;
            }
            bulk();
        }

        function covers(pageRows, epoch) {
            clearTimeout(thumbTimer);
            const missing = pageRows.filter(row => !row.thumb);
            if (!missing.length) return;
            thumbTimer = setTimeout(async () => {
                if (state.doc || epoch !== rowEpoch) return;
                try {
                    const result = await api('thumbnails', {ids: missing.map(row => row.id)});
                    if (state.doc || epoch !== rowEpoch) return;
                    for (const row of missing) {
                        const cover = result?.[row.id];
                        if (row.version !== cover?.version || !cover.thumb) continue;
                        row.thumb = cover.thumb;
                        const slot = $('[data-cover="' + row.id + '"]');
                        if (slot) slot.innerHTML = thumbnail(row);
                    }
                } catch (_) { /* A missing cover must never prevent opening a draft. */ }
            }, 120);
        }

        function rows(reset = false) {
            if (reset) page = 0;
            const term = state.query.trim().toLowerCase();
            const visible = state.list.filter(row => (!favorites || prefs.stars.has(row.id)) &&
                (!state.filter || row.store_id === +state.filter) &&
                (!state.status || state.status === status(row) || state.status === row.workflow) &&
                (searchHits?.has(row.id) || [row.name, events[row.source]?.label, row.source, '#' + row.id,
                    row.template_id ? '#' + row.template_id : ''].join(' ').toLowerCase().includes(term)));
            matching = new Set(visible.map(row => row.id));
            viewControls();
            const last = Math.max(0, Math.ceil(visible.length / pageSize) - 1);
            page = Math.min(last, Math.max(page, 0));
            const first = page * pageSize, subset = visible.slice(first, first + pageSize);
            const pager = `<div class="ke-line ke-pages"><span role="status">${visible.length ?
                (first + 1) + '–' + (first + subset.length) + ' / ' + visible.length : '0'} ${t('designs')}</span>
                ${last ? `<div class="ke-actions">${btn('page-prev','Previous','','',page ? '' : 'disabled')}
                    ${btn('page-next','Next','','',page < last ? '' : 'disabled')}</div>` : ''}</div>`;
            $('[data-rows]').innerHTML = pager + (visible.length ? `<div class="ke-table-wrap"><table class="ke-table"><thead><tr>
                <th><label class="ke-page-select"><input type="checkbox" data-all aria-label="${t('Select this page')}"><span>${t('Select this page')}</span></label></th>
                ${['Design', 'Scope', 'Status', 'Revision', 'Updated', ''].map(name => `<th>${t(name)}</th>`).join('')}</tr></thead>
                <tbody>${subset.map(row => `<tr><td><input aria-label="${e(row.name)}" type="checkbox" data-select="${row.id}"
                    ${selected.has(row.id) ? 'checked' : ''}></td><td><button type="button" data-act="favorite" class="ke-star"
                    data-value="${row.id}" aria-pressed="${prefs.stars.has(row.id)}" aria-label="${t('Favorite')} ${e(row.name)}">
                    <span aria-hidden="true">${prefs.stars.has(row.id) ? '★' : '☆'}</span></button><span data-cover="${row.id}">${thumbnail(row)}</span>${btn('open', row.name, 'ke-name', row.id)}
                    <small>${e(events[row.source]?.label || row.source)}</small></td><td>${e(scopeName(row))}</td>
                    <td><span class="ke-badge ${row.workflow === 'failed' ? 'ke-attention' : row.assigned ? 'ke-active' : ''}">${t(status(row))}</span><small>${e(workspace.workflowLabel(row))}</small></td>
                    <td>v${row.version}${row.template_id ? `<small>Magento #${row.template_id} · v${row.published}</small>` : ''}</td>
                    <td><time title="${e(row.updated)} UTC">${e(nav.stamp(row.updated))}</time></td><td>${btn('open', 'Edit', '', row.id)}</td></tr>`).join('')}</tbody></table></div>` :
                `<div class="ke-empty">${state.list.length ? t('No designs match these filters.') :
                    `${t('Your first draft will appear here.')} ${btn('new', 'Browse events →', 'ke-quiet')}`}</div>`);
            covers(subset, ++rowEpoch);
            updateSelection();
        }

        function bulk() {
            const hidden = [...selected].filter(id => !matching.has(id)).length;
            if (hidden) {
                $('[data-bulk]').innerHTML = `<div class="ke-batch ke-actions">
                    <strong>${selected.size} ${t('selected')} · ${hidden} ${t('outside these filters')}</strong>
                    ${btn('clear-selection-filters','Show all designs') + btn('keep-visible','Keep matching only') + btn('none','Clear selection','ke-quiet')}</div>`;
                return;
            }
            $('[data-bulk]').innerHTML = !selected.size ? '' : `<div class="ke-batch ke-actions">
                <strong>${selected.size} / ${selectionLimit} ${t('selected')}</strong>${state.can.publish ?
                    btn('publish', 'Publish') + btn('assign', 'Publish & assign') + btn('restore', 'Restore assignments') : ''}
                    ${state.can.transfer ? btn('package', 'Export ZIP') : ''}
                    ${state.can.delete ? btn('delete', 'Delete drafts') : ''}${btn('none', 'Clear', 'ke-quiet')}</div>`;
        }

        function start(group) {
            picker = {key: 'tide', chosen: new Set()};
            const groups = [...new Set(Object.values(events).map(event => event.group))];
            modal('Start a design', scopeFields(stores[0].id, 'stores') + `<h3>${t('Choose a style')}</h3>
                <div data-themes>${ui.gallery(picker.key)}</div><div class="ke-line"><h3>${t('Choose events')}</h3>
                ${btn('pick-all', 'Select visible', 'ke-quiet')}</div><div class="ke-actions">
                <select data-group aria-label="${t('Event group')}">${option('', $t('All events'), group)}${groups.map(g => option(g, $t(g), group)).join('')}</select>
                <input type="search" data-search aria-label="${t('Find an event')}" placeholder="${t('Find an event')}"></div>
                <div class="ke-choices" data-choices></div><small data-count></small>`, 'Continue', async () => {
                if (!picker.chosen.size) throw new Error($t('Choose one or more events.'));
                const items = [...picker.chosen].map(source =>
                    ui.starter(source, events[source], storeFor($('[data-store]').value), $('[data-scope]').value, picker.key));
                if (items.length === 1) {
                    dialog.close();
                    edit(items[0], [], null, {starter:true});
                } else {
                    const result = await api('save', {items});
                    state.list = result.list;
                    dialog.close();
                    home({fresh:true});
                    tell($t('Drafts created. No store settings have changed.'));
                }
            });
            dialog.classList.add('ke-wide');
            if (state.can.assistance) {
                dialog.querySelector('[data-act=accept]').insertAdjacentHTML('beforebegin',
                    btn('start-ai', 'Design with AI', '', '', 'hidden'));
            }
            dialog.querySelector('[data-store]').onchange = dialog.querySelector('[data-scope]').onchange = starterGallery;
            choices();
            starterGallery();
        }

        function starterGallery() {
            const button = dialog.querySelector('[data-act=start-ai]');
            if (button) button.hidden = picker.chosen.size !== 1 || !!events[[...picker.chosen][0]].fragment;
            const source = [...picker.chosen][0] || $('[data-event]')?.dataset.event || Object.keys(events)[0];
            creative.renderGallery(storeFor($('[data-store]').value), $('[data-scope]').value, source);
        }

        function choices() {
            const group = $('[data-group]').value, word = $('[data-search]').value.toLowerCase();
            $('[data-choices]').innerHTML = Object.entries(events).filter(([, event]) =>
                (!group || event.group === group) && event.label.toLowerCase().includes(word)).map(([id, event]) =>
                `<label class="ke-check"><input type="checkbox" data-event="${e(id)}" ${picker.chosen.has(id) ? 'checked' : ''}>
                <span>${t(event.label)}<small>${t(event.group)}</small></span></label>`).join('') || t('No events found.');
            $('[data-count]').textContent = `${picker.chosen.size} ${$t('selected. One event opens the editor. Multiple events create drafts.')}`;
        }

        function edit(doc, history = [], baseline = null, recovery) {
            if (!events[doc.source] || !storeFor(doc.store_id)) throw new Error($t('This event or store is unavailable.'));
            state.doc = doc;
            state.inline = false;
            workspace.beginRecovery(recovery);
            state.event = events[doc.source];
            state.index = 0;
            state.tab = 'block';
            state.history = history;
            state.mode = 'desktop';
            state.phrases = {};
            state.entity = 0;
            state.conditions = null;
            output = null;
            saved = baseline ?? (doc.id ? JSON.stringify(doc) : '');
            undo = []; redo = []; lastInput = null;
            container.innerHTML = `<div class="ke-editor" data-editor-level="${state.level}"><div class="ke-top">
                <div class="ke-actions">${btn('back', '← Designs', 'ke-quiet')}${icon}<div><h2 data-name tabindex="-1"></h2>
                <small>${t(state.event.label)} · ${e(scopeName(doc))} · ${e(storeFor(doc.store_id).locale)}</small></div></div>
                <div class="ke-actions"><span data-state></span>${btn('undo', '↶', '', '', 'title="Undo" aria-label="Undo"')}
                ${btn('redo', '↷', '', '', 'title="Redo" aria-label="Redo"')}${btn('history', 'History')}
                ${btn('save', 'Save draft', 'ke-primary')}${state.can.publish ? btn('publish-menu', 'Publish…', 'ke-dark') : ''}</div></div>
                <div class="ke-editor-tools">
                    <div class="ke-tabs" role="group" aria-label="${t('Editor controls')}">
                        ${btn('editor-level', 'Basic', '', 'basic', `aria-pressed="${state.level === 'basic'}"`)}
                        ${btn('editor-level', 'Advanced', '', 'advanced', `aria-pressed="${state.level === 'advanced'}"`)}
                    </div>
                    ${workspace.editorBar()}
                </div>
                <div class="ke-work"><aside class="ke-outline"></aside><main class="ke-stage">
                <div class="ke-bar"><div class="ke-tabs">${['desktop', 'mobile', 'text'].map((m, i) =>
                    btn('mode', ['Desktop', 'Mobile', 'Text'][i], '', m)).join('')}</div>
                <div class="ke-actions">${btn('scenarios', 'Screen tests', 'ke-advanced')}${btn('expand', '⤢', '', '', 'aria-label="Expand preview" title="Expand preview"')}
                ${state.can.orders && /^sales_email_(order|creditmemo|shipment|invoice)_(guest_)?template$/.test(doc.source) ? btn('entity', 'Data', 'ke-advanced') : ''}
                ${state.can.test ? btn('test-sample', 'Send test') : ''}</div></div>
                <div class="ke-inbox"><button data-act="panel" data-value="message" data-subject></button><small data-snippet></small></div>
                <div class="ke-canvas"><iframe title="${t('Email preview')}" sandbox="allow-same-origin" referrerpolicy="no-referrer"></iframe><pre hidden></pre></div>
                <div class="ke-checks" role="status"></div></main><aside class="ke-inspector"></aside></div></div>`;
            searchRequest?.abort();
            state.customTokens = {};
            api('dynamic_variables', {source: doc.source, store_id: doc.store_id}).then(data => {
                if (state.doc === doc) state.customTokens = Object.fromEntries(data.variables.map(v => ['kk_global.' + v.code, v.label]));
            }).catch(() => {});
            refresh();
            const heading = $('[data-name]');
            requestAnimationFrame(() => {
                if (!heading.isConnected || dialog.open || document.activeElement !== document.body) return;
                heading.focus({preventScroll:true});
                heading.scrollIntoView({block:'nearest'});
            });
        }

        function sync() {
            const serialized = state.inline ? null : JSON.stringify(state.doc);
            const modified = state.inline || serialized !== saved;
            $('[data-name]').textContent = state.doc.name || $t('Untitled');
            $('[data-state]').textContent = modified ? $t('Unsaved') : `v${state.doc.version} · ${$t(status(state.doc))}`;
            $('[data-act="undo"]').disabled = !undo.length && !state.inline;
            $('[data-act="redo"]').disabled = !redo.length || state.inline;
            $('[data-act="history"]').disabled = !state.history.length;
            $('[data-act="save"]').disabled = !modified;
            workspace.autosave(modified, serialized);
        }


        function outline() {
            const panel = $('.ke-outline');
            const search = panel.querySelector('[data-find-block]')?.value || '';
            const scroll = panel.scrollTop;
            const groups = new Map($$('.ke-library-group').map(section => [
                section.dataset.category, section.dataset.beforeSearch ?? String(section.open)
            ]));
            panel.innerHTML = panels.outline(state);
            for (const section of $$('.ke-library-group')) {
                const open = groups.get(section.dataset.category);
                if (open !== undefined) section.open = open === 'true';
            }
            const first = panel.querySelector('.ke-library-group');
            first?.insertAdjacentHTML('beforebegin', `<input class="ke-find" type="search" data-find-block value="${e(search)}"
                aria-label="${t('Find blocks')}" placeholder="${t('Search blocks')}">
                <small data-no-blocks role="status" hidden>${t('No matching blocks. Try a shorter search.')}</small>`);
            if (search) findBlocks(search);
            panel.scrollTop = scroll;
        }
        function findBlocks(search) {
            const term = search.trim().toLowerCase();
            $$('.ke-library-group').forEach(section => {
                const buttons = Array.from(section.querySelectorAll('button'));
                buttons.forEach(button => { button.hidden = !button.textContent.toLowerCase().includes(term); });
                section.hidden = buttons.every(button => button.hidden);
                if (term) {
                    section.dataset.beforeSearch ??= String(section.open);
                    section.open = !section.hidden;
                } else if (section.dataset.beforeSearch !== undefined) {
                    section.open = section.dataset.beforeSearch === 'true';
                    delete section.dataset.beforeSearch;
                }
            });
            $('[data-no-blocks]').hidden = !term || !!$('.ke-library-group:not([hidden])');
        }
        function contextMenu(event, path) {
            event.preventDefault();
            if (busy) return;
            if (canvas.active($('.ke-canvas iframe'))) return afterInline(() => contextMenu(event, path));
            hooks.pick(path);
            modal('Block actions', `<div class="ke-actions">${btn('duplicate','Duplicate')}${btn('up','Move up')}${btn('down','Move down')}
                ${btn('block-copy','Copy block')}${clipboard ? btn('block-paste','Paste below') : ''}
                ${state.can.library ? btn('library-pin','Save to library') : ''}${btn('remove','Remove')}</div>`);
        }
        function sidebars() {
            const origin = document.activeElement;
            const refocus = origin?.closest('.ke-outline, .ke-inspector') && origin.dataset.act;
            const inspector = $('.ke-inspector');
            const priorTab = inspector.querySelector('[data-act=panel][aria-pressed=true]')?.dataset.value;
            outline();
            inspector.innerHTML = panels.inspector(state);
            if (priorTab !== state.tab) inspector.scrollTop = 0;
            if (refocus) {
                const target = $$('.ke-work aside button').find(button => button.dataset.act === refocus &&
                    button.dataset.value === origin.dataset.value && !button.disabled);
                target?.focus({preventScroll:true});
            }
            canvas.select($('.ke-canvas iframe'), state.tab === 'block' ? state.index : -1);
            lastInput = null;
        }

        function refresh() {
            if (!block()) state.index = 0;
            sidebars();
            sync();
            mode();
            queue(0);
        }

        function mode() {
            $$('.ke-bar [data-act="mode"]').forEach(b => b.setAttribute('aria-pressed', b.dataset.value === state.mode));
            $('.ke-canvas').classList.toggle('ke-mobile', state.mode === 'mobile');
            $('iframe').hidden = state.mode === 'text';
            $('pre').hidden = state.mode !== 'text';
        }

        const hooks = {
            menu: contextMenu,
            settle: afterInline,
            block: index => layout.get(state.doc?.design.blocks || [], index),
            tokens: () => ({...state.event.tokens, ...state.customTokens}),
            async validateRich(path, key, value) {
                const target = state.doc;
                const current = layout.get(target.design.blocks, path);
                const check = clone(target);
                const item = layout.get(check.design.blocks, path);
                const field = key.split('.')[1];
                item.rich = {...item.rich, [field]: value};
                const clean = await api('validate', {document: check});
                if (state.doc !== target || layout.get(target.design.blocks, path) !== current) {
                    throw new Error($t('The selected block changed. Reopen the text editor.'));
                }
                return layout.get(clean.design.blocks, path).rich[field];
            },
            uploadRich: state.can.upload ? async file => (await api('upload', {kind: 'image'}, file)).src : null,
            context(path, action) {
                state.index = path;
                click(action);
            },
            drop(source, where) {
                if (source.act === 'pick') move(source.value, where);
                else if (Object.hasOwn(ui.events, source.value)) insert(ui.block(source.value), where);
            },
            index: () => state.tab === 'block' ? state.index : -1,
            ready: () => !busy && !!output && !dialog.open,
            pending(active) {
                state.inline = active;
                sync();
            },
            pick(index) {
                state.index = index;
                state.tab = 'block';
                sidebars();
            },
            value(index, field) {
                const b = hooks.block(index);
                if (field.startsWith('rich.')) return b.rich?.[field.slice(5)] ?? null;
                if (!field.startsWith('copy.')) return b.type === 'native' ? null : b[field];
                const key = field.slice(5);
                return b.type === 'native' ? b.copy?.[key] || state.phrases[key] : null;
            },
            change(index, field, value) {
                const b = hooks.block(index);
                if (!b || (!field.startsWith('rich.') && hooks.value(index, field) == null)) return;
                remember();
                if (field.startsWith('rich.')) {
                    const key = field.slice(5);
                    b.rich = {...b.rich, [key]: value};
                    const fragment = document.createElement('template');
                    fragment.innerHTML = value;
                    b[key] = fragment.content.textContent;
                } else if (field.startsWith('copy.')) {
                    const key = field.slice(5);
                    b.copy = {...b.copy};
                    if (!value || value === state.phrases[key]) delete b.copy[key];
                    else b.copy[key] = value;
                } else b[field] = value;
                sidebars();
                sync();
                queue(0);
            },
            image() {
                const item = block();
                modal('Change image', ui.field('Image source', 'image.src', item.src) +
                    (state.can.upload ? btn('image', 'Upload replacement', 'ke-full') : '') +
                    ui.field('Alternative text', 'image.text', item.text) +
                    ui.field('Width (px)', 'image.size', item.size, 'number', 'min="1" max="1200"') +
                    ui.field('Destination', 'image.url', item.url), 'Apply image', async () => {
                    const read = key => dialog.querySelector('[data-field="image.' + key + '"]').value;
                    const values = {src: read('src'), text: read('text'), size: +read('size'), url: read('url')};
                    const check = clone(state.doc);
                    Object.assign(layout.get(check.design.blocks, state.index), values);
                    await api('validate', {document: check});
                    remember();
                    if (item.src !== values.src) detachImage(item);
                    Object.assign(item, values);
                    dialog.close();
                    refresh();
                });
            },
            save: () => { if (dirty()) run(save); },
            undo: redo => click(redo ? 'redo' : 'undo')
        };

        function queue(delay = 380) {
            const serial = ++tick;
            previewRequest?.abort();
            clearTimeout(timer);
            output = null;
            $('.ke-checks').textContent = $t('Rendering…');
            $('.ke-checks').classList.remove('ke-warn');
            timer = setTimeout(async () => {
                try {
                    previewRequest = new AbortController();
                    const data = await api(state.entity ? 'orders' : 'preview', {document: state.doc, entity: state.entity,
                        interactive: !state.entity && !state.conditions, conditions: state.conditions || {}}, null, previewRequest.signal);
                    if (serial !== tick) return;
                    output = data;
                    // The previous frame can still be visible while the next document loads.
                    const current = {...hooks, ready: () => serial === tick && hooks.ready()};
                    canvas.show($('.ke-canvas iframe'), data.html, state.entity || state.conditions ? null : current);
                    $('pre').textContent = data.text;
                    $('[data-subject]').textContent = data.subject;
                    $('[data-snippet]').textContent = state.doc.design.preheader || $t('Edit subject and inbox text');
                    const label = state.entity ? $t('Private preview · read only') : state.conditions ? $t('Simulation · read only') :
                        state.doc.design.html_source ? $t('HTML source active') : $t('Click text or images to edit');
                    $('.ke-checks').textContent = `${label} · ${(data.bytes / 1024).toFixed(1)} KB · ${data.warnings.join(' ') || $t('Checks passed')}`;
                    $('.ke-checks').classList.toggle('ke-warn', !!data.warnings.length);
                    const change = JSON.stringify(data.phrases) !== JSON.stringify(state.phrases);
                    state.phrases = data.phrases;
                    if (change && $('[data-phrases]')) $('[data-phrases]').innerHTML = panels.phrases(state);
                } catch (error) {
                    if (serial !== tick) return;
                    $('.ke-checks').textContent = error.message;
                    $('.ke-checks').classList.add('ke-warn');
                    const frame = $('.ke-canvas iframe');
                    if (!canvas.active(frame)) frame.srcdoc = '';
                    $('pre').textContent = '';
                }
            }, delay);
        }

        function remember(key) {
            const now = Date.now();
            if (!key || key !== lastInput || now - stamp > 800) {
                undo.push({doc: clone(state.doc), index: state.index});
                if (undo.length > 60) undo.shift();
            }
            stamp = now;
            lastInput = key;
            redo = [];
        }

        function setField(target) {
            const path = target.dataset.field;
            const [group, key] = path.split('.');
            const doc = state.doc, b = block();
            const parent = {doc, design: doc.design, theme: doc.design.theme, block: b, mail: doc.mail}[group];
            const value = target.type === 'checkbox' ? target.checked : target.type === 'number' ? +target.value : target.value;
            remember(path);
            if (group === 'block' && key === 'src' && b.src !== value) detachImage(b);
            if (group === 'block' && key === 'columns') {
                layout.width(b, +path.split('.')[2], value);
                $$('.ke-inspector [data-field^="block.columns."]').forEach(el => {
                    if (el !== target) el.value = b.columns[+el.dataset.field.split('.')[2]].width;
                });
            } else if (group === 'attachment') {
                attachments.change(doc, 'attachment-field', target);
            } else if (group === 'copy') {
                if (!b.copy || Array.isArray(b.copy)) b.copy = {};
                if (value) b.copy[key] = value;
                else delete b.copy[key];
            } else parent[key] = value;
            if (group === 'block') outline();
            if (target.closest('.ke-color')) {
                target.closest('.ke-color').querySelectorAll('input').forEach(el => {
                    if (el !== target && /^#[0-9a-f]{6}$/i.test(value)) el.value = value;
                });
            }
            sync();
            queue();
        }

        async function jump(forward) {
            if (!(await canvas.finish($('.ke-canvas iframe')))) return;
            // Applying an edit can replace the redo stack.
            const from = forward ? redo : undo, to = forward ? undo : redo;
            if (!from.length || !state.doc) return;
            to.push({doc: state.doc, index: state.index});
            Object.assign(state, from.pop());
            refresh();
        }

        function insert(b, where = layout.place(state.index, true)) {
            const blocks = state.doc.design.blocks;
            const used = new Set(layout.paths(blocks).map(path => layout.get(blocks, path)?.section).filter(Boolean));
            for (const path of layout.paths([b])) {
                const item = layout.get([b], path);
                if (state.event.fragment && (['native','sales_section','products','coupon','review','timeline'].includes(item.type)
                    || item.condition || item.rules)) return tell($t('Use static content and store details in a shared layout.'), true);
                if (item.type === 'sales_section') {
                    if (!sales.sourceKind(state.doc.source) || !blocks.some(row => row.type === 'native')
                        || (sales.sourceKind(state.doc.source) === 'shipment' && item.section === 'totals')) {
                        return tell($t('This section requires compatible sales event details.'), true);
                    }
                    if (used.has(item.section)) return tell($t('This section is already on the canvas. Move the existing block.'), true);
                    used.add(item.section);
                }
            }
            if (!layout.canInsert(blocks, b, where)) return tell($t('Check nesting and keep one event block at the top level.'), true);
            remember();
            state.index = layout.insert(blocks, b, where);
            state.tab = 'block';
            refresh();
        }

        function move(from, where) {
            const blocks = state.doc.design.blocks;
            if (!layout.canMove(blocks, from, where)) return;
            remember();
            state.index = layout.move(blocks, from, where);
            state.tab = 'block';
            refresh();
        }

        async function save() {
            if (!(await canvas.finish($('.ke-canvas iframe')))) return;
            if (!dirty()) return;
            const res = await api('save', {items: [state.doc], response: 'record'});
            const record = res.record || await api('load', {id: res.ids[0]});
            if (res.list) state.list = res.list;
            else {
                const {design, mail, ...summary} = record.document;
                state.list = [summary, ...state.list.filter(row => row.id !== summary.id)];
            }
            state.doc = record.document;
            state.history = record.history;
            saved = JSON.stringify(state.doc);
            workspace.clearRecovery();
            workspace.beginRecovery();
            undo = []; redo = [];
            refresh();
            tell($t('Draft saved.'));
        }

        async function finishPublication(items, operation) {
            const result = await api(operation, {items:items.map(selection)});
            state.list = result.list;
            dialog.close();
            if (state.doc) {
                try {
                    const record = await api('load', {id:state.doc.id});
                    edit(record.document, record.history);
                } catch (_) {
                    home();
                    return tell($t('Your change was saved. Reopen the design to see the latest revision.'), true);
                }
            } else home();
            tell($t({assign:'Published and assigned.',publish:'Published to Magento.',
                restore:'Previous assignments restored.',delete:'Drafts moved to Trash.'}[operation]));
        }

        async function publishReview() {
            const doc = state.doc;
            if (doc.workflow === 'scheduled' || (doc.requires_review && !['approved','published'].includes(doc.workflow))) {
                return workspace.actions.workflow();
            }
            const result = await api('preview', {document:doc,check_spam:!state.event.fragment});
            const assigned = doc.assigned;
            const canAssign = state.event.fragment || doc.design.blocks.some(b => b.type === 'native');
            const showScope = `<strong>${e(scopeName(doc))}</strong>`;
            const event = events[doc.source];
            const warnings = result.warnings.length
                ? `<ul class="ke-attention">${result.warnings.map(x => `<li>${e(x)}</li>`).join('')}</ul>`
                : result.spam_risk && result.spam_risk.level !== 'low' ? '' : `<small>${t('Preview checks passed.')}</small>`;
            const choice = (act, label, detail) => `<label class="ke-publish-choice">
                <input type="radio" name="ke-publish-mode" value="${act}" ${act === 'publish' ? 'checked' : ''}>
                <span><strong>${t(label)}</strong><small>${t(detail)}</small></span></label>`;
            modal('Publish this revision', `<div class="ke-release-summary">
                <strong>${e(doc.name)} · v${+doc.version}</strong>
                <p>${t(event.label)} · ${showScope}</p>
                ${event.fragment ? '' : `<small>${t('Subject')}</small><p>${e(result.subject)}</p>`}
                ${warnings}</div>
                ${result.spam_risk && result.spam_risk.level !== 'low' ? workspace.spamRisk(result.spam_risk) : ''}
                ${doc.scope === 'default' ? `<p class="ke-attention">${t('The default scope can affect every store that inherits this setting.')}</p>` : ''}
                ${assigned ? `<p>${t('This template is already assigned. Future emails using it will change immediately.')}</p>` :
                    choice('publish', 'Publish to Magento', doc.template_id
                        ? 'Update the existing template wherever it is already used. Keep event settings unchanged.'
                        : 'Create the template and keep current store emails unchanged.') +
                    (canAssign ? choice('assign', 'Publish and assign', 'Use this design for the event and scope shown above. This replaces the current setting.')
                        : `<p>${t('Add the Event details block to assign this design.')}</p>`)}
                ${doc.template_id ? `<small>${t('All existing references to this template will receive the updated content.')}</small>` : ''}
                <details><summary>${t('Magento configuration')}</summary><code>${e(event.path)}</code></details>`,
                assigned ? 'Publish changes' : 'Publish to Magento', () => {
                    const op = dialog.querySelector('input[name=ke-publish-mode]:checked')?.value || 'publish';
                    return finishPublication([doc], op);
                });
            for (const radio of dialog.querySelectorAll('input[name=ke-publish-mode]')) {
                radio.onchange = () => {
                    dialog.querySelector('[data-act=accept]').textContent = $t(radio.value === 'assign' ? 'Publish and assign' : 'Publish to Magento');
                };
            }
        }

        async function savedStep(action) {
            const leaving = action === 'back';
            if (!(await canvas.finish($('.ke-canvas iframe')))) return;
            const proceed = () => {
                if (leaving) {
                    if (dialog.open) dialog.close();
                    return home();
                }
                return action === 'publish-menu' ? publishReview() : workspace.actions[action]();
            };
            if (!dirty()) return proceed();
            const hint = leaving ? 'Save a draft to keep these edits in your library. Live emails will stay unchanged.'
                : 'Save the current draft to continue. Publishing requires a separate confirmation.';
            modal(leaving ? 'Save before leaving?' : 'Save your changes first', `<p>${e(state.doc.name)}</p><p>${t(hint)}</p>
                ${state.doc.workflow === 'scheduled' ? `<p class="ke-attention">${t('Saving cancels the scheduled publication.')}</p>` : ''}
                ${state.doc.requires_review ? `<p>${t('A new revision will need fresh approval.')}</p>` : ''}`,
            leaving ? 'Save and return' : 'Save draft and continue', async () => {
                await save();
                if (dirty() || !state.doc.id) throw new Error($t('Finish editing the current block and save again.'));
                await proceed();
            });
            if (leaving) {
                const footer = dialog.querySelector('footer');
                footer.classList.add('ke-leave');
                footer.querySelector('[data-act="close"]').textContent = $t('Keep editing');
                footer.insertAdjacentHTML('afterbegin', btn('leave', 'Leave without saving', 'ke-quiet'));
            }
        }

        function confirmBatch(operation) {
            const items = state.doc ? [state.doc] : state.list.filter(row => selected.has(row.id));
            if (dirty()) return tell($t('Save the current draft first.'), true);
            const labels = {delete: 'Delete unpublished drafts', restore: 'Restore previous assignments',
                publish: 'Publish to Magento', assign: 'Publish and assign'};
            const explanation = {
                delete: 'Move drafts and revision history to Trash. You can recover them from the design library.',
                restore: 'Return each setting to its previous value or inheritance. Native templates remain available.',
                publish: 'Update the Magento templates. Existing uses will receive the new content immediately.',
                assign: 'Update the Magento templates and replace the current event settings at the listed scopes.'
            };
            modal(labels[operation], `<p>${t(explanation[operation])}</p><ul>${items.map(row =>
                `<li>${e(row.name)} · ${e(scopeName(row))}<small>${e(events[row.source]?.path)}</small></li>`).join('')}</ul>`,
            labels[operation], () => finishPublication(items, operation));
        }

        function openFile(kind, action = '', index = '') {
            input.dataset.action = action;
            input.dataset.index = index;
            input.value = '';
            input.dataset.kind = kind;
            input.accept = {image: 'image/jpeg,image/png,image/webp', attachment: '.pdf,.txt,.csv,.png,.jpg,.jpeg', import: '.json', zip: '.zip'}[kind];
            input.click();
        }

        function detachImage(item) {
            delete item.asset_id;
            delete item.asset_version;
        }

        function snapshot(design, portable = true) {
            const copy = clone(design);
            delete copy.brand_id;
            delete copy.brand_version;
            delete copy.brand_reconciled;
            delete copy.style_id;
            delete copy.style_version;
            for (const path of layout.paths(copy.blocks)) {
                const b = layout.get(copy.blocks, path);
                detachImage(b);
                delete b.translation_key;
                delete b.shared_id;
                delete b.shared_version;
                delete b.brand_slot;
                if (portable && b.type === 'coupon') b.rule_id = 0;
            }
            return copy;
        }

        function copyDesign(doc, imported) {
            modal(imported ? 'Import a design' : 'Duplicate design', `<p>${t('The new draft is independent. Check the event wording and store-specific media before publishing.')}${imported ? ' ' + t('Choose a local rule for each imported coupon before publication.') : ''}</p>` +
                scopeFields(storeFor(doc.store_id)?.id || stores[0].id, doc.scope), 'Open draft', async () => {
                const copy = {name: String(doc.name).slice(0, 100) + ' · Copy', source: doc.source, design: clone(doc.design),
                    mail: imported ? {plain: true, pdf: false, file: '', filename: ''} : clone(doc.mail),
                    scope: $('[data-scope]').value, store_id: +$('[data-store]').value};
                const clean = await api('validate', {document: copy});
                clean.design = snapshot(clean.design, imported);
                for (const item of clean.mail.attachments || []) detachImage(item);
                dialog.close();
                edit(clean);
            });
        }

        async function fileChange() {
            const file = input.files[0], kind = input.dataset.kind;
            if (!file) return;
            if (kind === 'zip') return transfer.inspect(file);
            if (file.size > 2097152) throw new Error($t('Choose a file up to 2 MB.'));
            if (kind === 'import') {
                const doc = JSON.parse(await file.text());
                if (doc.format !== 'kramkit-email/1' || !Object.hasOwn(events, doc.source)) throw new Error($t('Choose a supported Email Studio design.'));
                copyDesign(doc, true);
                return;
            }
            const result = await api('upload', {kind}, file);
            if (kind === 'image' && dialog.open) {
                dialog.querySelector('[data-field="image.src"]').value = result.src;
                return;
            }
            remember();
            if (kind === 'image') {
                detachImage(block());
                Object.assign(block(), result);
            }
            else attachments.change(state.doc, input.dataset.action, input.dataset.index, result);
            refresh();
        }

        function afterInline(task) {
            const frame = $('.ke-canvas iframe'), doc = state.doc;
            if (!canvas.active(frame)) return task();
            return run(() => canvas.finish(frame)).then(ok => {
                if (ok && state.doc === doc && frame.isConnected && !busy) return task();
            });
        }

        function click(action, value) {
            const doc = state.doc, i = state.index;
            if (doc && !dialog.open && !['undo','redo','save','back'].includes(action) && canvas.active($('.ke-canvas iframe'))) {
                return afterInline(() => click(action, value));
            }
            if (dialog.open && ['up','down','duplicate','block-copy','block-paste','library-pin','remove'].includes(action)) dialog.close();
            if (doc && (['publish-menu', 'workflow', 'translate', 'regression'].includes(action)
                || (action === 'team-board' && !doc.id))) {
                return run(() => savedStep(action));
            }
            if (workspace.actions[action]) return run(() => workspace.actions[action](value));
            if (library.actions[action]) return run(() => library.actions[action](value));
            if (creative.actions[action]) return run(async () => {
                await creative.actions[action](value);
            });
            switch (action) {
                case 'choose-products': return run(() => dynamic.productPicker());
                case 'choose-rule': return run(() => dynamic.couponPicker());
                case 'smart-conditions': return run(() => dynamic.conditions(state.index));
                case 'dynamic-settings': return run(() => dynamic.settings());
                case 'dynamic-variables': return run(() => dynamic.variables());
                case 'dynamic-simulate': return run(() => dynamic.simulation());
                case 'delivery': return run(() => delivery.render(reviewer));
                case 'block-copy': clipboard = clone(block()); return tell($t('Block copied. Paste it into any open design.'));
                case 'block-paste': if (clipboard) insert(clone(clipboard)); return;
                case 'edit-text': return canvas.edit($('.ke-canvas iframe'), i, value);
                case 'column-add': {
                    const parts = value.split('.');
                    const column = +parts.pop();
                    return insert(ui.block('text'), {parent: parts.join('.'), column, at: 0});
                }
                case 'upgrade-columns':
                    if (String(i).split('.').length > 5 || layout.paths(doc.design.blocks).length > 58) {
                        return tell($t('Reduce the nesting depth or block count first.'), true);
                    }
                    remember();
                    layout.upgrade(block());
                    return refresh();
                case 'example': return edit(ui.starter('sales_email_order_template', events.sales_email_order_template,
                    stores[0], 'stores', 'tide'), [], null, {starter:true});
                case 'new': return start('');
                case 'group': return start(value);
                case 'open': return run(async () => {
                    const record = await api('load', {id: +value});
                    edit(record.document, record.history);
                });
                case 'start-ai': {
                    const [source] = picker.chosen;
                    if (!state.can.assistance || picker.chosen.size !== 1 || events[source].fragment) return;
                    const item = ui.starter(source, events[source], storeFor($('[data-store]').value), $('[data-scope]').value, picker.key);
                    dialog.close();
                    edit(item, [], null, {starter:true});
                    return workspace.actions.writing();
                }
                case 'pick-all':
                    $$('[data-event]').forEach(x => picker.chosen.add(x.dataset.event));
                    choices();
                    return starterGallery();
                case 'back': return run(() => savedStep('back'));
                case 'leave':
                    dialog.close();
                    return home();
                case 'refresh': return run(async () => { state.list = await api('list'); home(); });
                case 'page-prev':
                case 'page-next': {
                    page += action === 'page-next' ? 1 : -1;
                    rows();
                    const next = $('[data-act="' + action + '"]');
                    (next && !next.disabled ? next : $('.ke-pages button:not(:disabled)'))?.focus();
                    return;
                }
                case 'favorite': {
                    const id = +value;
                    prefs.stars[prefs.stars.has(id) ? 'delete' : 'add'](id);
                    persist();
                    rows();
                    ($('[data-act=favorite][data-value="' + id + '"]') || $('[data-act=favorites]')).focus({preventScroll:true});
                    return;
                }
                case 'favorites':
                    savedView = '';
                    favorites = !favorites;
                    return rows(true);
                case 'search-text':
                    $('[data-query]').focus();
                    return searchText();
                case 'save-view': return saveView();
                case 'remove-view':
                    return modal('Remove saved filters', `<p>${e(prefs.views[+savedView]?.name)}</p>`, 'Remove', () => {
                        prefs.views.splice(+savedView, 1);
                        savedView = '';
                        persist();
                        dialog.close();
                        viewControls();
                    });
                case 'keep-visible':
                    selected = new Set([...selected].filter(id => matching.has(id)));
                    return rows();
                case 'clear-selection-filters':
                case 'clear-filters':
                    clearFilters();
                    $('[data-query]').focus();
                    return;
                case 'none': selected.clear(); return rows();
                case 'close': return dialog.close();
                case 'accept': return run(dialogAction);
                case 'save': return run(save);
                case 'publish': case 'assign': case 'restore': case 'delete':
                    if (dialog.open) dialog.close();
                    return confirmBatch(action);
                case 'undo': case 'redo': return run(() => jump(action === 'redo'));
                case 'mode': state.mode = value; return mode();
                case 'editor-level':
                    state.level = value;
                    prefs.level = value;
                    persist();
                    $('.ke-editor').dataset.editorLevel = value;
                    $$('[data-act=editor-level]').forEach(b => b.setAttribute('aria-pressed', b.dataset.value === value));
                    if (state.tab === 'files' && value === 'basic') state.tab = 'block';
                    return sidebars();
                case 'style-unlink':
                    remember();
                    delete doc.design.style_id;
                    delete doc.design.style_version;
                    return refresh();
                case 'expand':
                    $('.ke-stage').classList.toggle('ke-expanded');
                    return;
                case 'panel': state.tab = value; return sidebars();
                case 'pick':
                    state.tab = 'block'; state.index = value;
                    sidebars();
                    return canvas.select($('.ke-canvas iframe'), state.index, true);
                case 'up': case 'down': {
                    const position = layout.place(i);
                    position.at += action === 'up' ? -1 : 2;
                    return move(i, position);
                }
                case 'duplicate': return insert(clone(block()));
                case 'add': return insert(ui.block(value));
                case 'pin': state.pins.push(clone(block())); return sidebars();
                case 'reuse': return insert(clone(state.pins[+value]));
                case 'unpin': state.pins.splice(+value, 1); return sidebars();
                case 'remove':
                    if (doc.design.html_source && block()?.type === 'native') {
                        return tell($t('Keep the event details block while HTML source is active.'), true);
                    }
                    if (doc.design.blocks.length === 1 && layout.place(i).parent == null) return tell($t('Keep at least one block.'), true);
                    remember(); state.index = layout.remove(doc.design.blocks, i); return refresh();
                case 'clear': remember(); block()[value.split('.')[1]] = ''; return refresh();
                case 'reset-copy': remember(); delete block().copy; return refresh();
                case 'palette':
                    if (dialog.open) {
                        picker.key = value;
                        creative.selectPalette(value);
                        return;
                    }
                    remember();
                    doc.design.theme = {...ui.theme(value), direction: doc.design.theme.direction,
                        font_stack: doc.design.theme.font_stack || '', css: doc.design.theme.css};
                    return refresh();
                case 'token': {
                    const field = $(state.tab === 'message' ? '[data-field="design.subject"]' : '[data-field="block.text"]');
                    const dest = state.anchor?.isConnected ? state.anchor : field;
                    if (!dest) return;
                    dest.setRangeText(`[[${value}]]`, dest.selectionStart, dest.selectionEnd, 'end');
                    dest.focus();
                    return setField(dest);
                }
                case 'qr':
                    return modal('Generate QR code', ui.field('Public HTTPS destination', 'qr-url', block().url || '', 'url') +
                        '<p>' + t('Use a public link. The PNG is stored in the shared media directory.') + '</p>', 'Generate and link', async () => {
                        const data = await api('qr',{url:dialog.querySelector('[data-field="qr-url"]').value});
                        remember();
                        Object.assign(block(),data);
                        delete block().dark_src;
                        delete block().asset_id;
                        delete block().asset_version;
                        dialog.close(); refresh();
                    });
                case 'import': case 'image': case 'zip': return openFile(action);
                case 'package': return run(() => transfer.download(state.list.filter(row => selected.has(row.id))));
                case 'migration': return run(() => transfer.migration());
                case 'scenarios': return run(() => review.scenarios(reviewer));
                case 'compare': return run(() => review.compare(reviewer, +value));
                case 'attachment-add': case 'attachment-upload': return openFile('attachment', action, value);
                case 'attachment-sales': case 'attachment-up': case 'attachment-down': case 'attachment-remove':
                    remember();
                    attachments.change(doc, action, value);
                    return refresh();
                case 'sales-up': case 'sales-down': case 'sales-reset': {
                    const panel = $('.ke-inspector');
                    const scroll = panel.scrollTop;
                    const expanded = $$('.ke-inspector details').map(node => node.open);
                    remember();
                    sales.action(block(), action, value);
                    refresh();
                    $$('.ke-inspector details').forEach((node, at) => { node.open = expanded[at]; });
                    panel.scrollTop = scroll;
                    return;
                }
                case 'copy': if (discard()) copyDesign(doc, false); return;
                case 'html': case 'plain':
                    return run(async () => {
                        const preview = await api('preview', {document: doc});
                        if (action === 'html') ui.download(preview.html, 'sample-' + doc.source + '.html', 'text/html');
                        else ui.download(preview.text, 'sample-' + doc.source + '.txt', 'text/plain');
                    });
                case 'export':
                    return ui.download(JSON.stringify({format: 'kramkit-email/1', name: doc.name, source: doc.source,
                        design: snapshot(doc.design)}, null, 2), `email-${doc.source}.json`, 'application/json');
                case 'history':
                    return modal('Revision history', `<p>${t('Open an earlier revision as a draft. Saving creates a new revision.')}</p>
                        ${state.history.map(h => `<div class="ke-line ke-revision"><span><strong>v${+h.version} · ${e(h.name)}</strong>
                        <small>${e(nav.stamp(h.created_at))} ${e(nav.zone)} · ${t('Admin')} #${+h.author}</small></span><div class="ke-actions">${btn('compare', 'Compare', '', h.version)}${btn('revision', 'Open', '', h.version)}</div></div>`).join('')}`);
                case 'revision':
                    if (discard()) return run(async () => {
                        const record = await api('load', {id: doc.id, revision: +value});
                        dialog.close();
                        edit(record.document, record.history, saved);
                    });
                    return;
                case 'forecast':
                    return modal('Test attachment rules', `<p>${t('Check this design against the selected store policy and sample order. Matching PDFs also require the correct document at send time. No files are generated or sent.')}</p>
                        ${ui.field('Order SKUs', 'skus', '', 'text', 'placeholder="BAG-11, TOTE-01"')}
                        ${ui.field('Grand total in order currency', 'total', '0', 'text', 'inputmode="decimal"')}
                        <div data-results aria-live="polite"></div>`, 'Check rules', async () => {
                        const results = await api('forecast', {document: doc, skus: $('[data-field="skus"]').value,
                            total: $('[data-field="total"]').value});
                        dialog.querySelector('[data-error]').textContent = '';
                        $('[data-results]').innerHTML = results.map(row => `<div class="ke-card"><strong>${e(row.filename)}</strong>
                            <small class="${row.match ? '' : 'ke-attention'}">${e(row.reason)}</small></div>`).join('') || t('No files configured.');
                    });
                case 'share-files': case 'apply': {
                    const files = action === 'share-files';
                    const others = state.list.filter(row => row.id !== doc.id);
                    if (!others.length) return tell($t('Create another draft first.'), true);
                    return modal(files ? 'Apply files to drafts' : 'Apply theme to drafts', `<p>${t(files ?
                        'Replace all attachment rules in selected drafts. Incompatible conditions or document types cancel the entire change. Published content is unaffected.' :
                        'This creates revisions without publishing. The entire theme, including custom CSS and direction, replaces the selected themes.')}</p>
                        ${others.map(row => `<label class="ke-check"><input type="checkbox" data-other="${row.id}">${e(row.name)} · ${e(scopeName(row))}</label>`).join('')}`,
                    files ? 'Replace attachments' : 'Apply theme', async () => {
                        const ids = $$('[data-other]:checked').map(node => +node.dataset.other);
                        const items = others.filter(r => ids.includes(r.id)).map(selection);
                        const result = files ? await api('attachments', {items, document: doc}) :
                            await api('theme', {items, theme: doc.design.theme});
                        state.list = result.list;
                        dialog.close();
                        tell($t('Drafts updated.'));
                    });
                }
                case 'entity': return run(() => dynamic.picker());
            }
        }

        root.addEventListener('click', event => {
            const target = event.target.closest('[data-act]');
            if (target && !busy) click(target.dataset.act, target.dataset.value);
        });
        root.addEventListener('focusin', event => {
            const target = event.target;
            if (!busy && target.matches('.ke-inspector :is(input,textarea,select)') && canvas.active($('.ke-canvas iframe'))) {
                const {field, sales: salesKey} = target.dataset;
                afterInline(() => {
                    const next = $$('.ke-inspector :is(input,textarea,select)').find(node =>
                        node.type === target.type && (field && node.dataset.field === field || salesKey && node.dataset.sales === salesKey));
                    next?.focus({preventScroll:true});
                });
                return;
            }
            if (/^(design\.(subject|preheader)|block\.(text|secondary))$/.test(target.dataset.field)) state.anchor = target;
        });
        root.addEventListener('input', ({target}) => {
            if (target.matches('[data-find-block]')) findBlocks(target.value);
            if (target.matches('[data-query]')) { resetSearch(); state.query = target.value; rows(true); }
            if (target.matches('[data-search]')) choices();
            if (target.matches('.ke-inspector [data-field]')) setField(target);
            if (target.matches('[data-sales]')) {
                remember('sales.' + target.dataset.sales);
                sales.change(block(), target.dataset.sales, target.type === 'checkbox' ? target.checked : target.value);
                sync();
                queue();
            }
        });
        root.addEventListener('change', ({target}) => {
            if (target === input) return run(fileChange);
            if (target.matches('[data-style-list]')) {
                const current = Object.keys(ui.palettes).find(k => ui.palettes[k][1] === state.doc.design.theme.accent);
                target.nextElementSibling.remove();
                target.insertAdjacentHTML('afterend', ui.swatches(current, target.value));
                const next = target.nextElementSibling;
                target.remove();
                next.focus({preventScroll:true});
                return;
            }
            if (target.matches('[data-group]')) { choices(); starterGallery(); }
            if (target.matches('[data-event]')) {
                picker.chosen[target.checked ? 'add' : 'delete'](target.dataset.event);
                $('[data-count]').textContent = `${picker.chosen.size} ${$t('selected. One event opens the editor. Multiple events create drafts.')}`;
                starterGallery();
            }
            if (target.matches('[data-select]')) {
                if (target.checked && selected.size === selectionLimit) target.checked = false;
                selected[target.checked ? 'add' : 'delete'](+target.dataset.select);
                updateSelection();
            }
            if (target.matches('[data-all]')) {
                const boxes = $$('[data-select]');
                const remove = boxes.every(box => box.checked) || (selected.size === selectionLimit && boxes.some(box => box.checked));
                for (const box of boxes) {
                    const id = +box.dataset.select;
                    if (remove) selected.delete(id);
                    else if (selected.size < selectionLimit) selected.add(id);
                    box.checked = selected.has(id);
                }
                updateSelection();
            }
            if (target.matches('[data-view]')) useView(target.value);
            if (target.matches('[data-filter]')) { savedView = ''; state.filter = target.value; rows(true); }
            if (target.matches('[data-status]')) { savedView = ''; state.status = target.value; rows(true); }
        });
        root.addEventListener('contextmenu', event => {
            const layer = event.target.closest('.ke-layer');
            if (layer) contextMenu(event, layer.dataset.value);
        });
        root.addEventListener('dragstart', event => {
            const target = event.target.closest('[draggable]');
            if (!target) return;
            drag = target.dataset;
            event.dataTransfer.setData(canvas.dragType, JSON.stringify({act: drag.act, value: drag.value}));
            event.dataTransfer.setData('text/plain', target.dataset.value);
        });
        root.addEventListener('dragover', event => {
            if (drag && event.target.closest('.ke-layer')) event.preventDefault();
        });
        root.addEventListener('drop', event => {
            const target = event.target.closest('.ke-layer');
            if (!target || !drag) return;
            event.preventDefault();
            const at = target.dataset.value;
            const after = drag.act === 'pick' && layout.paths(state.doc.design.blocks).indexOf(String(drag.value)) <
                layout.paths(state.doc.design.blocks).indexOf(at);
            const source = drag;
            drag = null;
            afterInline(() => hooks.drop(source, layout.place(at, after)));
        });
        root.addEventListener('dragend', () => { drag = null; });
        dialog.addEventListener('close', () => {
            if (!dialog.open && dialog.querySelector('[data-ai-preview],[data-field=ai-mode],[data-themes]')) {
                dialogAction = null;
                dialog.replaceChildren();
            }
            if (!dialog.open && previousFocus?.isConnected) previousFocus.focus({preventScroll:true});
        });
        dialog.addEventListener('cancel', event => { if (busy) event.preventDefault(); });
        window.addEventListener('beforeunload', event => {
            if (dirty()) { event.preventDefault(); event.returnValue = ''; }
        });
        document.addEventListener('keydown', event => {
            if (dialog.open || busy || event.isComposing || event.defaultPrevented) return;
            if (!state.doc) {
                if (event.key === 'Enter' && event.target.matches('[data-query]') && !event.isComposing) {
                    event.preventDefault();
                    searchText();
                } else if (event.key === '/' && !event.target.matches('input,textarea,select') && !event.target.isContentEditable
                    && !event.ctrlKey && !event.metaKey && !event.altKey && state.list.length) {
                    event.preventDefault();
                    $('[data-query]').focus();
                    $('[data-query]').select();
                }
                return;
            }
            if (event.key === 'Escape') $('.ke-stage').classList.remove('ke-expanded');
            const typing = event.target.matches('input,textarea,select') || event.target.isContentEditable;
            if (event.key === 'Delete' && !typing && !event.repeat && container.contains(event.target) &&
                !event.target.closest('summary, [data-tools], .ke-top, .ke-editor-tools')) { event.preventDefault(); click('remove'); return; }
            if (!(event.metaKey || event.ctrlKey)) return;
            const shortcuts = {d: 'duplicate', c: 'block-copy', v: 'block-paste', ArrowUp: 'up', ArrowDown: 'down'};
            if (!typing && shortcuts[event.key] && !window.getSelection()?.toString()) {
                event.preventDefault(); click(shortcuts[event.key]); return;
            }
            if (event.key.toLowerCase() === 's') { event.preventDefault(); if (dirty()) run(save); }
            if (event.key.toLowerCase() === 'z' && !event.target.matches('input,textarea')) {
                event.preventDefault();
                click(event.shiftKey ? 'redo' : 'undo');
            }
        });
        home();
    };
});

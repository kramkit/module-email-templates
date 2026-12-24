define(['./tools', 'mage/translate'], function (ui, $t) {
    'use strict';

    const {escape: e, t, button: btn, field, option, clone} = ui;
    const sourceExample = `<!doctype html>
<html>
<head>
    <title>Email</title>
</head>
<body>
    <div data-kk-content="design"></div>
</body>
</html>`;

    return function ({
        api, modal, dialog, state, stores, events, scopeFields, storeFor, selection, home, remember, refresh, run, tell, canvas
    }) {
        const get = selector => dialog.querySelector(selector);
        const input = key => get(`[data-field="${key}"]`);
        const val = key => input(key).value;
        const frame = label => `<iframe class="ke-proof" title="${t(label)}" sandbox="allow-same-origin" referrerpolicy="no-referrer"></iframe>`;
        const error = value => { get('[data-error]').textContent = value; };
        const eligible = ([id, event]) => !event.fragment && id !== 'contact_email_email_template';
        const invalidName = /[\p{Cc}<>]/u;

        let galleryRequest;
        dialog.addEventListener('close', () => { if (!dialog.open) galleryRequest?.abort(); });
        async function renderGallery(store, scope, source) {
            const host = get('[data-themes]');
            if (!host) return;
            host.galleryContext = [store, scope, source];
            const cards = Array.from(dialog.querySelectorAll('[data-gallery-frame]'));
            const key = `${store.id}:${scope}:${source}`;
            if (cards.every(card => card.dataset.sample === key)) return;
            galleryRequest?.abort();
            galleryRequest = new AbortController();
            const {signal} = galleryRequest;
            await Promise.allSettled(cards.map(async preview => {
                if (preview.dataset.sample === key) return;
                preview.dataset.sample = key;
                const doc = ui.starter(source, events[source], store, scope, preview.dataset.galleryFrame);
                const status = preview.parentElement.querySelector('[data-gallery-status]');
                const request = String(Number(preview.dataset.request || 0) + 1);
                preview.dataset.request = request;
                status.hidden = false;
                status.textContent = $t('Rendering…');
                try {
                    const result = await api('preview', {document: doc}, null, signal);
                    if (dialog.open && preview.isConnected && request === preview.dataset.request) {
                        canvas.show(preview, result.html);
                        status.hidden = true;
                    }
                } catch (problem) {
                    if (signal.aborted) return;
                    if (dialog.open && preview.isConnected && request === preview.dataset.request) {
                        delete preview.dataset.sample;
                        status.textContent = $t('Preview unavailable');
                        status.title = problem.message;
                    }
                }
            }));
        }

        dialog.addEventListener('click', event => {
            const host = event.target.closest('[data-themes]');
            if (!host?.galleryContext || !dialog.open) return;
            if (event.target.closest('.ke-gallery-window')) {
                event.target.closest('.ke-gallery-card').querySelector('[data-act=palette]').click();
                return;
            }
            const group = event.target.closest('[data-style-group]');
            if (!group || group.getAttribute('aria-pressed') === 'true') return;
            const name = group.dataset.styleGroup;
            const first = ui.styleGroups[name][0];
            host.innerHTML = ui.gallery(first, name);
            host.querySelector('[data-act=palette]').click();
            host.querySelector('[data-style-group][aria-pressed=true]').focus({preventScroll:true});
            renderGallery(...host.galleryContext);
        });

        function selectPalette(key) {
            dialog.querySelectorAll('[data-act=palette]').forEach(button => {
                button.setAttribute('aria-pressed', String(button.dataset.value === key));
            });
        }

        function sourceEditor() {
            const current = state.doc.design.html_source;
            modal('HTML source', `<p>${t('Edit the full HTML document. Keep one content placeholder to include the event details and actions.')}</p>
                <p><code>&lt;div data-kk-content="design"&gt;&lt;/div&gt;</code> ${t('adds the visual layout with event details.')}
                <br><code>&lt;div data-kk-content="event"&gt;&lt;/div&gt;</code> ${t('adds only the Magento event details.')}</p>
                <details><summary>${t('Supported HTML and styles')}</summary><p>${t('Use tables, text, links and images. Put CSS in the head or use inline styles. Name your classes email-name. Links use HTTPS, mailto, tel, @store or @account. Use variables only in text and descriptions.')}</p></details>
                ${field('Email HTML', 'html-source', current || sourceExample, 'area', 'rows="14" spellcheck="false" maxlength="30000" class="ke-code"')}
                <div class="ke-actions">${ui.select('Variable','source-token',{'':'Choose a variable', ...state.event.tokens, ...state.customTokens}, '')}
                ${btn('source-token', 'Insert variable')}${btn('source-preview', 'Preview HTML')}
                ${current ? btn('source-remove', 'Use visual layout') : ''}</div>
                <div data-source-proof hidden><p data-source-warnings role="status"></p>${frame('HTML source preview')}</div>`, 'Apply HTML source', async () => {
                const candidate = await checkedSource();
                remember();
                state.doc.design.html_source = candidate.html_source;
                dialog.close();
                refresh();
            });
            dialog.classList.add('ke-wide');
        }

        async function checkedSource() {
            const document = clone(state.doc);
            document.design.html_source = val('html-source');
            if (!document.design.html_source.trim()) throw new Error($t('Enter an HTML document.'));
            const result = await api('validate', {document});
            const proof = await api('preview', {document:result});
            const region = get('[data-source-proof]');
            error('');
            region.hidden = false;
            region.querySelector('[data-source-warnings]').textContent = proof.warnings.join(' ');
            canvas.show(region.querySelector('iframe'), proof.html);
            return result.design;
        }

        function sourceToken() {
            const value = val('source-token');
            if (!value) return;
            const source = input('html-source');
            source.setRangeText(`[[${value}]]`, source.selectionStart, source.selectionEnd, 'end');
            source.focus();
        }

        function visualLayout() {
            const original = state.doc.design.html_source;
            modal('Use visual layout', `<p>${t('This draft will use its original visual blocks. You can restore the source with Undo or download a copy now.')}</p>
                ${btn('source-download','Download HTML source')}`, 'Use visual layout', () => {
                if (state.doc.design.html_source !== original) return;
                remember();
                delete state.doc.design.html_source;
                dialog.close();
                refresh();
            });
        }

        function quickModal(step, title, content, accept, action, back) {
            const steps = ['Emails', 'Style', 'Review'];
            modal(title, `<div class="ke-quick-start">
                <ol class="ke-quick-steps" aria-label="${t('Quick Start steps')}">${steps.map((label, index) =>
                    `<li${index === step ? ' aria-current="step"' : ''}>${t(label)}</li>`).join('')}</ol>
                ${content}</div>`, accept, action);
            if (back) {
                dialog.querySelector('footer').insertAdjacentHTML('afterbegin',
                    `<button type="button" class="ke-btn ke-quick-back">${t('Back')}</button>`);
                get('.ke-quick-back').onclick = () => run(back);
            }
            const heading = get('#ke-title');
            heading.tabIndex = -1;
            heading.focus();
            return get('.ke-quick-start');
        }

        function quickStart() {
            const choices = Object.entries(events).filter(eligible);
            if (!stores.length || !choices.length) throw new Error($t('Quick Start requires an available store view and email event.'));
            const orders = ['sales_email_order_template', 'sales_email_order_guest_template'];
            const presets = [
                ['Order confirmations', choices.filter(([source]) => orders.includes(source))],
                ['Sales emails', choices.filter(([, event]) => event.group === 'Sales')],
                ['Customer account', choices.filter(([, event]) => event.group === 'Customer account')],
                ['Newsletter', choices.filter(([, event]) => event.group === 'Newsletter')],
                ['All emails', choices]
            ].filter(([, members]) => members.length);
            const setup = {
                store: stores[0].id, scope: 'stores', chosen: new Set(presets[0][1].map(([source]) => source)),
                advanced: false, search: '', key: 'tide', kit: '', preview: '', assign: false, names: new Map(),
                custom: {title: '[[store.frontend_name]]', logo: '@logo', alt: $t('Store logo'), accent: ui.theme('tide').accent,
                    font: '', footer: ''},
                customAccent: false
            };
            let kits;

            function chooseEmails() {
                const panel = quickModal(0, 'Quick Start', `<h3>${t('Which emails do you want to design?')}</h3>
                    <div class="ke-actions ke-quick-presets" role="group" aria-label="${t('Email presets')}">
                    ${presets.map(([label], index) => btn(label === 'All emails' ? 'quick-select' : 'quick-preset', label,
                        '', String(index), 'aria-pressed="false"')).join('')}</div>
                    <p class="ke-quick-count" data-quick-count role="status"></p>
                    <details data-quick-advanced ${setup.advanced ? 'open' : ''}>
                        <summary>${t('Choose individual emails')}</summary>
                        ${field('Find an email', 'quick-search', setup.search, 'search')}
                        <div class="ke-choices" data-quick-choices></div>
                        <p data-quick-empty hidden>${t('No matching emails.')}</p>
                        ${btn('quick-clear', 'Clear selection', 'ke-quiet')}
                    </details>
                    ${scopeFields(setup.store, setup.scope)}
                    <p class="ke-quick-hint" data-quick-scope-note>${t('Default scope can apply to multiple stores.')}</p>`,
                'Choose style', () => {
                    if (!setup.chosen.size) throw new Error($t('Choose one or more events.'));
                    chooseStyle();
                });
                const buttons = Array.from(panel.querySelectorAll('[data-act=quick-preset], [data-act=quick-select]'));
                const list = get('[data-quick-choices]');
                const store = get('[data-store]'), scope = get('[data-scope]');
                const advanced = get('[data-quick-advanced]'), search = input('quick-search');
                const count = get('[data-quick-count]');
                const scopeNote = get('[data-quick-scope-note]');
                const next = get('[data-act=accept]');

                function updateSelection() {
                    const selected = choices.filter(([source]) => setup.chosen.has(source));
                    const total = $t(setup.chosen.size === 1 ? '%1 email selected' : '%1 emails selected')
                        .replace('%1', setup.chosen.size);
                    next.disabled = !selected.length;
                    count.textContent = !selected.length ? $t('Choose one or more events.') : selected.length <= 2 ?
                        `${total} · ${selected.map(([, event]) => $t(event.label)).join(' • ')}` : total;
                    buttons.forEach(button => {
                        const members = presets[+button.dataset.value][1];
                        button.setAttribute('aria-pressed', String(members.length === setup.chosen.size &&
                            members.every(([source]) => setup.chosen.has(source))));
                    });
                    list.querySelectorAll('[data-quick-event]').forEach(box => { box.checked = setup.chosen.has(box.value); });
                    error('');
                }

                function filterEmails() {
                    const query = setup.search.trim().toLowerCase();
                    const matches = choices.filter(([, event]) =>
                        `${$t(event.label)} ${$t(event.group)}`.toLowerCase().includes(query));
                    list.innerHTML = matches.map(([source, event]) =>
                        `<label class="ke-check"><input type="checkbox" data-quick-event value="${e(source)}" ${setup.chosen.has(source) ? 'checked' : ''}>
                        <span>${t(event.label)}<small>${t(event.group)}</small></span></label>`).join('');
                    get('[data-quick-empty]').hidden = !!matches.length;
                }

                buttons.forEach(button => {
                    button.onclick = () => {
                        setup.chosen = new Set(presets[+button.dataset.value][1].map(([source]) => source));
                        updateSelection();
                    };
                });
                get('[data-act=quick-clear]').onclick = () => { setup.chosen.clear(); updateSelection(); };
                list.onchange = ({target}) => {
                    setup.chosen[target.checked ? 'add' : 'delete'](target.value);
                    updateSelection();
                };
                advanced.ontoggle = () => { if (panel.isConnected) setup.advanced = advanced.open; };
                search.oninput = () => { setup.search = search.value; filterEmails(); };
                store.onchange = () => { setup.store = store.value; };
                scope.onchange = () => {
                    setup.scope = scope.value;
                    scopeNote.hidden = setup.scope !== 'default';
                };
                scopeNote.hidden = setup.scope !== 'default';
                filterEmails();
                updateSelection();
            }

            function chooseStyle() {
                const {custom} = setup;
                const panel = quickModal(1, 'Quick Start', `<h3>${t('Choose a style')}</h3>
                    <div data-themes>${ui.gallery(setup.key)}</div>
                    ${ui.select('Brand Kit', 'quick-kit',
                        {'':'Use the selected design', custom:'Configure for these drafts'}, setup.kit)}
                    <p class="ke-quick-hint">${t('Review drafts to see the selected style with your branding.')}</p>
                    <p data-quick-kit-status role="status" hidden></p>
                    <div data-quick-custom ${setup.kit === 'custom' ? '' : 'hidden'}>
                        <div class="ke-pair">
                            ${field('Store name', 'quick-title', custom.title)}
                            ${field('Accent color', 'quick-accent', custom.accent, 'color')}
                        </div>
                        <div class="ke-pair">
                            ${field('Logo source', 'quick-logo', custom.logo)}
                            ${field('Logo description', 'quick-alt', custom.alt)}
                        </div>
                        <small>${t('Use @logo for the store logo or enter an HTTPS image address.')}</small>
                        ${ui.fontStack('quick-font', custom.font)}
                        ${field('Footer', 'quick-footer', custom.footer, 'area')}
                </div>`, 'Review drafts', async () => {
                    const store = storeFor(setup.store);
                    const sources = choices.filter(([source]) => setup.chosen.has(source));
                    const selectedKit = setup.kit;
                    let docs = sources.map(([source, event]) => {
                        const doc = ui.starter(source, event, store, setup.scope, setup.key);
                        doc.name = Array.from(doc.name.replace(/[\p{Cc}<>]/gu, '')).slice(0, 110).join('').trim();
                        return doc;
                    });
                    if (selectedKit === 'custom') {
                        const title = custom.title.trim(), logo = custom.logo.trim(), footer = custom.footer.trim();
                        for (const {design} of docs) {
                            design.theme.accent = custom.accent;
                            design.theme.font_stack = custom.font;
                            // Each starter begins with one stock identity block.
                            const blocks = design.blocks.slice(1);
                            if (title) blocks.unshift(ui.block('brand', {text:title}));
                            if (logo) blocks.unshift(ui.block('image', {src:logo, text:custom.alt.trim()}));
                            if (footer) blocks.push(ui.block('text', {text:footer, align:'center', size:13}));
                            design.blocks = blocks;
                        }
                    }
                    const active = () => dialog.open && panel.isConnected;
                    const accept = get('[data-act=accept]');
                    accept.textContent = $t('Preparing your drafts…');
                    try {
                        error('');
                        if (selectedKit && selectedKit !== 'custom') {
                            const kit = kits.find(item => item.id === +selectedKit);
                            const applied = await api('library_apply', {id:kit.id, version:kit.version, documents:docs});
                            if (!active()) return;
                            docs = applied.documents;
                        }
                        const index = Math.max(0, docs.findIndex(doc => doc.source === setup.preview));
                        const preview = await api('preview', {document:docs[index]});
                        if (active()) quickReview(setup, docs, index, preview, chooseStyle);
                    } catch (problem) {
                        if (active()) throw problem;
                    } finally {
                        if (active()) accept.textContent = $t('Review drafts');
                    }
                }, chooseEmails);
                dialog.classList.add('ke-wide');

                const kitSelect = input('quick-kit'), kitStatus = get('[data-quick-kit-status]');
                const showKits = () => kitSelect.insertAdjacentHTML('beforeend',
                    kits.map(kit => option(kit.id, kit.name, setup.kit)).join(''));
                if (kits) {
                    showKits();
                } else {
                    kitStatus.hidden = false;
                    kitStatus.textContent = $t('Loading Brand Kits…');
                    api('library_list').then(items => {
                        if (!dialog.open || !panel.isConnected) return;
                        kits = items.filter(item => item.kind === 'brand');
                        showKits();
                        kitStatus.hidden = true;
                    }).catch(() => {
                        if (!dialog.open || !panel.isConnected) return;
                        kitStatus.textContent = $t('Brand Kits are unavailable. You can continue with the selected design or customize it here.');
                        kitStatus.hidden = false;
                    });
                }
                kitSelect.onchange = () => {
                    setup.kit = kitSelect.value;
                    get('[data-quick-custom]').hidden = setup.kit !== 'custom';
                    error('');
                };
                const accent = input('quick-accent');
                Object.keys(custom).forEach(key => {
                    const control = input('quick-' + key);
                    control.oninput = () => {
                        custom[key] = control.value;
                        if (key === 'accent') setup.customAccent = true;
                        error('');
                    };
                });
                get('[data-themes]').onclick = event => {
                    const button = event.target.closest('[data-act=palette]');
                    if (!button) return;
                    event.stopPropagation();
                    setup.key = button.dataset.value;
                    if (!setup.customAccent) {
                        custom.accent = ui.theme(setup.key).accent;
                        accent.value = custom.accent;
                    }
                    selectPalette(setup.key);
                    error('');
                };
                renderGallery(storeFor(setup.store), setup.scope, choices.find(([source]) => setup.chosen.has(source))[0]);
            }

            chooseEmails();
        }

        function quickReview(setup, docs, index, preview, back) {
            const store = storeFor(docs[0].store_id);
            const scope = docs[0].scope === 'default' ? $t('All stores (default scope)') : store.name;
            const total = $t(docs.length === 1 ? '%1 draft' : '%1 drafts').replace('%1', docs.length);
            const panel = quickModal(2, 'Review Quick Start designs', `<p class="ke-quick-count">${e(total)} · ${e(scope)}</p>
                <div class="ke-quick-review">
                    <div>${ui.select('Preview event', 'quick-preview', Object.fromEntries(docs.map((doc, index) =>
                        [index, events[doc.source].label])), String(index))}
                    ${field('Design name', 'quick-name', setup.names.get(docs[index].source) ?? docs[index].name, 'text', 'required')}
                    ${state.can.publish ? ui.check('Offer assignment after saving', 'quick-assign', setup.assign) : ''}</div>
                    <div><p data-quick-subject></p><p data-quick-warnings role="status"></p>${frame('Quick Start preview')}</div>
                </div>`, 'Save drafts', async () => {
                const assign = state.can.publish && setup.assign;
                const items = docs.map(doc => ({...doc, name: (setup.names.get(doc.source) ?? doc.name).trim()}));
                const invalid = items.findIndex(doc => !doc.name || [...doc.name].length > 110 || invalidName.test(doc.name));
                if (invalid !== -1) {
                    if (selector.value !== String(invalid)) {
                        selector.value = String(invalid);
                        selector.onchange();
                    }
                    name.setAttribute('aria-invalid', 'true');
                    requestAnimationFrame(() => { if (dialog.open && name.isConnected) name.focus(); });
                    throw new Error($t(invalidName.test(items[invalid].name) ?
                        'Design names cannot contain angle brackets or control characters.' :
                        'Enter a name of up to 110 characters.'));
                }
                const result = await api('save', {items});
                state.list = result.list;
                home({fresh:true});
                const drafts = result.list.filter(row => result.ids.includes(row.id));
                if (!assign) {
                    dialog.close();
                    tell($t('Drafts created.'));
                    return;
                }
                modal('Confirm publication and assignment', `<p>${t('Your drafts are saved. Confirm to publish them and replace the current Magento settings below.')}</p>
                    <ul>${drafts.map(row => `<li>${e(row.name)} · ${e(scope)}<small>${e(events[row.source].path)}</small></li>`).join('')}</ul>`,
                'Publish & assign', async () => {
                    const assigned = await api('assign', {items:drafts.map(selection)});
                    state.list = assigned.list;
                    dialog.close();
                    home();
                    tell($t('Designs published and assigned.'));
                });
            }, back);
            dialog.classList.add('ke-wide');
            const selector = input('quick-preview'), proof = get('iframe'), name = input('quick-name');
            const subject = get('[data-quick-subject]'), warnings = get('[data-quick-warnings]');
            const assign = input('quick-assign');
            get('[data-error]').id = 'ke-quick-error';
            name.setAttribute('aria-describedby', 'ke-quick-error');
            const show = result => {
                subject.textContent = result.subject;
                warnings.textContent = result.warnings.join(' ');
                canvas.show(proof, result.html);
                proof.classList.remove('ke-pending-proof');
            };
            setup.preview = docs[index].source;
            const clearNameError = () => {
                if (!name.hasAttribute('aria-invalid')) return;
                name.removeAttribute('aria-invalid');
                error('');
            };
            name.oninput = () => {
                setup.names.set(setup.preview, name.value);
                clearNameError();
            };
            if (assign) assign.onchange = () => { setup.assign = assign.checked; };
            const cache = new Map([[index, Promise.resolve(preview)]]);
            let serial = 0;
            selector.onchange = async () => {
                const key = Number(selector.value), current = ++serial, doc = docs[key];
                setup.preview = doc.source;
                name.value = setup.names.get(doc.source) ?? doc.name;
                clearNameError();
                warnings.textContent = $t('Rendering…');
                subject.textContent = '';
                proof.classList.add('ke-pending-proof');
                proof.srcdoc = '';
                if (!cache.has(key)) {
                    cache.set(key, api('preview', {document:doc}).catch(problem => {
                        cache.delete(key);
                        throw problem;
                    }));
                }
                try {
                    const result = await cache.get(key);
                    if (dialog.open && panel.isConnected && current === serial) show(result);
                } catch (problem) {
                    if (dialog.open && panel.isConnected && current === serial) warnings.textContent = problem.message;
                }
            };
            show(preview);
        }

        return {renderGallery, selectPalette, actions:{
            'quick-start': quickStart,
            'source-edit': sourceEditor,
            'source-preview': checkedSource,
            'source-token': sourceToken,
            'source-remove': visualLayout,
            'source-download': () => ui.download(state.doc.design.html_source, 'email-source.html', 'text/html')
        }};
    };
});

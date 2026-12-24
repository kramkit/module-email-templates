define(['./tools', './layout', 'mage/translate'], function (tools, layout, $t) {
    'use strict';

    const {escape: e, t, clone, option} = tools;
    const fields = {
        customer_group: ['Customer group', 'code'], order_total: ['Order grand total', 'number'],
        sku: ['Product', 'list'], category: ['Category', 'list'], country: ['Country code', 'code'],
        currency: ['Order currency code', 'code'], payment: ['Payment method code', 'code'],
        shipping: ['Shipping method code', 'code'], status: ['Order status code', 'code'],
        coupon: ['Coupon code', 'code'], segment: ['B2B or B2C', 'code'],
        customer_type: ['Guest or registered customer', 'code'], tracking: ['Tracking available', 'code']
    };
    const comparisons = {
        is: 'Is', is_not: 'Is not', gt: 'Greater than', gte: 'At least', lt: 'Less than', lte: 'At most',
        contains: 'Includes', not_contains: 'Excludes', present: 'Is present', empty: 'Is empty'
    };
    const operators = {
        code: ['is', 'is_not', 'present', 'empty'], number: ['is', 'is_not', 'gt', 'gte', 'lt', 'lte', 'present', 'empty'],
        list: ['contains', 'not_contains', 'present', 'empty']
    };
    const action = (name, label, value = '', extra = '') =>
        `<button type="button" class="ke-btn" data-dynamic-act="${name}" data-value="${e(value)}" ${extra}>${t(label)}</button>`;
    const input = (label, key, value = '', type = 'text', attrs = '') =>
        `<label class="ke-field"><span>${t(label)}</span><input data-dynamic-field="${key}" type="${type}" value="${e(value)}" ${attrs}></label>`;
    const select = (label, key, choices, value = '', attrs = '') =>
        `<label class="ke-field"><span>${t(label)}</span><select data-dynamic-field="${key}" ${attrs}>${
            Object.entries(choices).map(([key, title]) => option(key, $t(title), value)).join('')}</select></label>`;
    const dataValue = (node, key) => node.querySelector(`[data-dynamic-field="${key}"]`)?.value || '';
    const translateError = root => root.parentElement.querySelector('[data-error]');
    const ruleFields = Object.fromEntries(Object.entries(fields).map(([key, [label]]) => [key, label]));
    const pathTo = (tree, path) => path === '' ? tree : path.split('.').reduce((group, index) => group.children[Number(index)], tree);
    const hasValue = operator => !['present', 'empty'].includes(operator);
    const newCondition = () => ({field: 'customer_group', operator: 'is', value: ''});
    const pickKinds = {sku: 'product', category: 'category', customer_group: 'group'};
    const pickTitles = {product: 'Choose products', category: 'Find categories', group: 'Find customer groups', rule: 'Choose cart price rule'};
    const searchMarkup = kind => `${input(kind === 'product' ? 'Search names or SKUs' : 'Search by name', 'catalog_query', '', 'search', 'maxlength="100"')}
        <div class="ke-actions">${action('catalog-search', 'Search')}</div><div data-catalog-results aria-live="polite"></div>`;

    function rulesMarkup(group, path = '', depth = 1, names = {}) {
        const children = group.children.map((entry, index) => {
            const address = path === '' ? `${index}` : `${path}.${index}`;
            if (entry.children) return rulesMarkup(entry, address, depth + 1, names);
            const choices = Object.fromEntries(operators[fields[entry.field][1]].map(key => [key, comparisons[key]]));
            const attrs = `data-path="${address}"`;
            return `<div class="ke-dynamic-rule">${select('Field', 'field', ruleFields, entry.field, attrs)}
                ${select('Operator', 'operator', choices, entry.operator, attrs)}
                ${hasValue(entry.operator) ? `<div>${input('Value', 'value', entry.value, 'text', attrs + ' maxlength="128"')}
                    ${names[pickKinds[entry.field]]?.[entry.value] ? `<small>${e(names[pickKinds[entry.field]][entry.value])}</small>` : ''}
                    ${pickKinds[entry.field] ? action('find-rule-value', pickTitles[pickKinds[entry.field]], address) : ''}
                    </div>` : '<span></span>'}
                ${action('remove-rule', 'Remove', address)}</div>`;
        }).join('');
        return `<fieldset class="ke-dynamic-group"><legend>${t(depth === 1 ? 'Match rules' : 'Rule group')}</legend>
            ${select('Combination', 'mode', {all: 'All rules (AND)', any: 'Any rule (OR)'}, group.mode, `data-path="${path}"`)}
            ${children}<div class="ke-actions">${action('add-rule', 'Add rule', path)}
            ${depth < 4 ? action('add-group', 'Add group', path) : ''}
            ${depth > 1 ? action('remove-rule', 'Remove group', path) : ''}</div></fieldset>`;
    }

    return function ({state, api, modal, dialog, remember, refresh}) {
        const body = () => dialog.querySelector('.ke-modal-main');
        const context = (store = state.doc.store_id) => ({source: state.doc.source, store_id: store});
        const localAction = event => event.target.closest('[data-dynamic-act]');
        function perform(node, callback) {
            if (node.getAttribute('aria-busy') === 'true') return;
            node.setAttribute('aria-busy', 'true');
            const error = translateError(node);
            error.textContent = '';
            Promise.resolve().then(callback).catch(reason => {
                error.textContent = reason.message;
            }).finally(() => node.removeAttribute('aria-busy'));
        }

        function catalog(node, kind, selectItem, selected = new Map(), changed = () => {}) {
            const result = node.querySelector('[data-catalog-results]');
            let query = '';
            let page = 1;
            let rows = [];
            let more = false;
            const show = () => {
                const list = rows.map((row, index) => {
                    const checked = selected.has(row.value);
                    return `<li>${row.image ? `<img src="${e(row.image)}" alt="" width="42" height="42" loading="lazy"> ` : ''}
                        <strong>${e(row.label)}</strong> <small>${e(row.value)}</small>
                        ${action('catalog-pick', checked ? 'Remove' : 'Select', index, `aria-pressed="${checked}"`)}</li>`;
                }).join('');
                result.innerHTML = (list ? `<ul class="ke-dynamic-variables">${list}</ul>` : `<p>${t('No matching entries.')}</p>`) +
                    `<div class="ke-actions">${page > 1 ? action('catalog-page', 'Previous', page - 1) : ''}
                        ${more ? action('catalog-page', 'Next', page + 1) : ''}</div>`;
            };
            const request = next => perform(body(), async () => {
                const data = await api('dynamic_commerce_search', {...context(), kind, query, page: next});
                if (!node.isConnected) return;
                ({page, more, items: rows} = data);
                for (const row of rows) {
                    if (selected.has(row.value)) selected.set(row.value, row.label);
                }
                show();
                changed();
            });
            const search = () => {
                query = dataValue(node, 'catalog_query').trim();
                request(1);
            };
            node.onkeydown = event => {
                if (event.key === 'Enter' && event.target.dataset.dynamicField === 'catalog_query') {
                    event.preventDefault();
                    search();
                }
            };
            node.onclick = event => {
                const button = localAction(event);
                if (!button) return;
                event.stopPropagation();
                switch (button.dataset.dynamicAct) {
                    case 'catalog-search': return search();
                    case 'catalog-page': return request(Number(button.dataset.value));
                    case 'catalog-pick':
                        selectItem(rows[Number(button.dataset.value)], selected);
                        if (node.isConnected) {
                            show();
                            changed();
                        }
                }
            };
            search();
            return show;
        }

        function productPicker() {
            const block = layout.get(state.doc.design.blocks, state.index);
            if (block?.type !== 'products') return;
            const selected = new Map((block.skus || '').split(',').map(sku => sku.trim()).filter(Boolean)
                .map(sku => [sku, state.commerceLabels?.product?.[sku] || sku]));
            modal('Choose products', `<p>${t('Choose up to six products. The selection order is kept.')}</p>
                <ul data-catalog-selection aria-live="polite"></ul><div data-catalog-picker>${searchMarkup('product')}</div>`,
                'Apply products', async () => {
                    if (!selected.size) throw new Error($t('Choose at least one product.'));
                    remember();
                    block.skus = [...selected.keys()].join(',');
                    state.commerceLabels ||= {};
                    state.commerceLabels.product = Object.fromEntries(selected);
                    dialog.close();
                    refresh();
                });
            const target = body().querySelector('[data-catalog-selection]');
            const render = () => {
                target.innerHTML = [...selected].map(([value, name]) =>
                    `<li>${e(name)}${name === value ? '' : ` <small>${e(value)}</small>`}
                    ${action('remove-product', 'Remove', value)}</li>`).join('');
            };
            target.onclick = event => {
                const button = localAction(event);
                if (button?.dataset.dynamicAct !== 'remove-product') return;
                selected.delete(button.dataset.value);
                render();
                updateResults();
            };
            const toggle = row => {
                if (selected.delete(row.value)) return;
                if (selected.size === 6) {
                    translateError(body()).textContent = $t('Choose up to six products.');
                    return;
                }
                if (!row.value || /[,<>\r\n]/.test(row.value)) {
                    translateError(body()).textContent = $t('This product SKU cannot be used in a product list.');
                    return;
                }
                translateError(body()).textContent = '';
                selected.set(row.value, row.label);
            };
            render();
            const updateResults = catalog(body().querySelector('[data-catalog-picker]'), 'product', toggle, selected, render);
        }

        function couponPicker() {
            const block = layout.get(state.doc.design.blocks, state.index);
            if (block?.type !== 'coupon') return;
            modal('Choose cart price rule', `<p>${t('Search active rules with a specific, manually configured coupon.')}</p>
                <div data-catalog-picker>${searchMarkup('rule')}</div>`);
            catalog(body().querySelector('[data-catalog-picker]'), 'rule', row => {
                remember();
                block.rule_id = Number(row.value);
                state.commerceLabels ||= {};
                state.commerceLabels.rule = {[row.value]: row.label};
                dialog.close();
                refresh();
            });
        }

        function conditions() {
            const block = layout.get(state.doc.design.blocks, state.index);
            if (!block || ['native', 'sales_section'].includes(block.type)) return;
            const model = Array.isArray(block.rules) || !block.rules ? {mode: 'all', children: []} : clone(block.rules);
            modal('Smart conditions', `<p>${t('Show this block when the rules match the email context. Choose products, categories or customer groups by name. Enter Magento codes for country, currency, shipping, payment and status.')}</p>
                <div data-rule-tree></div><div data-rule-picker hidden></div>`, 'Apply conditions', async () => {
                const candidate = clone(state.doc);
                const draft = layout.get(candidate.design.blocks, state.index);
                delete draft.rules;
                if (model.children.length) draft.rules = clone(model);
                await api('validate', {document: candidate});
                remember();
                if (draft.rules) block.rules = draft.rules;
                else delete block.rules;
                dialog.close();
                refresh();
            });
            const node = body();
            const pickerNode = node.querySelector('[data-rule-picker]');
            let pickerPath = null;
            function closePicker() {
                pickerNode.hidden = true;
                pickerNode.replaceChildren();
                pickerPath = null;
            }
            const render = () => {
                node.querySelector('[data-rule-tree]').innerHTML = rulesMarkup(model, '', 1, state.commerceLabels);
            };
            render();
            node.addEventListener('input', event => {
                const control = event.target;
                if (control.dataset.dynamicField === 'value') pathTo(model, control.dataset.path).value = control.value;
            });
            node.addEventListener('change', event => {
                const control = event.target;
                const key = control.dataset.dynamicField;
                if (!['field', 'operator', 'mode'].includes(key)) return;
                closePicker();
                const entry = pathTo(model, control.dataset.path);
                entry[key] = control.value;
                if (key === 'field') {
                    entry.operator = operators[fields[control.value][1]][0];
                    entry.value = '';
                }
                render();
                node.querySelector(`[data-dynamic-field="${key}"][data-path="${control.dataset.path}"]`)?.focus();
            });
            node.addEventListener('click', event => {
                const button = localAction(event);
                if (!button || pickerNode.contains(button)) return;
                const path = button.dataset.value;
                if (button.dataset.dynamicAct === 'find-rule-value') {
                    if (pickerPath === path) return closePicker();
                    const entry = pathTo(model, path);
                    const kind = pickKinds[entry.field];
                    pickerPath = path;
                    pickerNode.hidden = false;
                    pickerNode.innerHTML = `<strong>${t(pickTitles[kind])}</strong><div>${searchMarkup(kind)}</div>`;
                    catalog(pickerNode.lastElementChild, kind, row => {
                        entry.value = row.value;
                        state.commerceLabels ||= {};
                        state.commerceLabels[kind] = {...state.commerceLabels[kind], [row.value]: row.label};
                        closePicker();
                        render();
                        node.querySelector(`[data-dynamic-act="find-rule-value"][data-value="${path}"]`)?.focus();
                    });
                    pickerNode.querySelector('input').focus();
                    pickerNode.scrollIntoView({block: 'nearest'});
                    return;
                }
                closePicker();
                if (button.dataset.dynamicAct === 'remove-rule') {
                    const parts = path.split('.');
                    const index = Number(parts.pop());
                    pathTo(model, parts.join('.')).children.splice(index, 1);
                } else {
                    const parent = pathTo(model, path);
                    parent.children.push(button.dataset.dynamicAct === 'add-group' ? {mode: 'all', children: [newCondition()]} : newCondition());
                }
                render();
            });
        }

        function simulation() {
            const current = state.conditions || {};
            const salesEvent = state.doc.source.startsWith('sales_email_');
            const choices = salesEvent ? Object.entries(fields) : Object.entries(fields).filter(([key]) =>
                ['customer_group', 'segment', 'customer_type'].includes(key));
            modal('Simulate smart conditions', `<p>${t('Blank inputs use the selected example scenario. Separate multiple SKUs or category IDs with commas.')}</p>
                <div class="ke-dynamic-grid">${choices.map(([key, [label]]) => {
                    const options = {segment: {'': 'Use example', b2b: 'B2B', b2c: 'B2C'},
                        customer_type: {'': 'Use example', guest: 'Guest', registered: 'Registered'},
                        tracking: {'': 'Use example', yes: 'Yes', no: 'No'}}[key];
                    return options ? select(label, key, options, current[key]) : input(label, key, current[key], 'text', 'maxlength="2500"');
                }).join('')}</div>
                ${state.conditions ? action('clear-simulation', 'Return to the editor') : ''}`, 'Preview simulation', async () => {
                const values = Object.fromEntries(choices.map(([key]) => [key, dataValue(body(), key).trim()]).filter(([, value]) => value));
                await api('dynamic_simulate', {...context(), conditions: values});
                state.conditions = values;
                state.entity = 0;
                dialog.close();
                refresh();
            });
            body().addEventListener('click', event => {
                if (localAction(event)?.dataset.dynamicAct !== 'clear-simulation') return;
                state.conditions = null;
                dialog.close();
                refresh();
            });
        }

        async function picker() {
            const result = await api('dynamic_search', context());
            const statuses = {'': 'Any status', ...result.statuses};
            modal('Find a sales record', `<p>${t(result.guest ? 'Guest records from this store view' : 'Registered customer records from this store view')}</p>
                <div class="ke-dynamic-grid">${input('Record number starts with', 'increment', '', 'search', 'maxlength="64"')}
                ${input('Internal document ID', 'entity', '', 'number', 'min="1"')}${input('Exact order number','order_number','','search','maxlength="64"')}
                ${input('Exact customer email', 'email', '', 'email', 'maxlength="254" autocomplete="off"')}
                ${input('Created on or after (UTC)', 'from', '', 'date')}${input('Created on or before (UTC)', 'to', '', 'date')}
                ${select('Order status', 'status', statuses)}</div>
                <div class="ke-actions">${action('search-records', 'Search')}${state.entity ? action('sample', 'Return to example') : ''}</div>
                <div data-search-result aria-live="polite"></div>`);
            const node = body();
            const list = node.querySelector('[data-search-result]');
            let filters = {};
            function show(data) {
                const rows = data.records.map(row => `<tr><td>${e(row.increment_id)}</td><td>${e(row.order_increment)}</td>
                    <td>${e(result.statuses[row.status] || row.status)}</td><td>${e(row.created_at)}</td>
                    <td>${action('preview-record', 'Preview', row.entity_id)}</td></tr>`).join('');
                list.innerHTML = rows ? `<div class="ke-dynamic-scroll"><table class="ke-dynamic-records"><thead><tr>
                    <th scope="col">${t('Record')}</th><th scope="col">${t('Order')}</th><th scope="col">${t('Order status')}</th>
                    <th scope="col">${t('Created (UTC)')}</th><th scope="col">${t('Action')}</th></tr></thead><tbody>${rows}</tbody></table></div>`
                    : `<p>${t('No matching records.')}</p>`;
                if (data.page > 1 || data.more) {
                    list.innerHTML += `<div class="ke-actions">${data.page > 1 ? action('page', 'Previous', data.page - 1) : ''}
                        ${data.more ? action('page', 'Next', data.page + 1) : ''}</div>`;
                }
            }
            function search(page) {
                perform(node, async () => show(await api('dynamic_search', {...context(), ...filters, page})));
            }
            function searchFirst() {
                filters = Object.fromEntries(['increment', 'entity', 'order_number', 'email', 'from', 'to', 'status'].map(key => [key, dataValue(node, key)]));
                search(1);
            }
            show(result);
            node.addEventListener('keydown', event => {
                if (event.key === 'Enter' && event.target.matches('input,select')) {
                    event.preventDefault();
                    searchFirst();
                }
            });
            node.addEventListener('click', event => {
                const button = localAction(event);
                if (!button) return;
                switch (button.dataset.dynamicAct) {
                    case 'search-records': return searchFirst();
                    case 'page': return search(Number(button.dataset.value));
                    case 'preview-record': case 'sample':
                        state.entity = Number(button.dataset.value || 0);
                        state.conditions = null;
                        dialog.close();
                        refresh();
                }
            });
        }

        async function variables() {
            const data = await api('dynamic_variables', context());
            modal('Variables for this event', `${input('Search variables', 'query', '', 'search', 'maxlength="100"')}
                <div data-variable-list aria-live="polite"></div>`);
            const node = body();
            const render = () => {
                const query = dataValue(node, 'query').toLocaleLowerCase();
                const native = Object.entries(state.event.tokens).map(([code,label]) => ({code,label,native:true}));
                const results = [...data.variables,...native].filter(row => `${row.label} ${row.code}`.toLocaleLowerCase().includes(query));
                node.querySelector('[data-variable-list]').innerHTML = results.length ? `<ul class="ke-dynamic-variables">${
                    results.map(row => `<li><strong>${e(row.label)}</strong> <small>${t(row.native ? 'Event variable' : 'Global variable')}</small> <code>[[${row.native ? '' : 'kk_global.'}${e(row.code)}]]</code>
                        ${action('copy-variable', 'Copy token', (row.native ? '' : 'kk_global.') + row.code)}</li>`).join('')}</ul>`
                    : `<p>${t('No variables match this event and search.')}</p>`;
            };
            node.addEventListener('input', render);
            node.addEventListener('click', event => {
                const button = localAction(event);
                if (button?.dataset.dynamicAct === 'copy-variable') {
                    perform(node, async () => {
                        await navigator.clipboard.writeText(`[[${button.dataset.value}]]`);
                        button.textContent = $t('Copied');
                    });
                }
            });
            render();
        }

        async function settings() {
            const store = Number(state.doc.store_id);
            let scope = store;
            let profile = await api('dynamic_list', {...context(scope), preview_store_id: store});
            modal('Email variables and tracking', `<div class="ke-actions">${select('Settings scope', 'scope',
                {[store]: 'Current store view', 0: 'All stores default'}, scope)}</div><div data-dynamic-profile></div>`,
            'Save settings', async () => {
                const draft = read();
                await api('dynamic_save', {...context(scope), settings: draft, revision: profile.revision});
                const catalog = await api('dynamic_variables', context());
                state.customTokens = Object.fromEntries(catalog.variables.map(v => ['kk_global.' + v.code, v.label]));
                dialog.close();
                refresh();
            });
            const node = body();
            const editor = node.querySelector('[data-dynamic-profile]');
            let tab = 'variables';
            function read() {
                return {
                    variables: Array.from(editor.querySelectorAll('[data-variable-row]'), row => ({
                        code: dataValue(row, 'code').trim(), label: dataValue(row, 'label'),
                        provider: dataValue(row, 'provider'), value: dataValue(row, 'value'), fallback: dataValue(row, 'fallback'),
                        events: Array.from(row.querySelector('[data-dynamic-field="events"]').selectedOptions, entry => entry.value)
                    })),
                    tracking: Array.from(editor.querySelectorAll('[data-track-row]'), row => ({
                        code: dataValue(row, 'code').trim(), type: dataValue(row, 'type'), url: dataValue(row, 'url').trim()
                    })),
                    business_groups: dataValue(editor, 'business_groups').split(',').map(value => value.trim()).filter(Boolean)
                };
            }
            function render() {
                const {variables, tracking, business_groups: groups} = profile.settings;
                editor.innerHTML = `<p>${t(profile.inherited ? 'This store uses the default profile. Saving creates a store profile.' : 'Changes apply to previews and future deliveries for this scope.')}</p>
                    <div class="ke-actions">${action('tab', 'Global variables', 'variables', `aria-pressed="${tab === 'variables'}"`)}
                    ${action('tab', 'Tracking URLs', 'tracking', `aria-pressed="${tab === 'tracking'}"`)}
                    ${action('tab', 'B2B groups', 'groups', `aria-pressed="${tab === 'groups'}"`)}</div>
                    <section ${tab === 'variables' ? '' : 'hidden'}><p>${t('Leave the event list unselected for a variable available in every event. If the chosen provider has no value, the fallback is used.')}</p>
                    ${input('Find variables by code or label', 'filter', '', 'search')}
                    ${variables.map((row, index) => `<fieldset class="ke-dynamic-group" data-variable-row><legend>${e(row.code || $t('Global variable'))}</legend>
                        <div class="ke-dynamic-grid">${input('Code', 'code', row.code, 'text', 'maxlength="48"')}
                        ${input('Label', 'label', row.label, 'text', 'maxlength="100"')}
                        ${select('Value source', 'provider', {...(row.provider && !(row.provider in profile.providers) ? {[row.provider]: row.provider} : {}), ...profile.providers}, row.provider)}
                        ${input('Fixed text', 'value', row.value, 'text', 'maxlength="1000"')}
                        ${input('Fallback text', 'fallback', row.fallback, 'text', 'maxlength="1000"')}
                        <label class="ke-field"><span>${t('Available events')}</span><select data-dynamic-field="events" multiple size="4">${
                            Object.entries(profile.events).map(([id, title]) => option(id, title, row.events.includes(id) ? id : '')).join('')}</select></label></div>
                        ${Object.hasOwn(profile.samples || {}, row.code) ? `<p>${t('Saved example for this event')} <output>${e(profile.samples[row.code])}</output></p>` : ''}
                        ${action('remove-variable', 'Remove variable', index)}</fieldset>`).join('')}
                    ${action('add-variable', 'Add variable')}</section>
                    <section ${tab === 'tracking' ? '' : 'hidden'}><p>${t('A matching shipping method takes priority over a carrier code. Insert {number} where the encoded tracking number belongs. Use @tracking as a block destination.')}</p>
                    ${tracking.map((row, index) => `<fieldset class="ke-dynamic-group" data-track-row><legend>${e(row.code || $t('Tracking mapping'))}</legend>
                        <div class="ke-dynamic-grid">${select('Match', 'type', {method: 'Shipping method code', carrier: 'Track carrier code'}, row.type)}
                        ${input('Method or carrier code', 'code', row.code, 'text', 'maxlength="128"')}
                        ${select('Apply carrier preset', 'preset', {'': 'Choose a preset', ...Object.fromEntries(Object.keys(profile.presets).map(key => [key, key]))})}
                        ${input('HTTPS tracking URL', 'url', row.url, 'url', 'maxlength="700"')}</div>
                        ${action('remove-tracking', 'Remove mapping', index)}</fieldset>`).join('')}
                    ${action('add-tracking', 'Add mapping')}</section>
                    <section ${tab === 'groups' ? '' : 'hidden'}>${input('B2B customer group IDs', 'business_groups', groups.join(', '))}
                        <p>${t('Separate group IDs with commas. Commerce company order information takes priority when available.')}</p></section>`;
            }
            render();
            node.addEventListener('change', event => {
                const control = event.target;
                if (control.dataset.dynamicField === 'scope') {
                    perform(node, async () => {
                        const next = Number(control.value);
                        try {
                            profile = await api('dynamic_list', {...context(next), preview_store_id: store});
                            scope = next;
                            render();
                        } catch (error) {
                            control.value = scope;
                            throw error;
                        }
                    });
                } else if (control.dataset.dynamicField === 'preset' && control.value) {
                    control.closest('[data-track-row]').querySelector('[data-dynamic-field="url"]').value = profile.presets[control.value];
                    control.value = '';
                }
            });
            node.addEventListener('input', event => {
                if (event.target.dataset.dynamicField !== 'filter') return;
                const query = event.target.value.toLocaleLowerCase();
                editor.querySelectorAll('[data-variable-row]').forEach(row => {
                    row.hidden = !`${dataValue(row, 'code')} ${dataValue(row, 'label')}`.toLocaleLowerCase().includes(query);
                });
            });
            node.addEventListener('click', event => {
                const button = localAction(event);
                if (!button) return;
                profile.settings = read();
                const {variables, tracking} = profile.settings;
                const index = Number(button.dataset.value);
                switch (button.dataset.dynamicAct) {
                    case 'tab': tab = button.dataset.value; break;
                    case 'add-variable': variables.push({code: '', label: '', provider: '', value: '', fallback: '', events: []}); break;
                    case 'remove-variable': variables.splice(index, 1); break;
                    case 'add-tracking': tracking.push({type: 'method', code: '', url: ''}); break;
                    case 'remove-tracking': tracking.splice(index, 1);
                }
                render();
            });
        }
        return {conditions, simulation, picker, variables, settings, productPicker, couponPicker};
    };
});

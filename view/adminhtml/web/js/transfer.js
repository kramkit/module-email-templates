define(["./tools","./canvas","mage/translate"], function (ui, canvas, $t) {
    'use strict';
    const {escape: e, t, button: btn, option} = ui;
    return function ({api, modal, dialog, state, events, stores, storeOptions, scopeOptions, selection, home, edit, tell, run}) {
        const $ = sel => dialog.querySelector(sel);
        async function download(items) {
            const result = await api('package', state.doc ? {document: state.doc} : {items: items.map(selection)});
            const data = Uint8Array.from(atob(result.archive), c => c.charCodeAt(0));
            ui.download(data, 'email-studio-' + result.count + '.zip', 'application/zip');
        }

        async function inspect(file) {
            const {items, digest} = await api('inspect', {}, file);
            modal('Review design package', `<p>${t('Review the destination for each design. New drafts are independent. Updating a draft creates a revision and keeps the published content unchanged.')}</p>
                ${items.map((item, index) => `<section class="ke-card" data-map="${index}">
                    <strong>${e(item.name)}</strong><small>${e(events[item.source]?.label)} · ${e(item.origin)} ${item.matched ? '' : t('· Select a new store')}</small>
                    <p>${+item.images} ${t('local images')} · ${+item.references} ${t('logo or remote references')}</p>
                    <small>${e(item.files.join(' · '))}</small>
                    ${(item.warnings || []).map(warning => `<p>${e(warning)}</p>`).join('')}
                    <div class="ke-pair"><label class="ke-field"><span>${t('Store')}</span><select data-destination>
                    ${item.matched ? '' : option('', $t('Choose a store'), '')}${storeOptions(item.matched ? item.store_id : '')}</select></label>
                    <label class="ke-field"><span>${t('Scope')}</span><select data-target-scope>${scopeOptions(item.scope)}</select></label></div>
                    <label class="ke-field"><span>${t('Action')}</span><select data-target></select></label></section>`).join('')}`,
            'Import drafts', async () => {
                const choices = Array.from(dialog.querySelectorAll('[data-map]'), section => {
                    const read = key => section.querySelector(`[data-${key}]`).value;
                    const target = read('target');
                    if (!read('destination') && target !== 'skip') throw new Error($t('Choose the destination store or skip this design.'));
                    const row = state.list.find(row => row.id === +target);
                    return {store_id: +read('destination') || stores[0].id, scope: read('target-scope'),
                        skip: target === 'skip', target: row ? selection(row) : null};
                });
                const result = await api('import', {digest, choices}, file);
                state.list = result.list;
                state.query = state.filter = state.status = '';
                dialog.close();
                home();
                tell($t('Imported drafts') + ' · ' + result.ids.length);
            });
            for (const section of dialog.querySelectorAll('[data-map]')) {
                const store = section.querySelector('[data-destination]');
                const scope = section.querySelector('[data-target-scope]');
                const update = () => {
                    const source = items[+section.dataset.map].source;
                    section.querySelector('[data-target]').innerHTML = option('new', $t('Create new draft'), 'new') +
                        option('skip', $t('Skip'), '') + state.list.filter(row => row.store_id === +store.value &&
                            row.scope === scope.value && row.source === source).map(row =>
                            option(row.id, `${$t('Update')} · ${row.name} (#${row.id}, v${row.version})`, '')).join('');
                };
                store.onchange = scope.onchange = update;
                update();
            }
        }

        const eventOptions = () => option('', $t('Detect automatically'), '') +
            Object.entries(events).map(([id, event]) => option(id, $t(event.label), '')).join('');
        const reviewFields = () => `<label class="ke-field"><span>${t('Destination event')}</span><select data-source>
            ${eventOptions()}</select></label>${ui.check('Refresh an unchanged previous import', 'refresh', false)}`;
        const warnings = items => items.length
            ? `<ul>${[...new Set(items)].map(warning => `<li>${e(warning)}</li>`).join('')}</ul>` : '';

        function comparison(result, apply, back) {
            const plan = result.plan;
            const write = ['create', 'refresh'].includes(plan.status);
            const open = !plan.deleted;
            const label = !open ? '' : !write ? 'Open existing draft' : plan.status === 'refresh' ? 'Refresh draft' : 'Create draft';
            const frame = (type, title, preview) => `<section><h3>${t(title)}</h3>
                <p><strong>${t('Subject')}</strong> ${e(preview.subject)}</p>
                <iframe data-review="${type}" class="ke-proof" sandbox="allow-same-origin" referrerpolicy="no-referrer" title="${t(title)}"></iframe>
            </section>`;
            modal('Review conversion', `<strong>${e(result.document.name)}</strong><small>${e(events[result.document.source]?.label)}</small>
                ${result.attachments.length ? `<p><strong>${t('Matched attachments')}</strong>
                    ${e(result.attachments.map(a => a.filename).join(' · '))}</p>` : ''}
                ${result.images ? `<p>${+result.images} ${t('matched images')}</p>` : ''}
                ${warnings([...result.warnings, ...plan.warnings, ...result.after.warnings])}
                ${write ? '' : `<p>${t('The existing draft will be preserved.')}</p>`}
                <p>${t('The original shows legacy placeholders. The converted preview uses sample data. Images and links are inactive in both previews.')}</p>
                <div class="ke-pair">${frame('before', 'Original layout', result.before)}${frame('after', 'Converted design', result.after)}</div>
                <button type="button" class="ke-btn" data-migration-back>${t('Back to template selection')}</button>`, label, async () => {
                const record = write ? await apply() : plan;
                if (record.deleted) throw new Error($t('Recover the existing draft in Email Studio before opening it.'));
                state.list = await api('list');
                const draft = await api('load', {id: record.id});
                dialog.close();
                edit(draft.document, draft.history);
                tell($t('Draft opened. Review the content and attachments before publishing.'));
            });
            dialog.classList.add('ke-wide');
            canvas.show($('[data-review=before]'), result.before.html, null, true);
            canvas.show($('[data-review=after]'), result.after.html, null, true);
            $('[data-migration-back]').onclick = () => run(back);
        }

        function archivePicker(file, store, origin, scan) {
            const items = scan.items;
            modal('Select an archived template', `<label class="ke-field"><span>${t('Archive template')}</span>
                <select data-archive-record>
                ${items.map(row => option(row.key, (row.id ? '#' + row.id + ' · ' : '') + row.name, items[0].key)).join('')}</select>
                </label>${reviewFields()}${warnings(scan.warnings)}
                <button type="button" class="ke-btn" data-migration-back>${t('Choose another source')}</button>`,
            'Review conversion', async () => {
                const payload = {digest: scan.digest, key: $('[data-archive-record]').value, source: $('[data-source]').value,
                    store_id: store, origin, refresh: $('[data-field=refresh]').checked};
                const result = await api('migration_archive_review', payload, file);
                comparison(result, () => api('migration_archive_apply', payload, file),
                    () => archivePicker(file, store, origin, scan));
            });
            const updateSource = () => {
                $('[data-source]').value = items.find(row => row.key === $('[data-archive-record]').value)?.source || '';
            };
            $('[data-archive-record]').onchange = updateSource;
            $('[data-migration-back]').onclick = () => run(() => migration(store));
            updateSource();
        }

        async function migration(store = stores[0].id) {
            const candidates = await api('scan', {store_id: store});
            modal('Migrate templates', `<label class="ke-field"><span>${t('Store view')}</span><select data-migrate-store>${storeOptions(store)}</select></label>
                <label class="ke-field"><span>${t('Source')}</span><select data-migrate-mode>${option('database', $t('Magento database'), 'database')}
                ${option('archive', $t('ZIP export'), '')}</select></label>
                <section data-migrate-database>
                    <label class="ke-field"><span>${t('Detected templates')}</span><select data-candidate>
                    ${option('', $t('Enter a template ID'), '')}${candidates.map(c =>
                        option(c.id, `#${c.id} · ${c.name}${c.origin ? ' · ' + c.origin : ''}`, '')).join('')}</select></label>
                    ${ui.field('Magento template ID', 'legacy', '', 'number', 'min="1"')}${reviewFields()}
                </section>
                <section data-migrate-archive hidden>
                    <label class="ke-field"><span>${t('Export ZIP')}</span><input type="file" accept=".zip,application/zip" data-migrate-file></label>
                    ${ui.field('Archive origin', 'origin', '', 'text', 'maxlength="63"')}
                    <small>${t('Use the same origin name for repeated exports from one source store. Use different names for different installations.')}</small>
                </section>`,
            'Continue', async () => {
                if ($('[data-migrate-mode]').value === 'archive') {
                    const file = $('[data-migrate-file]').files[0];
                    if (!file) throw new Error($t('Choose an email template export ZIP.'));
                    const origin = $('[data-field=origin]').value;
                    const scan = await api('migration_archive_scan', {store_id: store, origin}, file);
                    archivePicker(file, store, origin, scan);
                    return;
                }
                const payload = {id: +$('[data-field=legacy]').value, source: $('[data-source]').value, store_id: store,
                    refresh: $('[data-field=refresh]').checked};
                const result = await api('migration', payload);
                comparison(result, () => api('migrate', payload), () => migration(store));
            });
            $('[data-migrate-store]').onchange = event => run(() => migration(+event.target.value));
            $('[data-migrate-mode]').onchange = event => {
                $('[data-migrate-database]').hidden = event.target.value !== 'database';
                $('[data-migrate-archive]').hidden = event.target.value !== 'archive';
            };
            $('[data-candidate]').onchange = event => {
                const candidate = candidates.find(row => row.id === +event.target.value);
                $('[data-field=legacy]').value = candidate?.id || '';
                $('[data-source]').value = candidate?.source || '';
            };
        }
        return {download, inspect, migration};
    };
});

define(["./tools","./operations","./navigation","mage/translate"], function(ui,operations,nav,$t) {
    'use strict';
    const {escape:e, t, button:btn, option} = ui;
    const frame = name => `<section><strong>${e(name)}</strong><iframe class="ke-proof" title="${e(name)}" sandbox="allow-same-origin" referrerpolicy="no-referrer"></iframe></section>`;
    const bar = items => `<nav class="ke-utilities ke-actions">${items.filter(Boolean).join('')}</nav>`;
    const headings = {review:'In review', approved:'Approved', scheduled:'Scheduled', failed:'Needs attention'};
    const workflowLabel = row => headings[row.workflow] ? $t(headings[row.workflow]) + (row.scheduled_at ? ' · ' + nav.stamp(row.scheduled_at) + ' ' + nav.zone : '') : '';
    return function(context) {
        const {state, root, api, modal, dialog, remember, refresh, run, tell, stores, storeOptions, storeFor, selection,
            dirty, edit, home, click, admin, canvas} = context;
        const extras = operations(context);
        const get = selector => dialog.querySelector(selector);
        const all = selector => Array.from(dialog.querySelectorAll(selector));
        const key = `kramkit.email.recovery.${admin || 0}.${location.pathname.split('/kkmail/')[0]}`;
        let last = '', owned = null, pristine = '', offered = null;
        function beginRecovery({starter = false, restored = null} = {}) {
            // Merely opening a sample should not replace a draft saved by another tab.
            pristine = starter ? JSON.stringify(state.doc) : '';
            owned = restored;
            last = restored ? JSON.stringify(state.doc) : '';
        }
        function recovery() {
            try {
                const raw = localStorage.getItem(key);
                const value = JSON.parse(raw);
                if (value?.doc && value.time > Date.now() - 7 * 86400000) return {...value, raw};
                if (raw && raw === localStorage.getItem(key)) localStorage.removeItem(key);
            } catch (_) { /* Browser storage is optional. */ }
            return null;
        }
        function clearRecovery() {
            try {
                if (owned && localStorage.getItem(key) === owned) localStorage.removeItem(key);
            } catch (_) { /* Browser storage is optional. */ }
            owned = null;
            last = '';
        }
        function forget() {
            try {
                if (offered && localStorage.getItem(key) === offered) localStorage.removeItem(key);
                else tell($t('The local copy changed in another tab. The newer draft was kept.'));
            } catch (_) {
                throw new Error($t('Could not remove the copy. Check browser storage permissions.'));
            }
            dialog.close();
            home();
        }
        function autosave(modified = dirty(), serialized) {
            if (!state.doc || state.inline) return;
            if (!modified) return clearRecovery();
            try {
                const doc = serialized ?? JSON.stringify(state.doc);
                if (doc === pristine) return clearRecovery();
                if (doc === last) return;
                const raw = JSON.stringify({time: Date.now(), doc: state.doc});
                localStorage.setItem(key, raw);
                owned = raw;
                last = doc;
            } catch (_) {
                const notice = root.querySelector('[data-state]');
                if (notice) notice.textContent = $t('Unsaved · local recovery unavailable');
            }
        }
        function homeBar() {
            const can = state.can;
            return bar([recovery() && btn('resume','Recover local draft','ke-primary'), btn('coverage','Coverage'),
                btn('library','Asset library'), can.delivery && btn('delivery','Delivery & analytics'),
                nav.tools('home', 'More tools', [
                    ['Import', [btn('import','Import JSON'), can.transfer && can.upload && btn('zip','Import ZIP'),
                        can.migrate && btn('migration','Migrate templates')]],
                    ['Store setup', [can.library && btn('brand-wizard','Set up brand'),
                        can.upload && btn('file-matrix','Attachment matrix'), can.test && btn('domain-check','Sender DNS')]],
                    ['Manage', [can.delete && btn('trash','Trash'), btn('help','Shortcuts & tips')]]
                ])]);
        }
        function editorBar() {
            const can = state.can;
            return bar([btn('library','Library'), btn('health','Health check'),
                can.team && btn('team-board','Team'), btn('workflow','Review & schedule'),
                nav.tools('editor','More tools', [
                    ['Content', [can.assistance && !state.event.fragment && btn('writing','AI design & writing'),
                        can.library && btn('library-pin','Save block'), btn('translate','Translate'),
                        !state.event.fragment && btn('source-edit','HTML source','ke-advanced')]],
                    ['Personalization', [btn('dynamic-variables','Variables'), can.dynamic && btn('dynamic-settings','Variables & carriers'),
                        btn('dynamic-simulate','Simulate')]],
                    ['Testing', [btn('dual','Compare screens'), btn('regression','Baseline'),
                        btn('pixel-diff','Pixel comparison','ke-advanced')]],
                    ['Help', [btn('help','Shortcuts & tips')]]
                ])]);
        }
        function saved() {
            if (!state.doc?.id || dirty()) throw new Error($t('Save the current draft first.'));
            return selection(state.doc);
        }
        async function reopen(id) {
            const record = await api('load', {id});
            dialog.close();
            edit(record.document, record.history);
        }
        async function resume() {
            const value = recovery();
            if (!value) return home();
            offered = value.raw;
            modal('Recover last local draft', `<p>${e(value.doc.name)} · ${e(new Date(value.time).toLocaleString())}</p>
                <p>${t('Recovery opens an independent copy. If another editor saved changes, compare them before publishing.')}</p>
                ${btn('forget','Forget local copy','ke-quiet')}`, 'Recover as copy', async () => {
                const {name, source, store_id, scope, design, mail} = await api('validate', {document: value.doc});
                dialog.close();
                edit({name, source, store_id, scope, design, mail}, [], '', {restored: value.raw});
            });
        }
        async function quick(id) {
            const {document:doc} = await api('load', {id:+id});
            const data = await api('preview', {document:doc});
            modal('Quick preview', `<p>${e(data.subject)}</p>${frame(doc.name)}`, 'Edit design', () => reopen(+id));
            canvas.show(get('iframe'), data.html);
        }
        async function trash() {
            const rows = await api('trash');
            modal('Deleted drafts', rows.map(row => `<div class="ke-line ke-revision"><span>${e(row.name)} · v${row.version}</span>
                ${btn('recover','Recover','',row.id)}</div>`).join('') || t('Trash is empty.'));
            dialog.recovery = rows;
        }
        async function recover(id) {
            const item = dialog.recovery.find(row => row.id === +id);
            state.list = (await api('recover', {items:[selection(item)]})).list;
            dialog.close(); home(); tell($t('Draft and history restored.'));
        }
        async function coverage() {
            const store = +(get('[data-report-store]')?.value || state.filter || stores[0].id);
            const data = await api('coverage', {store_id:store});
            modal('Template coverage', `<div class="ke-actions"><select aria-label="${t('Store view')}" data-report-store>${storeOptions(store)}</select>
                ${btn('coverage','Inspect store','ke-primary')}</div>
                <p>${['Branded','Native','Custom'].map(type => `${t(type)} ${data.filter(row => row.kind === type).length}`).join(' · ')}</p>
                ${data.map(row => `<div class="ke-line ke-revision"><div><strong>${e(row.label)}</strong>
                    <small>${t(row.kind)} · ${e(row.active)} · ${row.pending} ${t('pending')}</small>
                    <small class="ke-attention">${e(row.issues.join(' '))}</small></div>
                    <div class="ke-actions">${row.drafts.map(r => btn('quick',r.name,'',r.id)).join('')}</div></div>`).join('')}`);
            dialog.classList.add('ke-wide');
        }
        function workflow() {
            saved();
            const doc = state.doc;
            const can = state.can;
            const scheduled = doc.workflow === 'scheduled';
            modal('Review and publication', `<p><strong>${e(doc.name)} · v${doc.version}</strong> · ${e(workflowLabel(doc) || doc.workflow)}</p>
                ${doc.reviewer ? `<p>${t('Reviewer')} #${doc.reviewer}</p>` : ''}
                <p>${t('Submitting enables independent approval for this design. Every new revision needs fresh approval. Saving cancels scheduled publication.')}</p>
                <div class="ke-actions">${['draft','failed'].includes(doc.workflow) ? btn('transition','Submit for review','ke-primary','review') : ''}
                ${can.approve && doc.workflow === 'review' ? btn('transition','Approve','ke-primary','approve') + btn('transition','Return to draft','','reject') : ''}
                ${can.schedule && can.publish && scheduled ? btn('transition','Cancel schedule','','cancel') : ''}</div>
                ${can.schedule && can.publish && doc.workflow === 'approved' ?
                    ui.field('Publish at','when','','datetime-local','step="60"') +
                    ui.select('Time zone', 'clock', {local:nav.zone, utc:'UTC'}, 'local') + '<small role="status" data-when></small>' + (doc.assigned ? '' : ui.check('Assign on publication','assign',false)) +
                    btn('transition','Schedule publication','ke-primary','schedule') : ''}
                <p>${t('To roll back, open an earlier revision in History, save it and publish the reviewed result.')}</p>`);
            const when = get('[data-field=when]');
            if (when) {
                const clock = get('[data-field=clock]');
                const confirmTime = () => {
                    let hint = '';
                    if (when.value) {
                        try {
                            const at = nav.schedule(when.value, clock.value === 'utc');
                            hint = nav.stamp(at) + ' ' + nav.zone + ' · ' + at + ' UTC';
                        } catch (error) { hint = error.message; }
                    }
                    get('[data-when]').textContent = hint;
                };
                when.oninput = clock.onchange = confirmTime;
            }
        }
        async function transition(action) {
            const item = saved();
            if (action === 'schedule') {
                item.at = nav.schedule(get('[data-field="when"]').value, get('[data-field=clock]').value === 'utc');
                item.assign = !!get('[data-field="assign"]')?.checked;
            }
            const result = await api(action, {items:[item]});
            state.list = result.list;
            await reopen(item.id);
            tell($t('Workflow updated.'));
        }
        async function dual() {
            const preview = await api('preview', {document:state.doc,conditions:state.conditions || {}});
            modal('Compare screens', `<div class="ke-screens">${frame($t('Desktop'))}${frame($t('Mobile · 375 px'))}</div>
                <small>${t('Synthetic content only. Both previews show the same message.')}</small>`);
            dialog.classList.add('ke-wide');
            for (const element of all('iframe')) canvas.show(element, preview.html);
        }
        function spamRisk(spam) {
            if (!spam) return '';
            const levels = {low: 'Low', moderate: 'Moderate', high: 'High'};
            return `<h3>${t('Spam risk')} · ${t(levels[spam.level])} · ${e(spam.score)}/100</h3>
                <p>${t('Local content estimate for this sample. Actual delivery also depends on your sender reputation and the receiving mail system.')}</p>
                ${spam.signals.length ? `<details><summary>${t('Score breakdown')}</summary><ul>${spam.signals.map(signal =>
                    `<li><strong>+${e(signal.points)}</strong> ${e(signal.message)} ${e(signal.tip)}</li>`).join('')}</ul></details>`
                    : `<p>${t('No spam risk signals found in this sample.')}</p>`}`;
        }
        async function health(remote = false) {
            const data = await api('health',{document:state.doc, remote: remote === true});
            modal('Email health check', `<p>${t('Rendered HTML')} ${(data.bytes / 1024).toFixed(1)} KB · ${t('Static files')} ${(data.files / 1048576).toFixed(2)} MB</p>
                ${spamRisk(data.spam_risk)}
                ${data.issues.map(issue => `<div class="ke-line ke-revision"><span>${e(issue.message)}</span>
                    ${issue.path !== '' ? btn('locate','Go to block','',issue.path) : ''}</div>`).join('') || (data.spam_risk?.signals.length ? '' : t('No other issues found in this sample.'))}
                <div class="ke-actions">${btn('proof','Dark simulation','','dark')}${btn('proof','Images off','','off')}</div>
                ${Object.keys(data.checks).length ? `<h3>${t('Public URLs')}</h3>
                ${Object.entries(data.checks).map(([url,status]) => `<p class="ke-wrap">${e(url)} · ${status ? 'HTTP ' + status : t('Unverified')}</p>`).join('')}
                <small>${t('Contact up to ten public HTTPS destinations with a HEAD request. Queries and redirects are skipped.')}</small>
                ${btn('probe','Check public URLs')}` : ''}`);
        }
        async function proof(mode) {
            const preview = await api('preview',{document:state.doc});
            modal(mode === 'off' ? 'Images off' : 'Dark simulation', frame(preview.subject));
            const view = get('iframe');
            if (mode === 'dark') view.addEventListener('load', () => {
                const doc = view.contentDocument;
                doc.body.classList.add('kk-dark-sim');
                const style = doc.createElement('style');
                style.textContent = 'body{filter:invert(1) hue-rotate(180deg);background:#fff}img{filter:invert(1) hue-rotate(180deg)}.kk-image-light{display:none!important}.kk-image-dark{display:block!important;max-height:none!important}';
                doc.head.appendChild(style);
            }, {once:true});
            canvas.show(view,preview.html,null,mode === 'off');
        }
        async function regression(operation = 'compare') {
            const data = await api(operation || 'compare', saved());
            const {before, current} = data;
            const proof = item => frame(`v${item.version} · ${item.saved_at} UTC · ${item.subject}`);
            modal('Rendering baseline', `<p>${t(!before ? 'Capture a reference before changing the store, theme or extensions.' :
                data.changed ? 'Rendered content changed.' : 'Rendered HTML and subject match.')}</p>
                <p data-diff></p><div class="ke-screens ke-equal">${before ? proof(before) : ''}${proof(current)}</div>`,
                before ? 'Replace baseline' : 'Capture baseline', async () => {
                    await api('baseline', saved());
                    dialog.close(); tell($t('Reference render saved.'));
                });
            dialog.classList.add('ke-wide');
            const frames = all('iframe');
            await Promise.all(frames.map((element,index) => new Promise(resolve => {
                element.addEventListener('load',resolve,{once:true});
                canvas.show(element, index === 0 && before ? before.html : current.html);
            })));
            if (!before || !get('[data-diff]')) return;
            const rows = frames.map(view => Array.from(view.contentDocument.querySelectorAll('.kk-email tr')));
            const signature = el => {
                if (!el) return '';
                const style = el.ownerDocument.defaultView.getComputedStyle(el.firstElementChild || el);
                return [el.textContent.trim(),el.offsetWidth,el.offsetHeight,style.color,style.backgroundColor,style.fontSize,
                    ...Array.from(el.querySelectorAll('img')).map(img=>img.getAttribute('src'))].join('|');
            };
            let count = 0;
            for (let i=0; i<Math.max(rows[0].length,rows[1].length); i++) {
                if (signature(rows[0][i]) !== signature(rows[1][i])) {
                    count++;
                    rows.forEach(side => { if (side[i]) side[i].style.outline = '2px solid #d87c37'; });
                }
            }
            get('[data-diff]').textContent = `${$t('Changed table rows')} · ${count}`;
        }
        function translate() {
            saved();
            const options = stores.filter(store => store.id !== state.doc.store_id);
            modal('Translation Center', `<p>${t('Select destination stores. Each destination receives the source structure. Existing compatible text and delivery settings are retained.')}</p>` +
                options.map(store => `<div class="ke-line ke-revision"><label class="ke-check"><input type="checkbox" data-locale="${store.id}">
                    ${e(store.name)} · ${e(store.locale)}</label><select data-dest="${store.id}" aria-label="${t('Destination design')}">
                    ${option(0,$t('New translation'),0)}${state.list.filter(row=> row.store_id === store.id && row.scope === 'stores' &&
                        row.source === state.doc.source).map(row=>option(row.id,row.name,0)).join('')}</select></div>`).join(''),
                'Review translations', async () => {
                    const targets = all('[data-locale]:checked').map(node => {
                        const store_id = +node.dataset.locale;
                        const id = +get(`[data-dest="${store_id}"]`).value;
                        return {id, store_id, version: state.list.find(row=>row.id === id)?.version};
                    });
                    const data = await api('translate',{...saved(),targets});
                    modal('Translate side by side', `<p>${t('Highlighted text matches the source. Keep all placeholders. Saving creates draft revisions and replaces the destination layout.')}</p>
                        ${state.can.assistance ? ui.check('Allow sending untranslated text to the configured model','consent',false):''}
                        ${state.doc.design.html_source ? '<p>'+t('Full HTML source is copied unchanged. Review it in the target design.')+'</p>' : ''}
                        ${data.map((group,index)=>`<h3>${e(storeFor(group.store_id).name)} · ${t(group.existing ? 'Update draft' : 'New draft')}</h3>
                            ${state.can.assistance ? btn('auto-translate','Translate pending text','',index):''}
                            ${group.structure && group.existing ? `<p class="ke-attention">${t('The destination layout will change. Review unmatched text carefully.')}</p>` : ''}
                            ${Object.entries(group.rows).map(([key,row])=>`<label class="ke-translation ${row.pending ? 'ke-untranslated' : ''}">
                            <span><small>${e(key)}</small>${e(row.source)}</span>
                            <textarea rows="2" data-to="${index}" data-text="${e(key)}">${e(row.value)}</textarea></label>`).join('')}`).join('')}`,
                    'Save translated drafts', async () => {
                        targets.forEach((target,i)=> { target.values = Object.fromEntries(all(`[data-to="${i}"]`).map(node=>[node.dataset.text,node.value])); });
                        const result = await api('translate_save',{...saved(),targets});
                        state.list = result.list;
                        dialog.close(); tell($t('Translation drafts saved.'));
                    });
                    dialog.classList.add('ke-wide');
                    all('[data-act=auto-translate]').forEach(button=>button.onclick=event=>{
                        event.stopPropagation();
                        const index=+button.dataset.value;
                        run(()=>extras.auto(data[index],index));
                    });
                    all('[data-to]').forEach(node => node.addEventListener('input', () => {
                        node.parentNode.classList.toggle('ke-untranslated', node.value === data[+node.dataset.to].rows[node.dataset.text].source);
                    }));
                });
        }
        function help() {
            modal('Editing shortcuts', `<p>${t('Select a block, then right-click the layer or the preview to see its actions. Drag to a column or use the controls above the block list.')}</p>
                <p>${t('On the designs page, press / to search. Press Enter to include the saved email text. In More tools, search for an action and use the arrow keys to reach it.')}</p>
                <ul>${[['Ctrl / ⌘ S','Save'],['Ctrl / ⌘ Z','Undo'],['Ctrl / ⌘ ⇧ Z','Redo'],['Ctrl / ⌘ D','Duplicate'],
                    ['Ctrl / ⌘ C + V','Copy and paste a block between designs in this tab'],['Ctrl / ⌘ ↑ ↓','Move block'],['Delete','Remove block'],['Esc','Close or exit expanded mode']]
                    .map(([key,label])=>`<li><kbd>${key}</kbd> · ${t(label)}</li>`).join('')}</ul>
                <p>${t('Applied edits are kept in this browser for seven days as one recovery copy per administrator. Save a draft for shared history. Real sales previews are excluded.')}</p>`);
        }
        return {homeBar,editorBar,spamRisk,workflowLabel,beginRecovery,autosave,clearRecovery,actions:{
            ...extras.actions,coverage,help,resume,trash,recover,workflow,transition,dual,health,probe:()=>health(true),proof,quick,translate,
            regression:()=>regression('compare'), forget,
            locate:path=>{dialog.close();click('pick',path);}
        }};
    };
});

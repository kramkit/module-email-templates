define(["./tools","./pixels","./team","mage/translate"], function(ui,pixels,collaborate,$t) {
    'use strict';
    const {escape:e,button:btn,option,t,field,check,clone} = ui;
    return function(context) {
        const {state,root,api,modal,dialog,storeOptions,storeFor,selection,remember,refresh,tell,home,run,admin,canvas} = context;
        const get = selector => dialog.querySelector(selector);
        const all = selector => Array.from(dialog.querySelectorAll(selector));
        const team = collaborate(context);
        const consent = label => check(label,'consent',false);
        function test() {
            const key = 'kk.sample.'+admin;
            let recipient = '';
            try { recipient = sessionStorage.getItem(key) || ''; } catch (_) { /* Optional. */ }
            modal('Send a sample',`<p>${t('The example contains fictional data. Original attachments and customer records are excluded.')}</p>
                ${field('Recipient','recipient',recipient,'email','required')}
                ${check('Remember address for this session','remember',!!recipient)}
                <label class="ke-field">${t('Synthetic PDF')}<select data-pdf>
                ${[['','None'],['invoice','Sample invoice'],['shipment','Sample packing slip'],['creditmemo','Sample credit memo']]
                    .map(([value,label])=>option(value,$t(label),'')).join('')}</select></label>`,'Send sample',async () => {
                const email = get('[data-field=recipient]').value;
                const keep = get('[data-field=remember]').checked;
                await api('test',{email,document:state.doc,sample_pdf:get('[data-pdf]').value});
                try { keep ? sessionStorage.setItem(key,email) : sessionStorage.removeItem(key); } catch (_) { /* Optional. */ }
                dialog.close(); tell($t('Sample submitted to the mail transport.'));
            });
        }
        function domain() {
            modal('Sender DNS',`<p>${t('Inspect published TXT records for the general sender domain. Enter the DKIM selector from your sending provider. Actual authentication also depends on the message and sender.')}</p>
                <label class="ke-field">${t('Store view')}<select data-store>${storeOptions(state.filter || state.stores[0].id)}</select></label>
                ${field('DKIM selector','selector','default')}<div data-records aria-live="polite"></div>`,'Check DNS', async () => {
                const rows = await api('domain_check',{selector:get('[data-field=selector]').value,store_id:+get('[data-store]').value});
                get('[data-records]').innerHTML = rows.map(r=>`<div class="ke-op-item"><strong>${e(r.type)}</strong>
                    <div>${e(r.result)}</div><small>${e(r.name)}</small></div>`).join('');
            });
        }
        async function matrix() {
            const docs = state.list.filter(doc=>doc.workflow !== 'scheduled' && !state.events[doc.source]?.fragment);
            if (docs.length < 2) throw new Error($t('Save a source and at least one other eligible design first.'));
            const source = () => docs.find(doc=>doc.id === +get('[data-source]').value);
            const picked = () => all('[data-destination]:checked').map(node=>selection(docs.find(d=>d.id===+node.dataset.destination)));
            const review = async () => {
                const data = {source:selection(source()),targets:picked(),mode:get('[data-file-mode]').value,
                    files:all('[data-from-file]:checked').map(node=>+node.dataset.fromFile)};
                const plan = await api('matrix_plan',data);
                const files = values => values.length ? values.map(e).join(', ') : t('None');
                modal('Review attachment changes',`<p>${t('Only changed drafts receive a revision. Approval will reset. Live email stays unchanged until publication.')}</p>`+
                    plan.map(change=>`<div class="ke-op-item"><strong>${e(change.name)}</strong> · ${change.changed?t('Changed'):t('Unchanged')}
                        <div>${t('Before')} · ${files(change.before)}</div><div>${t('After')} · ${files(change.after)}</div></div>`).join(''),
                    'Update drafts',async () => {
                        const result = await api('matrix_apply',data);
                        state.list=result.list;
                        dialog.close(); home(); tell(`${result.ids.length} ${$t('drafts updated')}`);
                    });
            };
            modal('Attachment matrix',`<label class="ke-field">${t('Copy rules from')}<select data-source>${docs.map(d=>
                option(d.id,`${d.name} · ${storeFor(d.store_id)?.name} · v${d.version}`,docs[0].id)).join('')}</select></label>
                <div data-rules></div><label class="ke-field">${t('Action')}<select data-file-mode>
                ${[['add','Add missing files'],['merge','Add or update matching rules'],['remove','Remove matching files'],
                    ['replace','Replace entire lists']].map(([value,label])=>option(value,$t(label),'add')).join('')}</select></label>
                <small>${t('Matches shared IDs, file contents or the automatic PDF for the same document type. Replace removes all other rules.')}</small>
                <h3>${t('Destinations')}</h3><input type="search" data-find aria-label="${t('Find a destination')}" placeholder="${t('Search names, stores or events')}">
                <div data-targets></div>`,'Review changes',review);
            const load = async () => {
                const doc = source();
                const {document:current} = await api('load',{id:doc.id});
                if (current.version !== doc.version) throw new Error($t('Refresh the design library and try again.'));
                if (!get('[data-targets]') || doc.id!==source().id) return;
                get('[data-rules]').innerHTML = (current.mail.attachments || []).map((r,i)=>
                    `<label class="ke-check"><input type="checkbox" data-from-file="${i}">${e(r.filename)} · ${e(r.name)}
                    ${!r.enabled?t('Disabled'):''} ${e((r.skus||[]).join(', '))} ${e(r.min_total)}</label>`).join('') || t('No files on this draft.');
                get('[data-targets]').innerHTML = docs.filter(d=>d.id!==doc.id).map(d=>`<label class="ke-check">
                    <input type="checkbox" data-destination="${+d.id}">${e(d.name)} · ${e(storeFor(d.store_id)?.name)} · ${e(state.events[d.source]?.label)}</label>`).join('');
                get('[data-find]').value='';
            };
            get('[data-source]').onchange=()=>run(load);
            get('[data-find]').oninput=event=>all('[data-destination]').forEach(node=>{
                node.parentElement.hidden=!node.parentElement.textContent.toLowerCase().includes(event.target.value.trim().toLowerCase());
            });
            await load();
        }
        function writing(previous = '') {
            const locale = storeFor(state.doc.store_id).locale;
            const canUpload = state.can.upload;
            modal('Writing and design assistant', `
                ${ui.select('Create','ai-mode',{template:'Complete email',copy:'Text and colors'},'template')}
                ${field('Describe the email','brief',previous,'area',
                    `maxlength="1200" placeholder="${t('Example: A calm, minimal welcome in navy and white with a short thank you.')}"`)}
                ${canUpload ? `<label class="ke-field" data-reference><span>${t('Reference screenshot (optional)')}</span>
                    <input type="file" data-ai-image accept="image/png,image/jpeg,image/webp">
                    <small>${t('PNG, JPEG or WebP up to 5 MB. Use an image-capable model. Remove personal data first.')}</small></label>` : ''}
                ${state.assistanceProvider ? `<strong>${e(state.assistanceProvider)}</strong>` : ''}
                <p data-ai-share></p>
                ${consent('Share these inputs with the configured model for this request')}`,'Generate email', async () => {
                const complete = mode.value === 'template';
                const brief = description.value.trim();
                const file = complete && get('[data-ai-image]')?.files[0] || null;
                if (!brief && !file) {
                    description.focus();
                    throw new Error($t(complete && canUpload ? 'Describe your email or choose a screenshot.' : 'Describe your email first.'));
                }
                if (file && (file.size > 5242880 || !file.size || !['image/png','image/jpeg','image/webp'].includes(file.type))) {
                    throw new Error($t('Choose a PNG, JPEG or WebP screenshot up to 5 MB.'));
                }
                if (!permission.checked) throw new Error($t('Confirm what you want to share before generating.'));
                permission.checked = false;
                accept.textContent = $t('Generating…');
                try {
                    if (complete) {
                        const result = await api('assistance_template',{brief,document:state.doc,consent:true,screenshot:!!file},file);
                        reviewDesign(result, brief);
                    } else {
                        reviewCopy(await api('assistance_design',{brief,locale,consent:true}));
                    }
                } finally {
                    if (accept.isConnected) explain();
                }
            });
            const mode = get('[data-field=ai-mode]');
            const description = get('[data-field=brief]');
            const permission = get('[data-field=consent]');
            const accept = get('[data-act=accept]');
            const image = get('[data-ai-image]');
            function explain() {
                const complete = mode.value === 'template';
                if (image) {
                    get('[data-reference]').hidden = !complete;
                    if (!complete) image.value = '';
                }
                permission.checked = false;
                accept.textContent = $t(complete ? 'Generate email' : 'Generate suggestion');
                get('[data-ai-share]').textContent = $t(!complete
                    ? 'The model receives your description and store language. Leave out personal data and private links.'
                    : image?.files.length
                        ? 'The model receives this screenshot, your description, the event name and store language. Check the image for private details.'
                        : 'The model receives your description, the event name and store language. Leave out personal data and private links.');
            }
            mode.onchange = explain;
            if (image) image.onchange = explain;
            description.oninput = () => { permission.checked = false; };
            explain();
        }
        function reviewDesign({design,preview}, brief) {
            modal('Review generated email',`<strong>${e(preview.subject)}</strong>
                <p>${e(design.preheader)}</p>
                <p>${t('Applying replaces the layout, copy, theme and any custom HTML in this draft. Event details and attachments stay in place. You can undo this change.')}</p>
                ${state.doc.design.brand_id || state.doc.design.style_id ?
                    `<p class="ke-attention">${t('The new layout unlinks the Brand Kit and global style. You can apply them again from the library.')}</p>` : ''}
                ${(preview.warnings || []).map(w => `<p class="ke-attention">${e(w)}</p>`).join('')}
                <iframe class="ke-proof" data-ai-preview title="${t('Generated email preview')}" sandbox="allow-same-origin" referrerpolicy="no-referrer"></iframe>`,
                'Apply to draft', () => {
                    remember();
                    state.doc.design = design;
                    Object.assign(state,{index:0,tab:'block',conditions:null,entity:0});
                    dialog.close();
                    refresh();
                    tell($t('Applied to this draft. Review the blocks before saving.'));
                });
            dialog.classList.add('ke-wide');
            const revise = document.createElement('button');
            revise.type = 'button';
            revise.className = 'ke-btn';
            revise.textContent = $t('Edit description');
            revise.onclick = () => writing(brief);
            get('[data-act=accept]').before(revise);
            canvas.show(get('[data-ai-preview]'),preview.html);
        }
        function reviewCopy(result) {
                modal('Review suggestion',`<div class="ke-ai-demo" style="background:${e(result.surface)};color:${e(result.ink)};text-align:${e(result.alignment)}">
                    <strong style="color:${e(result.accent)}">${e(result.heading)}</strong><p>${e(result.paragraph)}</p></div>
                    <p>${e(result.subject)} · ${e(result.preheader)}</p>
                    ${check('Replace subject and inbox preview','subject',true)}
                    ${check('Insert heading and paragraph before event details','copy',true)}
                    ${check('Apply suggested theme colors','colors',true)}
                    <small>${t('Review the result in the draft. Existing event content stays in place.')}</small>`,'Apply to draft',async () => {
                    const doc=clone(state.doc), design=doc.design;
                    if (get('[data-field=subject]').checked) Object.assign(design,{subject:result.subject,preheader:result.preheader});
                    if (get('[data-field=copy]').checked) {
                        const at=design.blocks.findIndex(b=>b.type==='native');
                        design.blocks.splice(at<0?design.blocks.length:at,0,ui.block('heading',{text:result.heading,align:result.alignment}),
                            ui.block('text',{text:result.paragraph,align:result.alignment}));
                    }
                    if (get('[data-field=colors]').checked) Object.assign(design.theme,{accent:result.accent,ink:result.ink,surface:result.surface});
                    const checked=await api('validate',{document:doc});
                    remember(); state.doc.design=checked.design; dialog.close(); refresh();
                });
        }
        async function auto(group,index) {
            if (!get('[data-field=consent]')?.checked) throw new Error($t('Confirm sharing the selected text with the configured model.'));
            const locale=storeFor(group.store_id).locale;
            const pending=all(`[data-to="${index}"]`).filter(node=>{
                const item=group.rows[node.dataset.text];
                return item.pending && item.source===node.value && item.source.replace(/\[\[[^\]]+\]\]/g,'').trim();
            });
            for (let i=0;i<pending.length;i+=15) {
                const chunk=pending.slice(i,i+15);
                const translated=await api('assistance_translate',{locale,consent:true,fields:chunk.map(node=>node.value)});
                chunk.forEach((node,j)=>{node.value=translated[j]; node.dispatchEvent(new Event('input'));});
            }
            tell(`${pending.length} ${$t('fields suggested. Review before saving.')}`);
        }
        return {auto, actions:{'test-sample':test,'file-matrix':matrix,'domain-check':domain,'team-board':team,
            'pixel-diff':()=>pixels(context),'writing':()=>writing()}};
    };
});

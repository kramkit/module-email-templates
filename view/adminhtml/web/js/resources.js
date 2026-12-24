define(["./tools","mage/translate"], function(ui,$t) {
    'use strict';
    const {escape:e,button:btn,t,field,clone,option} = ui;
    const kinds = {brand:'Brand Kit',block:'Shared block',image:'Image',attachment:'Attachment',style:'Global style'};
    const accept = {image:'image/png,image/jpeg,image/webp',attachment:'.pdf,.txt,.csv,.png,.jpg,.jpeg'};
    return function({state,api,modal,dialog,block,insert,remember,refresh,tell,edit,home,dirty,canvas,stores,events,storeOptions,run}) {
        const get = selector => dialog.querySelector(selector);
        const value = name => get(`[data-field="${name}"]`)?.value || '';
        const fileInput = (kind,name) => `<label class="ke-field"><span>${t(kinds[kind])}</span><input type="file" data-file="${name}" accept="${accept[kind]}"></label>`;
        const lookup = id => entries.find(row => row.id === +id);
        let entries = [];
        const base = () => ({source:state.doc?.source || Object.keys(events)[0], store_id:state.doc?.store_id || stores[0].id});
        const fields = (item, fallback) => `<div class="ke-pair">${field('Name','name',item?.name || fallback,'text','maxlength="110"')}
            ${field('Category','category',item?.category || '','text','maxlength="64"')}</div>`;
        const linkInfo = item => !item?.links?.length ? '' : `<div class="ke-attention">${t('New revisions will be created for these linked drafts. Check each before publishing.')}
            ${item.links.map(row=>`<div>${e(row.name)} · v${row.version}</div>`).join('')}</div>`;
        function canChange(item) {
            if (dirty() && item?.links?.some(link=>link.id === state.doc.id)) throw new Error($t('Save the linked draft before editing this resource.'));
        }
        async function applied(result) {
            state.list = result.list;
            dialog.close();
            if (state.doc && result.changed.includes(state.doc.id)) {
                const record = await api('load',{id:state.doc.id});
                edit(record.document,record.history);
            } else if (!state.doc) home();
            tell(`${$t('Saved to library')} · ${result.changed.length} ${$t('drafts refreshed')}`);
        }
        async function save(kind,item,data,extra={}) {
            canChange(item);
            return api('library_save',{...base(),id:item?.id,version:item?.version,links:item?.links,kind,
                name:value('name'),category:value('category'),data,...extra});
        }
        async function library() {
            entries = await api('library_list');
            modal('Asset library',`<div class="ke-actions"><input type="search" data-asset-search placeholder="${t('Find a name or category')}" aria-label="${t('Search library')}">
                <select data-asset-kind aria-label="${t('Type')}">${option('',$t('All types'),'')}${Object.entries(kinds).map(([k,v])=>option(k,$t(v),'')).join('')}</select>
                <select data-asset-use aria-label="${t('Usage')}">${option('',$t('All usage'),'')}${option('unused',$t('Unused'),'')}${option('duplicate',$t('Duplicates'),'')}</select></div>
                <div class="ke-actions">${state.can.library ? btn('brand-wizard','New Brand Kit') + btn('style-new','New global style') +
                    (state.doc ? btn('library-pin','Save current block') : '') + (state.can.upload ? btn('asset-new','Add image','','image') + btn('asset-new','Add attachment','','attachment') : '') : ''}</div>
                <small>${t('Linked resources receive updates as draft revisions. Insert a copy for independent editing.')}</small><div data-asset-list></div>`);
            dialog.classList.add('ke-wide');
            const render = () => {
                const term = get('[data-asset-search]').value.toLowerCase(), kind = get('[data-asset-kind]').value, usage = get('[data-asset-use]').value;
                const visible = entries.filter(row => (!kind || row.kind === kind) && (!usage || (usage === 'unused' ? !row.links.length : row.duplicates.length))
                    && `${row.name} ${row.category}`.toLowerCase().includes(term));
                get('[data-asset-list]').innerHTML = visible.map(row => `<div class="ke-line ke-revision"><div class="ke-wrap">
                    <strong>${e(row.name)}</strong> · ${t(kinds[row.kind])} · v${row.version}
                    <small>${e(row.category)} · ${row.links.length} ${t('linked drafts')} ${row.duplicates.length ? ` · ${t('Duplicates')} #${row.duplicates.join(', #')}` : ''}</small>
                    ${row.links.length ? `<small>${row.links.map(link=>e(link.name)).join(' · ')}</small>` : ''}</div>
                    <div class="ke-actions">${state.doc ? btn('asset-use',row.kind === 'brand' ? 'Preview kit' : row.kind === 'style' ? 'Preview style' : 'Link','ke-primary',row.id) +
                    (!['brand','style'].includes(row.kind) ? btn('asset-copy','Insert copy','',row.id) : '') : ''}
                    ${state.can.library ? btn('asset-history','Versions','',row.id) + ((['brand','style'].includes(row.kind) || (row.kind === 'block' && state.doc) ||
                        (accept[row.kind] && state.can.upload)) ? btn('asset-edit',row.kind === 'brand' ? 'Edit kit' : row.kind === 'style' ? 'Edit style' : 'Replace','',row.id) : '') : ''}</div></div>`).join('')
                    || `<p>${t('No matching assets. Save a block or upload a file to begin.')}</p>`;
            };
            get('[data-asset-search]').oninput = get('[data-asset-kind]').onchange = get('[data-asset-use]').onchange = render;
            render();
        }
        async function use(id,link=true) {
            const item = lookup(id), data = clone(item.data);
            if (item.kind === 'brand' || item.kind === 'style') {
                const {document:doc} = await api('library_apply',{id:item.id,version:item.version,document:state.doc});
                const proof = await api('preview',{document:doc});
                const brand = item.kind === 'brand';
                modal(brand ? 'Preview linked Brand Kit' : 'Preview global style', `<p>${e(item.name)} · ${t(brand ?
                    'The kit replaces stock branding and adds the configured brand content.' :
                    'The style supplies the palette, typography, width, corners and CSS. Existing content and reading direction stay in place.')}</p>
                    <iframe class="ke-proof" title="${t('Brand preview')}" sandbox="allow-same-origin" referrerpolicy="no-referrer"></iframe>` +
                    (brand ? '' : ui.check('Link to future style updates', 'style-link', true)), 'Apply to draft', async () => {
                    if (!brand && !get('[data-field=style-link]').checked) {
                        delete doc.design.style_id;
                        delete doc.design.style_version;
                    }
                    remember(); state.doc.design = doc.design; dialog.close(); refresh();
                });
                canvas.show(get('iframe'),proof.html);
                return;
            }
            const prefix = item.kind === 'block' ? 'shared' : 'asset';
            const reference = link ? {[prefix+'_id']:item.id,[prefix+'_version']:item.version} : {};
            if (item.kind === 'attachment') {
                const doc = clone(state.doc);
                const normalized = await api('validate',{document:doc});
                normalized.mail.attachments.push({...data,...reference,type:'static',name:item.name.slice(0,80),enabled:true,skus:[],min_total:''});
                const clean = await api('validate',{document:normalized});
                remember(); state.doc.mail = clean.mail; state.tab = 'files'; dialog.close(); refresh();
            } else {
                const b = item.kind === 'image' ? ui.block('image',{...data,text:item.name}) : data;
                const candidate = clone(state.doc);
                candidate.design.blocks = [{...b,...reference}];
                await api('validate',{document:candidate});
                dialog.close(); insert({...b,...reference});
            }
        }
        function pin(item) {
            const selected = clone(block());
            if (selected.type === 'native') throw new Error($t('Select a content block. Event details stay in the design.'));
            canChange(item);
            modal(item ? 'Replace with selected block' : 'Save reusable block',fields(item,selected.text?.slice(0,65) || ui.events[selected.type][0]) +
                `<p>${t('Store the current selection, including its nested content.')}</p>` + linkInfo(item), 'Save block', async () => {
                const result = await save('block',item,selected);
                if (!item) {
                    remember();
                    Object.assign(block(), {shared_id:result.entry.id,shared_version:result.entry.version});
                    refresh();
                }
                await applied(result);
            });
        }
        async function upload(kind,name) {
            const file = get(`[data-file="${name}"]`)?.files[0];
            if (!file) return null;
            return api('upload',{kind},file);
        }
        function file(kind,item) {
            canChange(item);
            modal(item ? 'Replace file everywhere' : 'Add to library',fields(item,'') + fileInput(kind,'asset') + linkInfo(item),'Save file', async () => {
                const data = await upload(kind,'asset');
                if (!data) throw new Error($t('Select a file first.'));
                await applied(await save(kind,item,data));
            });
            get('input[type=file]').onchange = event => {
                if (!value('name')) get('[data-field=name]').value = event.target.files[0]?.name.slice(0,110) || '';
            };
        }
        function style(item = null) {
            canChange(item);
            const theme = item?.data.theme || state.doc?.design.theme || ui.theme('tide');
            const colors = {accent:'Accent', background:'Page', surface:'Card', ink:'Text', muted:'Secondary'};
            modal('Global style', fields(item,'Store typography') +
                `<div class="ke-brand-colors">${Object.entries(colors)
                    .map(([key,label]) => field(label,key,theme[key],'color')).join('')}</div>
                ${ui.select('Typeface','font',ui.fonts,theme.font)}
                ${ui.fontStack('font-stack',theme.font_stack)}
                <div class="ke-pair">${field('Width (px)','width',theme.width,'number','min="480" max="720"')}
                    ${field('Corner radius','radius',theme.radius,'number','min="0" max="32"')}</div>
                ${field('Custom CSS','css',theme.css,'area','maxlength="4096" class="ke-code"')}
                <small>${t('CSS supports the email block classes shown in Advanced theme settings.')}</small>` + linkInfo(item),
            'Save global style',async () => {
                const styleTheme = {...theme, font:value('font'), font_stack:value('font-stack'), css:value('css'),
                    width:+value('width'), radius:+value('radius')};
                for (const key of Object.keys(colors)) styleTheme[key] = value(key);
                const result = await save('style',item,{theme:styleTheme});
                await applied(result);
                if (!item && state.doc) { entries = [result.entry]; await use(result.entry.id); }
            });
        }
        function wizard(item = null,store = 0) {
            canChange(item);
            const current = item?.data[store] || item?.data[0];
            const theme = current?.theme || state.doc?.design.theme || ui.theme('tide');
            const slot = name => current?.blocks.find(b=>b.brand_slot === name);
            const uploads = state.can.upload ? `<div class="ke-pair">${fileInput('image','light')}${fileInput('image','dark')}</div>` : '';
            modal('Brand Kit setup',`${fields(item,'Store identity')}${item ? `<label class="ke-field">${t('Scope')}<select data-brand-store>
                ${option(0,$t('Default for all stores'),store)}${storeOptions(store)}</select></label>` : ''}
                ${store ? ui.check('Remove override and inherit default','inherit',false) : ''}
                <h3>1 · ${t('Identity')}</h3><div class="ke-pair">${field('Light logo','light',slot('logo')?.src || '@logo')}
                ${field('Dark logo (optional)','dark',slot('logo')?.dark_src || '')}</div>${uploads}
                ${field('Logo description','alt',slot('logo')?.text || 'Store logo')}
                <h3>2 · ${t('Colors and buttons')}</h3><div class="ke-brand-colors">${['accent','background','surface','ink','muted']
                    .map(key=>field(key,key,theme[key],'color')).join('')}</div>
                <div class="ke-pair">${ui.select('Typeface','font',ui.fonts,theme.font)}
                ${field('Corner radius','radius',theme.radius,'number','min="0" max="32"')}</div>
                ${ui.fontStack('font-stack',theme.font_stack)}
                <h3>3 · ${t('Linked content')}</h3>${field('Header','header',slot('header')?.text ?? '[[store.frontend_name]]')}
                ${field('Footer','footer',slot('footer')?.text ?? 'Thank you for shopping with us.','area')}${linkInfo(item)}`,
            'Save Brand Kit',async () => {
                const light = (await upload('image','light'))?.src || value('light');
                const dark = (await upload('image','dark'))?.src || value('dark');
                const blocks = [];
                if (light) blocks.push(ui.block('image',{brand_slot:'logo',src:light,dark_src:dark,text:value('alt')}));
                if (value('header')) blocks.push(ui.block('brand',{brand_slot:'header',text:value('header'),secondary:''}));
                if (value('footer')) blocks.push(ui.block('text',{brand_slot:'footer',text:value('footer'),align:'center',size:13}));
                const palette = {...theme,radius:+value('radius'),font:value('font'),font_stack:value('font-stack')};
                for (const key of ['accent','background','surface','ink','muted']) palette[key] = value(key);
                const result = await save('brand',item,{theme:palette,blocks},{store_id:store || base().store_id,override:!!store,inherit:!!get('[data-field=inherit]')?.checked});
                await applied(result);
                if (!item && state.doc) { entries = [result.entry]; await use(result.entry.id); }
            });
            if (item) get('[data-brand-store]').onchange = event=>wizard(item,+event.target.value);
        }
        async function history(id) {
            const item = lookup(id);
            const rows = await api('library_history',{id:item.id});
            modal('Resource history',linkInfo(item) + rows.map(row=>`<div class="ke-line ke-revision"><span>v${+row.version} · ${e(row.saved_at)} UTC · #${+row.author}</span>
                ${+row.version !== item.version ? btn('asset-restore','Restore as new version','',item.id+'.'+row.version) : t('Current')}</div>`).join(''));
        }
        async function restore(code) {
            const [id,revision] = code.split('.').map(Number);
            const item = lookup(id);
            canChange(item);
            await applied(await api('library_restore',{id,revision,version:item.version,links:item.links}));
        }
        return {actions:{library,'brand-wizard':()=>wizard(),'style-new':()=>style(),'library-pin':()=>pin(), 'asset-use':use, 'asset-copy':id=>use(id,false),
            'asset-history':history,'asset-restore':restore,'asset-new':kind=>file(kind),'asset-edit':id=>{
                const item = lookup(id);
                return item.kind === 'brand' ? wizard(item) : item.kind === 'style' ? style(item) : item.kind === 'block' ? pin(item) : file(item.kind,item);
            }}};
    };
});

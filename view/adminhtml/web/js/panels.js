define(["./tools","./sales","./attachments","./layout"], function (ui, sales, attachments, layout) {
    'use strict';

    const {events, t, escape: e, button: btn, field, select, check, swatches} = ui;
    const advanced = state => state.level !== 'basic';
    const hint = text => `<small>${t(text)}</small>`;
    const title = text => `<h3>${t(text)}</h3>`;
    const color = (label, key, value, reset = false) =>
        `<div class="ke-color"><label>${t(label)}<input type="color" data-field="${key}" value="${e(value || '#FFFFFF')}"></label>
         <input type="text" aria-label="${t(label)}" data-field="${key}" maxlength="7" placeholder="${t('Inherit')}" value="${e(value)}">
         ${reset ? btn('clear', '↺', 'ke-quiet', key, `title="${t('Use theme color')}"`) : ''}</div>`;

    function layers(state, blocks, prefix = '') {
        return blocks.map((block, index) => {
            const path = prefix + index;
            const [name, icon] = events[block.type];
            const label = block.type === 'columns' ? 'Column layout' : name;
            const caption = block.type === 'native' ? state.event.label : block.text || block.skus || '';
            const button = `<button draggable="true" type="button" class="ke-layer" data-act="pick" data-value="${path}"
                aria-pressed="${layout.same(path, state.index) && state.tab === 'block'}">
                <span class="ke-grip" aria-hidden="true">⠿</span><strong aria-hidden="true">${icon}</strong>
                <span>${t(label)}<small>${e(caption)}</small></span></button>`;
            const lanes = (block.columns || []).map((column, i) => `<div class="ke-lane">
                <small>${t('Column')} ${i + 1} · ${column.width}%</small>${layers(state, column.blocks, path + '.' + i + '.')}
                ${column.blocks.length ? '' : btn('column-add', 'Add paragraph', 'ke-quiet', path + '.' + i)}</div>`).join('');
            return button + lanes;
        }).join('');
    }

    function library(state, blocks) {
        const used = blocks.some(block => block.type === 'native');
        const groups = advanced(state) ? ['Content', 'Layout', 'Media', 'Orders', 'Customer care', 'Merchandising']
            : ['Content', 'Layout', 'Media'];
        const sectionUsed = new Set(layout.paths(blocks).map(path => layout.get(blocks, path)?.section).filter(Boolean));
        const salesKind = sales.sourceKind(state.doc.source);
        const available = type => {
            if (['sales_section', 'review', 'order-timeline'].includes(type)) return false;
            if (!advanced(state)) return ['heading', 'text', 'brand', 'button', 'image', 'divider', 'spacer', 'columns'].includes(type);
            const block = ui.block(type);
            if (state.event.fragment && ['native','products','coupon','timeline','review'].includes(block.type)) return false;
            if (!state.doc.source.startsWith('sales_email_') && (['timeline','review'].includes(block.type)
                || block.relation?.startsWith('order_'))) return false;
            if (type === 'tracking' && !state.doc.source.startsWith('sales_email_shipment_')) return false;
            if (block.type !== 'sales_section') return true;
            return used && !!salesKind && !(salesKind === 'shipment' && block.section === 'totals');
        };
        const disabled = type => (type === 'native' && (used || state.event.fragment))
            || sectionUsed.has(ui.block(type).section);
        return groups.map(group => `<details class="ke-library-group" data-category="${e(group)}" ${['Content', 'Layout'].includes(group) ? 'open' : ''}>
            <summary>${t(group)}</summary><div class="ke-tools">${Object.entries(events).filter(([type, details]) => details[5] === group && available(type))
                .map(([type, details]) => `<button type="button" data-act="add" data-value="${type}" draggable="true"
                    ${disabled(type) ? 'disabled' : ''}><strong aria-hidden="true">${details[1]}</strong>${t(details[0])}</button>`)
                .join('')}</div></details>`).join('');
    }

    function outline(state) {
        const blocks = state.doc.design.blocks;
        return `<div class="ke-line">${title('Layout')}<small>${layout.paths(blocks).length} / 60</small></div>
        <div class="ke-stack">${layers(state, blocks)}</div>
        <div class="ke-moves">${[['up', '↑', 'Move up'], ['down', '↓', 'Move down'], ['duplicate', '⧉', 'Duplicate block'],
            ['pin', '☆', 'Keep for reuse in this tab'], ['remove', '×', 'Remove block']].map(([key, icon, name]) =>
            btn(key, icon, '', '', `title="${t(name)}" aria-label="${t(name)}"`)).join('')}</div>
        ${title('Add a block')}${library(state, blocks)}
        ${state.pins.length ? title('Reusable blocks') + state.pins.map((b, i) =>
            `<div class="ke-line">${btn('reuse', b.text?.slice(0, 20) || events[b.type][0], 'ke-quiet', i)}
            ${btn('unpin', '×', 'ke-quiet', i)}</div>`).join('') : ''}
        ${hint('Drag a block onto the canvas or click to insert it after the selected block.')}`;
    }

    const columnWidth = ['Column 1 width (%)', 'Column 2 width (%)', 'Column 3 width (%)', 'Column 4 width (%)'];

    function blockPanel(state) {
        const b = layout.get(state.doc.design.blocks, state.index);
        if (!b) return '';
        const type = b.type, nested = !!b.columns;
        const textLabel = {image: 'Alternative text', products: 'Section heading', columns: 'First column',
            links: 'First link', button: 'Button label', brand: 'Brand name'};
        const secondaryLabel = {links: 'Account link label', columns: 'Second column', brand: 'Tagline', note: 'Additional line'};
        const sizeLabel = {image: 'Width (px)', divider: 'Line (px)', spacer: 'Height (px)'};
        const hasText = !nested && !['divider', 'spacer', 'native'].includes(type);
        let html = title(nested ? 'Column layout' : events[type][0]);
        if (hasText) {
            const editor = (key, label, kind) => b.rich && Object.hasOwn(b.rich, key)
                ? btn('edit-text', label + ' · Edit on canvas', 'ke-full', key)
                : field(label, 'block.' + key, b[key], kind);
            html += editor('text', textLabel[type] || 'Text', ['text', 'columns', 'note', 'heading'].includes(type) ? 'area' : 'text');
            if (secondaryLabel[type]) html += editor('secondary', secondaryLabel[type], type === 'columns' ? 'area' : 'text');
            if (!b.rich || !Object.hasOwn(b.rich, 'text')) html += tokens(state);
        }
        if (nested) {
            html += `<div class="ke-pair">${b.columns.map((column, index) =>
                field(columnWidth[index], 'block.columns.' + index + '.width', column.width, 'number',
                    'min="15" max="' + (100 - 15 * (b.columns.length - 1)) + '"')).join('')}</div>` +
                hint('Widths are percentages. Adjusting one width redistributes the others. Columns stack on narrow screens.');
        } else if (type === 'columns') {
            html += btn('upgrade-columns', 'Convert to a column layout', 'ke-full');
        }
        if (type === 'native') {
            html += `<p>${e(state.event.label)}</p>${hint('Magento fills in the recipient, links and event data at send time. Edit static phrases below. Leave a field blank to keep its translation.')}`;
            if (advanced(state)) html += sales.render(state.doc, b);
            html += `<div data-phrases>${phrases(state)}</div>${btn('reset-copy', 'Reset wording', 'ke-quiet')}`;
        }
        if (advanced(state)) {
            if (type === 'sales_section') {
                const list = state.doc.design.blocks;
                const taken = layout.paths(list).map(path => layout.get(list, path)).filter(other => other !== b && other.type === 'sales_section');
                html += sales.sectionPanel(state, b, taken.map(other => other.section));
            }
            html += sales.commercePanel(state, b);
        } else if (['sales_section','coupon','timeline','review','products'].includes(type)) {
            html += hint('Switch to Advanced to change the data for this block.');
        }
        if (type === 'image') {
            html += field('Image source', 'block.src', b.src) + hint('Use @logo, @media/path or an HTTPS image.');
            if (advanced(state)) html += field('Dark mode image', 'block.dark_src', b.dark_src || '');
            if (state.can.upload) html += btn('image', 'Upload image', 'ke-full') +
                (advanced(state) ? btn('qr', 'Generate QR code', 'ke-full') : '');
        }
        if (['button', 'image', 'links'].includes(type)) {
            html += field('Destination', 'block.url', b.url) + hint('Use @store, @account, @tracking, HTTPS, mailto or tel.');
        }
        if (hasText) {
            html += select('Alignment', 'block.align', {'': 'Automatic', left: 'Left', center: 'Center', right: 'Right'}, b.align);
        }
        if (!advanced(state) && !['image','divider','spacer'].includes(type)) return html;
        html += `<div class="ke-pair">${field(sizeLabel[type] || 'Font (px)', 'block.size', b.size, 'number', 'min="0" max="1200"')}
            ${field('Padding (px)', 'block.padding', b.padding, 'number', 'min="0" max="64"')}</div>`;
        if (!advanced(state)) return html;
        if (type !== 'spacer') html += color(type === 'divider' ? 'Line' : 'Text', 'block.color', b.color, true);
        html += color('Background', 'block.background', b.background, true);
        if (type !== 'native' && !state.event.fragment) {
            html += select('Show when populated', 'block.condition', {'': 'Always', ...state.event.tokens}, b.condition);
            html += btn('smart-conditions', b.rules ? 'Edit display rules…' : 'Set display rules…', 'ke-full');
        }
        return html;
    }

    function phrases(state) {
        const b = layout.get(state.doc.design.blocks, state.index);
        if (!b) return '';
        return Object.entries(state.phrases || {}).map(([id, phrase]) =>
            field(phrase, 'copy.' + id, b.copy?.[id] || '', phrase.length > 50 ? 'area' : 'text', 'maxlength="1000"')).join('');
    }

    function tokens(state) {
        return `<details class="ke-vars"><summary>${t('Insert variable')}</summary><div>${Object.entries({...state.event.tokens, ...state.customTokens})
            .map(([id, name]) => btn('token', name, 'ke-quiet', id, `title="[[${e(id)}]]"`)).join('')}</div></details>`;
    }

    function brand(state) {
        const theme = state.doc.design.theme;
        const basics = title('Color and type') + swatches(Object.keys(ui.palettes).find(k => ui.palettes[k][1] === theme.accent)) +
            ['accent', 'ink', 'muted', 'background', 'surface'].map((key, index) =>
                color(['Accent', 'Text', 'Secondary', 'Page', 'Card'][index], 'theme.' + key, theme[key])).join('') +
            select('Typeface', 'theme.font', ui.fonts, theme.font);
        if (!advanced(state)) return basics;
        return basics + ui.fontStack('theme.font_stack', theme.font_stack) +
            select('Reading direction', 'theme.direction', {ltr: 'Left to right', rtl: 'Right to left'}, theme.direction) +
            `<div class="ke-pair">${field('Width (px)', 'theme.width', theme.width, 'number', 'min="480" max="720"')}
            ${field('Radius (px)', 'theme.radius', theme.radius, 'number', 'min="0" max="32"')}</div>` +
            field('Custom CSS', 'theme.css', theme.css, 'area', `class="ke-code" maxlength="4096" placeholder="${e(ui.presetCss)}"`) +
            hint('Use .kk-heading, .kk-text, .kk-button, .kk-image, .kk-divider, .kk-columns, .kk-brand, .kk-note or .kk-link. Only typography, colors and corner radius are supported.') +
            (state.doc.design.style_id ? hint('Linked global style') + btn('style-unlink', 'Unlink global style', 'ke-full') : '') +
            (state.can.library ? btn('style-new', 'Save as global style…', 'ke-full') : '') +
            btn('apply', 'Apply theme to other drafts…', 'ke-full');
    }

    function message(state) {
        const {doc, can} = state;
        const name = field('Design name', 'doc.name', doc.name, 'text', 'maxlength="110"');
        const basics = state.event.fragment ? title('Shared layout') + name +
            hint('Magento includes this cell in other messages. Check it in a complete native email before rollout.') :
            title('Inbox') + name +
            field('Subject', 'design.subject', doc.design.subject, 'text', 'placeholder="' + t('Use the native subject') + '" maxlength="200"') +
            field('Inbox preview text', 'design.preheader', doc.design.preheader, 'area', 'maxlength="180"') +
            tokens(state);
        if (!advanced(state)) return basics;
        return basics + (state.event.fragment ? '' : title('Delivery') + check('Include plain text', 'mail.plain', doc.mail.plain) +
            (doc.source.startsWith('sales_email_') ? check('Show item SKUs', 'mail.show_sku', doc.mail.show_sku !== false) : '') +
            field('Campaign name', 'design.campaign', doc.design.campaign || '', 'text', 'maxlength="80" placeholder="summer-collection"') +
            hint('Tags eligible store and HTTPS links with UTM parameters. Existing campaigns and Magento actions stay unchanged.')) +
            title('Assignment') + `<p class="ke-path">${e(state.event.path)}</p>` +
            hint(doc.scope === 'default' ? 'Default configuration for all stores. More specific settings take priority.' :
                'Only this store view is affected by assignment.') +
            (doc.assigned && can.publish ? btn('restore', 'Restore previous assignment', 'ke-full') : '') +
            (can.transfer ? btn('package', 'Export ZIP with files', 'ke-full') : '') +
            btn('export', 'Export design JSON', 'ke-full') +
            btn('html', 'Download sample HTML', 'ke-full') + btn('plain', 'Download sample text', 'ke-full') + btn('copy', 'Duplicate to another store', 'ke-full');
    }

    function inspector(state) {
        const tabs = [['block', 'Block'], ['brand', 'Theme'], ['message', 'Email']];
        if (advanced(state) && !state.event.fragment) tabs.push(['files', 'Files']);
        return `<div class="ke-tabs">${tabs
            .map(([key, name]) => btn('panel', name, '', key, `aria-pressed="${state.tab === key}"`)).join('')}</div>
            ${state.tab === 'brand' ? brand(state) : state.tab === 'message' ? message(state) :
                state.tab === 'files' ? attachments.render(state.doc, state.can) +
                btn('forecast', 'Test attachment rules…', 'ke-full') + btn('share-files', 'Apply files to drafts…', 'ke-full') : blockPanel(state)}`;
    }

    return {outline, inspector, phrases};
});

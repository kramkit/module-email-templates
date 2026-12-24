define(['./tools'], function (ui) {
    'use strict';

    const {button, check, field, t} = ui;
    const maxItems = 8;
    const salesEvent = /^sales_email_(invoice|shipment|creditmemo)(?:_guest)?_template$/;
    const orderEvent = /^sales_email_(?:(?:order|invoice|shipment|creditmemo)(?:_comment)?|order_ready_for_pickup)(?:_guest)?_template$/;
    const entry = (type, filename, file = '') => Object.assign(
        {type, filename, enabled: true, name: '', skus: [], min_total: ''},
        type === 'static' ? {file} : {}
    );

    function list(doc) {
        if (Array.isArray(doc.mail.attachments)) return doc.mail.attachments;
        const items = [];
        const sales = doc.source.match(salesEvent);
        if (doc.mail.pdf && sales) items.push(entry('sales', sales[1] + '.pdf'));
        if (doc.mail.file) items.push(entry('static', doc.mail.filename, doc.mail.file));
        return items;
    }

    function render(doc, can) {
        const items = list(doc);
        const editable = can.edit !== false;
        const sales = doc.source.match(salesEvent);
        const conditions = orderEvent.test(doc.source);
        return `<h3>${t('Attachments')}</h3>` + items.map((item, index) => {
            const key = 'attachment.' + index + '.';
            const skus = Array.isArray(item.skus) ? item.skus.join(', ') : item.skus;
            const kind = item.type === 'sales' ? 'Matching sales PDF' : 'Uploaded file';
            return `<fieldset ${editable ? '' : 'disabled'}>
                <legend>${t(kind)}</legend>
                ${check('Send this attachment', key + 'enabled', item.enabled !== false)}
                ${field('Name in Studio', key + 'name', item.name, 'text', 'maxlength="80"')}
                ${field('Recipient filename', key + 'filename', item.filename, 'text', 'maxlength="125" required')}
                ${item.type === 'sales' ? `<small>${t('Use {increment_id} or {order_increment_id} in a PDF filename.')}</small>` : ''}
                ${conditions ? field('Match any SKU', key + 'skus', skus, 'area') +
                    field('Minimum order total', key + 'min_total', item.min_total, 'text', 'inputmode="decimal" maxlength="17"') : ''}
                <div class="ke-moves">
                    ${button('attachment-up', '↑', 'ke-quiet', index, 'aria-label="' + t('Move attachment up') + '"' + (index === 0 ? ' disabled' : ''))}
                    ${button('attachment-down', '↓', 'ke-quiet', index, 'aria-label="' + t('Move attachment down') + '"' + (index === items.length - 1 ? ' disabled' : ''))}
                    ${button('attachment-remove', 'Remove', 'ke-quiet', index)}
                </div>
                ${item.type === 'static' && can.upload ? button('attachment-upload', 'Replace file', 'ke-full', index) : ''}
            </fieldset>`;
        }).join('') +
            (items.length < maxItems && editable && can.upload ? button('attachment-add', 'Add a file', 'ke-full') : '') +
            (items.length < maxItems && editable && sales ? button('attachment-sales', 'Add matching sales PDF', 'ke-full') : '') +
            `<small>${t('Use up to eight attachments, 2 MB per upload and 8 MB total including generated PDFs. Only upload documents safe to share with recipients.')}</small>` +
            (conditions ? `<small>${t('Separate SKUs with commas or new lines. Minimum total uses the order currency.')}</small>` : '');
    }

    function change(doc, action, value, uploadResult) {
        const items = list(doc);
        if (action === 'attachment-add') {
            if (items.length >= maxItems || !uploadResult?.file || !uploadResult.filename) return false;
            items.push(entry('static', uploadResult.filename, uploadResult.file));
        } else if (action === 'attachment-sales') {
            const sales = doc.source.match(salesEvent);
            if (!sales || items.length >= maxItems) return false;
            items.push(entry('sales', sales[1] + '-{increment_id}.pdf'));
        } else if (action === 'attachment-field') {
            const match = /^attachment\.(\d+)\.(enabled|name|filename|skus|min_total)$/.exec(value?.dataset?.field || '');
            const item = match && items[Number(match[1])];
            if (!item) return false;
            const key = match[2];
            item[key] = key === 'enabled' ? value.checked : value.value;
        } else {
            if (!/^\d+$/.test(String(value))) return false;
            const index = Number(value);
            const item = items[index];
            if (!item) return false;
            if (action === 'attachment-remove') {
                items.splice(index, 1);
            } else if (action === 'attachment-upload' && item.type === 'static' && uploadResult?.file && uploadResult.filename) {
                delete item.asset_id;
                delete item.asset_version;
                Object.assign(item, {file: uploadResult.file, filename: uploadResult.filename});
            } else if (action === 'attachment-up' || action === 'attachment-down') {
                const next = index + (action === 'attachment-up' ? -1 : 1);
                if (!items[next]) return false;
                items.splice(index, 1);
                items.splice(next, 0, item);
            } else {
                return false;
            }
        }
        Object.assign(doc.mail, {attachments: items, pdf: false, file: '', filename: ''});
        return true;
    }

    return {render, change};
});

define(['./tools'], function (tools) {
    'use strict';

    const {button, check, field, select, t, escape: e} = tools;
    const sections = {
        summary: 'Document summary',
        billing: 'Billing information',
        shipping: 'Shipping information',
        payment: 'Payment method',
        delivery: 'Shipping method',
        items: 'Items',
        totals: 'Totals'
    };
    const defaults = {
        sku: true, quantity: true, amount: true, thumbnail: false, unit_price: false,
        line_total: false, discount: false, tax: false
    };
    const totals = {
        subtotal: 'Subtotal', shipping: 'Shipping', discount: 'Discount', tax: 'Tax', grand_total: 'Grand total'
    };
    const itemLabels = {
        sku: 'SKU', quantity: 'Quantity', thumbnail: 'Product thumbnail',
        unit_price: 'Unit price excluding tax', line_total: 'Line subtotal excluding tax',
        discount: 'Line discount', tax: 'Line tax'
    };
    const allowedLabels = Object.keys(sections).concat(
        ['name', 'sku', 'quantity', 'amount', 'unit_price', 'line_total', 'discount', 'tax'].map(key => 'item_' + key),
        Object.keys(totals).map(key => 'total_' + key)
    );
    const includes = (list, key) => Array.isArray(list) && list.includes(key);
    const sourceKind = source => /^sales_email_(order|invoice|shipment|creditmemo)_(?:guest_)?template$/.exec(source)?.[1];
    const salesField = markup => markup.replace('data-field=', 'data-sales=');
    const ordered = (sales, available = Object.keys(sections)) =>
        [...new Set((Array.isArray(sales.order) ? sales.order : []).concat(available))].filter(key => available.includes(key));
    const label = (sales, key, title) =>
        salesField(field(title, 'labels.' + key, sales.labels?.[key], 'text', 'maxlength="80"'));

    function render(doc, block) {
        const kind = sourceKind(doc.source);
        if (!kind || block.type !== 'native') return '';
        const sales = {...block.sales};
        const shipment = kind === 'shipment';
        const sequence = ordered(sales, Object.keys(sections).filter(key => !shipment || key !== 'totals'));
        const amount = kind === 'order' ? 'Native price column' : 'Native subtotal column';
        const itemOptions = shipment ? ['sku', 'quantity', 'thumbnail'] : Object.keys(defaults);
        const rows = sequence.map((key, index) => {
            const up = button('sales-up', 'Move up', '', key, index === 0 ? 'disabled' : '');
            const down = button('sales-down', 'Move down', '', key, index === sequence.length - 1 ? 'disabled' : '');
            const title = ['summary', 'items', 'totals'].includes(key) ? 'Optional heading' : 'Heading';
            return `<fieldset class="ke-sales-section"><legend>${t(sections[key])}</legend>
                ${salesField(check('Show section', 'section.' + key, !includes(sales.hidden, key)))}
                <div>${up}${down}</div>${label(sales, key, title)}</fieldset>`;
        }).join('');
        const itemControls = itemOptions.map(key => {
            const title = key === 'amount' ? amount : itemLabels[key];
            const checked = sales.items?.[key] ?? defaults[key];
            const legacySku = key === 'sku' && doc.mail?.show_sku === false;
            const hint = legacySku ? `<p>${t('This design also hides SKUs in Email settings.')}</p>` : '';
            return salesField(check(title, 'items.' + key, checked)) + hint +
                (key === 'thumbnail' ? '' : label(sales, 'item_' + key, 'Custom label'));
        }).join('');
        const totalControls = shipment ? '' : `<details><summary>${t('Total rows')}</summary>${
            Object.entries(totals).map(([key, title]) =>
                salesField(check(title, 'total.' + key, !includes(sales.hidden_totals, key))) +
                label(sales, 'total_' + key, 'Custom label')).join('')}</details>`;
        return `<details><summary>${t('Sales content')}</summary>
            ${salesField(select('Section layout', 'layout', {native: 'Magento default', stacked: 'Stacked'}, sales.layout || 'native'))}
            <p>${t('Moving or hiding a section switches the available details to a stacked layout.')}</p>
            ${rows}<details><summary>${t('Item details')}</summary>
            ${label(sales, 'item_name', 'Item column label')}${itemControls}</details>
            ${totalControls}${button('sales-reset', 'Restore Magento sales defaults')}</details>`;
    }

    function change(block, fieldName, value) {
        const [type, key] = fieldName.split('.');
        const sales = {...block.sales};
        if (type === 'layout' && ['native', 'stacked'].includes(value)) {
            sales.layout = value;
        } else if (type === 'section' && Object.hasOwn(sections, key)) {
            sales.hidden = (sales.hidden || []).filter(section => section !== key);
            if (!value) sales.hidden.push(key);
        } else if (type === 'total' && Object.hasOwn(totals, key)) {
            sales.hidden_totals = (sales.hidden_totals || []).filter(total => total !== key);
            if (!value) sales.hidden_totals.push(key);
        } else if (type === 'items' && Object.hasOwn(defaults, key)) {
            sales.items = sales.items || {};
            sales.items[key] = Boolean(value);
        } else if (type === 'labels' && allowedLabels.includes(key)) {
            sales.labels = sales.labels || {};
            sales.labels[key] = String(value);
        } else {
            return false;
        }
        block.sales = sales;
        return true;
    }

    function action(block, name, key) {
        if (name === 'sales-reset') {
            delete block.sales;
            return true;
        }
        if (name !== 'sales-up' && name !== 'sales-down') return false;
        const sales = {...block.sales};
        const sequence = ordered(sales);
        const index = sequence.indexOf(key);
        const other = index + (name === 'sales-up' ? -1 : 1);
        if (index < 0 || other < 0 || other >= sequence.length) return false;
        [sequence[index], sequence[other]] = [sequence[other], sequence[index]];
        sales.order = sequence;
        block.sales = sales;
        return true;
    }

    function sectionPanel(state, block, taken = []) {
        const shipment = sourceKind(state.doc.source) === 'shipment';
        const choices = Object.fromEntries(Object.entries(sections)
            .filter(([key]) => !taken.includes(key) && !(shipment && key === 'totals')));
        return select('Sales section', 'block.section', choices, block.section) +
            '<p>' + t('Move this section on the canvas. Event details keeps the remaining order content and links.') + '</p>';
    }

    function commercePanel(state, block) {
        const orderEvent = state.doc.source.startsWith('sales_email_');
        if (block.type === 'products') {
            const options = {manual: 'Selected products', related: 'Related to selected products',
                upsell: 'Up-sells for selected products', crosssell: 'Cross-sells for selected products'};
            if (orderEvent) {
                Object.assign(options, {order_related: 'Related to ordered items', order_upsell: 'Up-sells for ordered items',
                    order_crosssell: 'Cross-sells for ordered items'});
            }
            return select('Show products', 'block.relation', options, block.relation || 'manual') +
                (block.relation?.startsWith('order_')
                    ? '<p>' + t('Product links are resolved from the order at send time.') + '</p>'
                    : button('choose-products', 'Choose products…', 'ke-full') +
                      (block.skus ? '<ul>' + block.skus.split(',').map(sku =>
                          '<li>' + e(state.commerceLabels?.product?.[sku.trim()] || sku.trim()) + '</li>').join('') + '</ul>' : '') +
                      field('Selected product SKUs', 'block.skus', block.skus, 'area', 'maxlength="420"'));
        }
        if (block.type === 'coupon') {
            const name = state.commerceLabels?.rule?.[block.rule_id];
            return button('choose-rule', 'Choose cart price rule…', 'ke-full') +
                (block.rule_id ? '<p>' + e(name || String(block.rule_id)) + '</p>' : '') +
                '<p>' + t('Uses the configured primary code while the rule and code remain available.') + '</p>';
        }
        if (block.type === 'review') {
            return select('Review content', 'block.review_mode', {
                request: 'Link to review form', excerpt: 'Approved review excerpt'
            }, block.review_mode || 'request');
        }
        if (block.type === 'timeline') {
            return '<p>' + t('Shows the current order status and customer-visible status history.') + '</p>';
        }
        return '';
    }

    return {render, change, action, sectionPanel, commercePanel, sourceKind, sections};
});

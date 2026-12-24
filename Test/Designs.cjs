'use strict';

const assert = require('node:assert/strict');
const path = require('node:path');
const vm = require('node:vm');
const fs = require('node:fs');
const {execFileSync} = require('node:child_process');
const modules = {'mage/translate': text => text, 'mage/cookies': {}};

function load(name) {
    if (Object.hasOwn(modules, name)) return modules[name];
    assert.match(name, /^\.\/[a-z]+$/i);
    const source = fs.readFileSync(path.join(__dirname, '../view/adminhtml/web/js', name.slice(2) + '.js'), 'utf8');
    vm.runInNewContext(source, {
        define(deps, factory) {
            modules[name] = factory(...deps.map(load));
        }
    });
    return modules[name];
}
load('./studio');
const ui = modules['./tools'];
const panels = modules['./panels'];
assert.equal(typeof modules['./studio'], 'function');
const catalog = JSON.parse(execFileSync('php', ['-r',
    'require $argv[1]; echo json_encode(KramKit\\EmailTemplates\\Model\\Library\\Catalog::EVENTS);',
    path.join(__dirname, '../Model/Library/Catalog.php')], {encoding: 'utf8'}));
const styles = Object.keys(ui.palettes);
assert.equal(styles.length, 18);
assert.deepEqual(Object.values(ui.styleGroups).flat().sort(), styles.slice().sort());
assert.equal(Object.keys(ui.events).length, 52);
const all = [];
for (const [source, event] of Object.entries(catalog)) {
    for (const style of styles) {
        const doc = ui.starter(source, event, {id: 1, name: 'Atelier', locale: 'en_US'}, 'stores', style);
        assert.equal(doc.design.blocks.filter(b => b.type === 'native').length, event.fragment ? 0 : 1);
        assert.equal(doc.design.theme.direction, 'ltr');
        assert.equal(doc.design.preheader, event.fragment ? '' : event.preheader);
        assert.ok(event.tokens['store.frontend_name']);
        if (!event.fragment && !ui.styleGroups.Essentials.includes(style)) {
            const blocks = doc.design.blocks;
            const native = blocks.findIndex(b => b.type === 'native');
            assert.ok(native > 0 && native < blocks.length - 1);
            assert.equal(blocks.filter(b => b.brand_slot).length, 1);
            assert.ok(blocks.some(b => b.text === event.heading ||
                b.columns?.some(column => column.blocks.some(child => child.text === event.heading))));
            assert.doesNotMatch(JSON.stringify(blocks), /https?:\/\/|Visit the store|Write your message here/);
        }
        const state = {event, doc, tab: 'block', index: 0, can: {upload: true}, pins: []};
        assert.match(panels.outline(state), /ke-layer/);
        for (const tab of ['block', 'message', 'brand', 'files']) {
            state.tab = tab;
            assert.match(panels.inspector(state), /ke-tabs/);
        }
        all.push(doc);
    }
}
const sales = modules['./sales'];
const editable = {type: 'native', sales: []};
sales.change(editable, 'items.thumbnail', true);
sales.action(editable, 'sales-up', 'payment');
assert.equal(JSON.parse(JSON.stringify(editable)).sales.items.thumbnail, true);
assert.equal(editable.sales.order[2], 'payment');
const attachments = modules['./attachments'];
const invoice = {source: 'sales_email_invoice_template', mail: {pdf: true}};
assert.ok(attachments.change(invoice, 'attachment-add', '', {filename: 'Guide.txt', file: 'b'.repeat(64)}));
assert.ok(attachments.change(invoice, 'attachment-up', '1'));
assert.ok(attachments.change(invoice, 'attachment-field', {dataset: {field: 'attachment.0.enabled'}, checked: false}));
assert.equal(invoice.mail.attachments[0].enabled, false);
assert.equal(invoice.mail.attachments[1].type, 'sales');
const event = Object.values(catalog)[0];
const doc = ui.starter('example', event, {id: 2, name: 'Studio', locale: 'ar_AE'}, 'default', 'tide');
assert.equal(doc.design.theme.direction, 'rtl');
const rtl = ui.starter('example', event, {id: 2, name: '<متجر>\u0009' + '🧵'.repeat(110), locale: 'ar_AE'}, 'default', 'ledger');
assert.equal(rtl.design.theme.direction, 'rtl');
assert.equal(rtl.design.blocks.find(b => b.brand_slot === 'header').align, 'right');
assert.doesNotMatch(rtl.name, /[<>\p{Cc}]/u);
assert.equal(Array.from(rtl.name).length, 110);
assert.deepEqual(Array.from(ui.gallery('tide').matchAll(/data-gallery-frame="([^"]+)"/g), match => match[1]),
    Array.from(ui.styleGroups.Essentials));
for (const [group, keys] of Object.entries(ui.styleGroups)) {
    assert.equal(keys.length, 6);
    const gallery = ui.gallery('tide', group);
    assert.deepEqual(Array.from(gallery.matchAll(/data-gallery-frame="([^"]+)"/g), match => match[1]), Array.from(keys));
    assert.match(gallery, new RegExp(`data-style-group="${group}"\\s+aria-pressed="true"`));
    assert.match(ui.swatches(keys[0]), new RegExp(`<option value="${group}" selected>`));
    assert.equal(ui.swatches('tide', group).match(/data-act="palette"/g).length, keys.length);
}
const basic = {event, doc, index: 0, tab: 'brand', level: 'basic', pins: [], can: {}};
assert.doesNotMatch(panels.inspector(basic), /theme\.css|theme\.font_stack/);
assert.match(panels.inspector({...basic, level: 'advanced'}), /theme\.font_stack/);
for (const type of Object.keys(ui.events)) {
    const hostile = '"><svg onload="bad">';
    doc.design.blocks = [ui.block(type, {text: hostile})];
    const state = {event, doc, index: 0, tab: 'block', pins: [], can: {upload: true}, phrases: {'1000000000000000': hostile}};
    assert.ok(!panels.inspector(state).includes(hostile));
    assert.ok(!panels.outline(state).includes(hostile));
}
if (process.argv.includes('--presets')) {
    const source = 'sales_email_order_guest_template';
    const examples = Object.keys(ui.events).map(name => {
        const sample = ui.starter(source, catalog[source], {id: 1, name: 'Atelier', locale: 'en_US'}, 'stores', 'tide');
        sample.name = name;
        const item = ui.block(name);
        if (item.type === 'products') item.skus = 'TOTE-01';
        sample.design.blocks = item.type === 'native' ? [item] : [item, ui.block('native')];
        return sample;
    });
    process.stdout.write(JSON.stringify(examples));
} else if (process.argv.includes('--json')) process.stdout.write(JSON.stringify(all));
else console.log('Verified ' + all.length + ' event and style combinations, 52 block presets, RTL and escaping.');

'use strict';

const assert = require('node:assert/strict');
const path = require('node:path');
const vm = require('node:vm');
const fs = require('node:fs');
const modules = {'mage/translate': text => text};

for (const name of ['blocks', 'tools', 'layout', 'rich', 'canvas', 'sales', 'attachments', 'panels']) {
    const source = fs.readFileSync(path.join(__dirname, '../view/adminhtml/web/js', name + '.js'), 'utf8');
    vm.runInNewContext(source, {
        define(deps, factory) {
            modules['./' + name] = factory(...deps.map(dep => {
                assert.ok(Object.hasOwn(modules, dep), 'Dependency ' + dep);
                return modules[dep];
            }));
        }
    });
}

const ui = modules['./tools'];
const layout = modules['./layout'];
const panels = modules['./panels'];
const json = value => JSON.parse(JSON.stringify(value));
const blocks = [ui.block('columns-wide-left'), ui.block('heading'), ui.block('native')];
assert.deepEqual(json(layout.paths(blocks)), ['0', '0.0.0', '0.1.0', '1', '2']);
assert.equal(layout.get(blocks, '0.1.0').text, 'Second column');
assert.equal(layout.width(blocks[0], 0, 75), true);
assert.equal(layout.width(blocks[0], 0, 75), false);
assert.deepEqual(json(blocks[0].columns.map(column => column.width)), [75, 25]);
assert.equal(layout.canMove(blocks, '0', {parent: '0', column: 0, at: 0}), false);
assert.equal(layout.canMove(blocks, '2', {parent: '0', column: 1, at: 0}), false);
assert.equal(layout.move(blocks, '1', {parent: '0', column: 1, at: 1}), '0.1.1');
assert.equal(layout.move(blocks, '0.1.0', {parent: null, column: null, at: 2}), '2');
assert.equal(layout.move(blocks, '0.1.0', layout.place('2', true)), '3');
assert.equal(layout.remove(blocks, '3'), '2');
assert.equal(layout.remove(blocks, '0.0.0'), '0');
assert.equal(layout.insert(blocks, ui.block('text'), {parent: '0', column: 0, at: 0}), '0.0.0');
assert.equal(layout.canInsert(blocks, ui.block('native'), layout.place('0')), false);

const legacy = {type: 'columns', text: 'First', secondary: 'Second', rich: {secondary: '<b>Second</b>'}, size: 16};
assert.equal(layout.upgrade(legacy), true);
assert.equal(legacy.columns[1].blocks[0].rich.text, '<b>Second</b>');
assert.equal(layout.upgrade(legacy), false);

const presets = Object.keys(ui.events);
assert.equal(presets.length, 52);
for (const item of presets) {
    const block = ui.block(item);
    assert.ok(ui.events[block.type], 'Invalid block type for ' + item);
    if (block.columns) assert.equal(block.columns.reduce((sum, column) => sum + column.width, 0), 100);
}
assert.equal(ui.block('tracking').url, '@tracking');
assert.equal(ui.block('recommendations').type, 'products');
assert.equal(ui.block('faq').rich.text.includes('href="@account"'), true);

const state = {
    doc: {source:'sales_email_order_guest_template', design: {blocks}}, index: '0.0.0', tab: 'block', pins: [],
    event: {label: 'Example event', tokens: {}}, phrases: {}, can: {},
};
const outline = panels.outline(state);
assert.match(outline, /data-value="0\.0\.0"\s+aria-pressed="true"/);
assert.match(outline, /Image hero/);
assert.match(outline, /QR image/);
assert.match(panels.inspector(state), /smart-conditions/);
state.index = '0';
assert.match(panels.inspector(state), /block\.columns\.1\.width/);
assert.equal(modules['./canvas'].dragType, 'application/x-kramkit-block');
console.log('Verified 52 presets, nested editing paths, width adjustment, and canvas placement contracts.');

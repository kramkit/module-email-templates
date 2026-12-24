'use strict';

// Exercise browser preferences and conversion to Magento's UTC schedule format without a DOM.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const source = fs.readFileSync(path.join(__dirname, '../view/adminhtml/web/js/navigation.js'), 'utf8');
const storage = new Map();
const localStorage = {getItem: key => storage.get(key), setItem: (key, value) => storage.set(key, value)};
const location = {pathname:'/admin/kkmail/studio/index/key/first/'};
const original = process.env.TZ;

function load(zone, storage = localStorage) {
    process.env.TZ = zone;
    let module;
    vm.runInNewContext(source, {
        localStorage:storage, location,
        define(deps, factory) { module = factory({}, text => text); }
    });
    return module;
}

try {
    const east = load('America/New_York');
    assert.equal(east.schedule('2026-07-12T08:30', false), '2026-07-12 12:30:00');
    assert.equal(east.schedule('2026-12-29T23:45', false), '2026-12-30 04:45:00');
    assert.throws(() => east.schedule('2026-03-08T02:30', false), /skipped/);
    assert.throws(() => east.schedule('2026-11-01T01:30', false), /repeated/);
    assert.equal(east.schedule('2026-11-01T01:30', true), '2026-11-01 01:30:00');
    assert.throws(() => east.schedule('2026-02-31T12:15', true), /valid date/);
    assert.throws(() => east.schedule('', false), /date and time/);
    const europe = load('Europe/Paris');
    assert.equal(europe.schedule('2026-05-30T16:30', false), '2026-05-30 14:30:00');
    assert.throws(() => europe.schedule('2026-10-25T02:45', false), /repeated/);
    const asia = load('Asia/Kathmandu');
    assert.equal(asia.schedule('2026-01-01T01:30', false), '2025-12-31 19:45:00');
    assert.equal(asia.stamp(null), '');
    const editor = asia.preferences(8);
    assert.equal(editor.level, 'basic');
    editor.level = 'advanced';
    editor.stars.add(14);
    editor.views.push({name:'Reviews', query:'', store:'1', status:'review', favorites:true});
    assert.equal(editor.save(), true);
    location.pathname = '/admin/kkmail/studio/index/key/second/';
    const saved = asia.preferences(8);
    assert.equal(saved.level, 'advanced');
    assert.ok(saved.stars.has(14));
    assert.equal(saved.views[0].name, 'Reviews');
    assert.equal(asia.preferences(9).stars.size, 0);
    const inherited = asia.preferences(9, true);
    assert.equal(inherited.level, 'advanced');
    inherited.stars.add(14);
    assert.equal(inherited.save(), true);
    assert.equal(asia.preferences(9, false).level, 'basic');
    inherited.level = 'basic';
    assert.equal(inherited.save(), true);
    assert.equal(asia.preferences(9, true).level, 'basic');
    assert.equal(asia.preferences(8, false).level, 'advanced');
    location.pathname = '/second/admin/kkmail/studio/';
    assert.equal(asia.preferences(8).level, 'basic');
    const blocked = load('UTC', {getItem() { throw new Error(); }, setItem() { throw new Error(); }});
    assert.equal(blocked.preferences(1).save(), false);
    const invalid = load('UTC', {getItem: () => '{"level":"invalid","stars":[{},12],"views":[null]}'});
    assert.equal(invalid.preferences(1).views.length, 0);
    assert.deepEqual([...invalid.preferences(1).stars], [12]);
    assert.equal(invalid.preferences(1).level, 'basic');
    console.log('Verified local and UTC schedules, clock changes, fractional offsets and account-specific preferences.');
} finally {
    if (original === undefined) delete process.env.TZ;
    else process.env.TZ = original;
}

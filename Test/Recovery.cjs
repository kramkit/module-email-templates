'use strict';

// Independent editor instances share the same recovery slot in a browser profile.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const source = fs.readFileSync(path.join(__dirname, '../view/adminhtml/web/js/workspace.js'), 'utf8');
const storage = new Map();
const localStorage = {getItem: key => storage.get(key) ?? null, setItem: (key, value) => storage.set(key, value),
    removeItem: key => storage.delete(key)};
const key = 'kramkit.email.recovery.7./admin';
const current = () => JSON.parse(storage.get(key) ?? 'null')?.doc.name;
const ui = {escape:String, button:action => action, t:String};

function open(name, options = {}, browser = localStorage) {
    let workspace, accept, message;
    const notice = {}, state = {doc:{name}, inline:false};
    vm.runInNewContext(source, {
        localStorage:browser, location:{pathname:'/admin/kkmail/studio/'},
        define: (_, make) => { workspace = make(ui, () => ({actions:{}}), {}, String); }
    });
    const instance = workspace({
        admin:7, state, root:{querySelector:() => notice}, dirty:() => !state.clean, dialog:{close() {}},
        modal:(_title, _body, _label, callback) => { accept = callback; },
        home() {}, api:(_op, {document}) => document, tell:text => { message = text; },
        edit(doc, _history, _baseline, recovery) {
            state.doc = doc;
            instance.beginRecovery(recovery);
            instance.autosave();
        }
    });
    instance.beginRecovery(options);
    instance.autosave();
    return {instance, state, notice, write(text) { state.doc.name = text; instance.autosave(); },
        accept:() => accept(), message:() => message};
}

(async () => {
    const first = open('First draft');
    assert.equal(current(), 'First draft');
    const sample = open('Order example', {starter:true});
    assert.equal(current(), 'First draft', 'An untouched sample cannot take the recovery slot');
    sample.instance.clearRecovery();
    assert.equal(current(), 'First draft');
    const second = open('Second draft');
    first.instance.clearRecovery();
    assert.equal(current(), 'Second draft', 'A late save cannot erase another tab’s work');
    const other = open('Order example', {starter:true});
    await other.instance.actions.resume();
    second.write('Newer edit');
    other.instance.actions.forget();
    assert.match(other.message(), /another tab/);
    assert.equal(current(), 'Newer edit');
    await other.instance.actions.resume();
    second.write('Newer still');
    await other.accept();
    assert.equal(other.state.doc.name, 'Newer edit');
    assert.equal(current(), 'Newer still');
    other.instance.clearRecovery();
    assert.equal(current(), 'Newer still');
    second.state.inline = true;
    second.write('Not applied');
    assert.equal(current(), 'Newer still');
    second.state.inline = false;
    second.state.clean = true;
    second.instance.autosave();
    assert.equal(current(), undefined, 'Undo to a saved version clears a stale recovery');
    sample.write('Personalized order');
    assert.equal(current(), 'Personalized order');
    sample.write('Order example');
    assert.equal(current(), undefined);
    const legacy = JSON.stringify({doc:{name:'Existing draft'}, time:Date.now()});
    storage.set(key, legacy);
    await sample.instance.actions.resume();
    await sample.accept();
    assert.equal(storage.get(key), legacy);
    sample.instance.clearRecovery();
    assert.equal(current(), undefined);
    const denied = open('Storage blocked', {}, {setItem() { throw new Error('Storage disabled'); }});
    assert.match(denied.notice.textContent, /local recovery unavailable/);
    console.log('Verified draft recovery across tabs, saved and untouched designs, undo, legacy data and storage errors.');
})().catch(error => { console.error(error); process.exitCode = 1; });

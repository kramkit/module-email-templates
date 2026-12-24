'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {chromium} = require('playwright');

const assets = path.join(__dirname, '../view/adminhtml/web/js');
const sources = Object.fromEntries(fs.readdirSync(assets).filter(name => name.endsWith('.js')).map(name =>
    [name.slice(0, -3), fs.readFileSync(path.join(assets, name), 'utf8')]));
const event = label => ({label, group:'Sales', heading:'Your order', preheader:'Thank you'});
const order = 'sales_email_order_template', guest = 'sales_email_order_guest_template';
const events = {[order]:event('New order'), [guest]:event('New guest order')};
const store = {id:1, name:'Étoile <Shop> ' + '🪴'.repeat(120), locale:'fr_FR'};

function deferred() {
    let resolve;
    const promise = new Promise(done => { resolve = done; });
    return {promise, resolve};
}

(async () => {
    const browser = await chromium.launch({headless:true,
        ...(process.env.CHROMIUM_PATH ? {executablePath:process.env.CHROMIUM_PATH} : {})});
    try {
        const page = await browser.newPage();
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        const kits = deferred(), review = deferred(), preview = deferred(), save = deferred();
        let attempts = 0, writes = 0, saved;
        await page.route('https://studio.test/', route => route.fulfill({contentType:'text/html',
            body:'<div id="root" class="kk-studio"></div>'}));
        await page.route('https://studio.test/api', async route => {
            const field = name => route.request().postData().match(new RegExp('name="' + name + '"\\r\\n\\r\\n([^\\r\\n]*)'))?.[1];
            const operation = field('operation'), data = JSON.parse(field('payload'));
            const send = (payload, ok = true) => route.fulfill({
                json:ok ? {ok, data:payload} : {ok, message:payload}
            });
            if (operation === 'library_list') {
                await kits.promise;
                return send([{id:4, name:'Saved Brand Kit', version:1, kind:'brand'}]);
            }
            if (operation === 'preview') {
                const doc = data.document;
                if (doc.source === order && doc.design.blocks[0].text === 'Étoile') await review.promise;
                if (doc.source === guest && ++attempts === 1) {
                    await preview.promise;
                    return send('Old preview error', false);
                }
                return send({subject:events[doc.source].label, warnings:[], html:'<html><body>Proof</body></html>'});
            }
            assert.equal(operation, 'save');
            writes++;
            saved = data.items;
            await save.promise;
            return send({list:[], ids:[]});
        });
        await page.goto('https://studio.test/');
        await page.evaluate(({sources, events, store}) => {
            const modules = {'mage/translate': text => text, 'mage/cookies': {}};
            function load(name) {
                if (Object.hasOwn(modules, name)) return modules[name];
                new Function('define', sources[name.slice(2)])((deps, factory) => {
                    modules[name] = factory(...deps.map(load));
                });
                return modules[name];
            }
            window.FORM_KEY = 'test';
            load('./studio')({url:'/api', admin:1, stores:[store], events, list:[], can:{}}, document.querySelector('#root'));
        }, {sources, events, store});

        const field = name => page.locator(`[data-field="quick-${name}"]`);
        const button = name => page.locator(`dialog [data-act="${name}"]`);
        await page.locator('[data-act=quick-start]').press('Enter');
        await page.locator('[data-quick-advanced] summary').click();
        await button('quick-clear').click();
        assert.equal(await button('accept').isDisabled(), true);
        assert.equal(await page.locator('[data-quick-count]').innerText(), 'Choose one or more events.');
        await button('quick-preset').first().click();
        await button('accept').click();
        await field('kit').selectOption('custom');
        await field('title').fill(' Étoile ');
        await field('logo').fill('   ');
        await field('footer').fill(' Merci ');
        kits.resolve();
        await field('kit').locator('option[value="4"]').waitFor({state:'attached'});
        assert.equal(await field('kit').inputValue(), 'custom');
        await button('accept').click();
        await page.locator('dialog footer[inert]').waitFor();
        await page.keyboard.press('Escape');
        assert.equal(await button('accept').innerText(), 'Preparing your drafts…');
        await page.locator('.ke-quick-back').evaluate(back => back.click());
        assert.equal(await button('accept').innerText(), 'Preparing your drafts…');
        review.resolve();
        await page.getByRole('heading', {name:'Review Quick Start designs'}).waitFor();
        assert.equal(await page.locator('#ke-title').evaluate(heading => heading === document.activeElement), true);
        assert.equal([...(await field('name').inputValue())].length, 110);

        await field('name').fill('  ');
        await field('preview').selectOption('1');
        assert.equal(await page.locator('iframe.ke-proof').getAttribute('class'), 'ke-proof ke-pending-proof');
        await field('preview').selectOption('0');
        const staleReply = page.waitForResponse(response => response.url().endsWith('/api') &&
            response.request().postData().includes(guest));
        preview.resolve();
        await staleReply;
        await page.waitForFunction(() => document.querySelector('[data-quick-subject]')?.textContent === 'New order');
        assert.equal(await page.locator('[data-quick-warnings]').textContent(), '');
        await field('preview').selectOption('1');
        await page.waitForFunction(() => document.querySelector('[data-quick-subject]')?.textContent === 'New guest order');
        await field('name').fill('Guest order');
        await button('accept').click();
        await page.waitForFunction(() => document.activeElement?.matches('[data-field=quick-name][aria-invalid=true]'));
        assert.equal(await field('preview').inputValue(), '0');
        assert.equal(saved, undefined);
        const renamed = '🪴'.repeat(110);
        await field('name').fill(renamed);
        await button('accept').click();
        await page.locator('dialog footer[inert]').waitFor();
        await button('accept').evaluate(accept => accept.click());
        save.resolve();
        await page.getByText('Drafts created.').waitFor();
        assert.equal(writes, 1);
        assert.deepEqual(saved.map(item => item.name), [renamed, 'Guest order']);
        for (const {design} of saved) {
            assert.equal(design.blocks[0].type, 'brand');
            assert.equal(design.blocks[0].text, 'Étoile');
            assert.equal(design.blocks.some(block => block.type === 'image'), false);
            assert.equal(design.blocks.at(-1).text, 'Merci');
        }
        assert.deepEqual(errors, []);
        console.log('Quick Start interaction checks passed');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });

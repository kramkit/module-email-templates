'use strict';

// Run with NODE_PATH pointing to a temporary Playwright installation.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const http = require('node:http');
const {execFileSync} = require('node:child_process');
const {chromium, webkit} = require('playwright');
const base = path.join(__dirname, '..');
const events = JSON.parse(execFileSync('php', ['-r', 'require $argv[1]; echo json_encode(KramKit\\EmailTemplates\\Model\\Library\\Catalog::EVENTS);', path.join(base, 'Model/Library/Catalog.php')], {encoding: 'utf8'}));
const sources = Object.fromEntries(fs.readdirSync(path.join(base, 'view/adminhtml/web/js')).filter(n => n.endsWith('.js')).map(n => [n.slice(0, -3), fs.readFileSync(path.join(base, 'view/adminhtml/web/js', n), 'utf8')]));
const cssDir = path.join(base, 'view/adminhtml/web/css');
const css = fs.readdirSync(cssDir).filter(name => name.endsWith('.css')).sort().map(name => fs.readFileSync(path.join(cssDir, name), 'utf8')).join('\n');
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
let doc, version = 0, visual = false;
const rendered = process.env.PREVIEW_FILE ? JSON.parse(fs.readFileSync(process.env.PREVIEW_FILE, 'utf8')) : null;
const history = [];
const requests = [];
// Gates make in-flight requests deterministic without delaying unrelated operations.
let gate = null;
function hold(op, match = () => true) {
    let arrivedResolve;
    const arrived = new Promise((resolve, reject) => {
        const timeout = setTimeout(() => reject(new Error(`Timed out waiting for ${op} request`)), 10000);
        arrivedResolve = () => { clearTimeout(timeout); resolve(); };
    });
    const pending = [];
    gate = {op, match, pending, arrivedResolve};
    return {arrived, release() { const current = gate; gate = null; current.pending.forEach(send => send()); }};
}

// Open the visible menu containing an action before invoking it, just as a merchant would.
async function clickAction(page, selector) {
    const action = page.locator(selector).first();
    if (!await action.isVisible()) {
        const menus = action.locator('xpath=ancestor::details[not(@open)]');
        while (await menus.count()) await menus.last().locator(':scope > summary').click();
    }
    await action.click();
}

const revisions = new Map();
const server = http.createServer((req, res) => {
    if (req.url === '/visual') { visual = true; res.end('ok'); return; }
    if (req.method === 'GET') {
        res.writeHead(200, {'Content-Type': 'text/html'});
        return res.end('<!doctype html><html><head><style>' + css + '</style></head><body><div id="root" class="kk-studio"></div></body></html>');
    }
    let body = '';
    req.setEncoding('utf8'); req.on('data', chunk => body += chunk); req.on('end', () => {
        try {
            const boundary = req.headers['content-type'].split('boundary=')[1];
            const field = name => body.split('--' + boundary).find(part => part.includes('name="' + name + '"'))?.split('\r\n\r\n')[1]?.replace(/\r\n$/, '');
            const op = field('operation'), payload = JSON.parse(field('payload') || '{}');
            requests.push({op,payload,hasAsset:body.includes('name="asset"')});
            let data;
            if (op === 'preview' || op === 'orders') {
                const blocks = payload.document.design.blocks;
                const rows = blocks.map((b, i) => `<tr data-kk-row="${i}"><td><span data-kk-edit="text">${b.rich?.text || esc(b.text)}</span><span data-kk-edit="secondary">${esc(b.secondary)}</span>${b.type === 'image' ? '<img src="data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///ywAAAAAAQABAAACAUwAOw==">' : ''}</td></tr>`).join('');
                data = visual && rendered ? (rendered[payload.scenario || 'normal'] || rendered.normal) : {html: '<html><head></head><body><table style="width:600px">' + rows + '</table></body></html>', text: 'Sample', subject: 'Sample', bytes: 100, warnings: [], phrases: {}};
                if (payload.check_spam) data = {...data,spam_risk:{score:38,level:'moderate',signals:[{code:'subject',points:38,message:'Review the subject',tip:'Use sentence case.'}]}};
            } else if (op === 'save') {
                doc = structuredClone(payload.items[0]); doc.id = 1; doc.version = ++version; doc.published = 0; doc.assigned = false; doc.workflow ||= 'draft'; doc.updated = '2026-01-01 00:00:00';
                revisions.set(version, structuredClone(doc));
                history.unshift({version, name: doc.name, created_at: '2026-01-01', author: 1});
                data = payload.response === 'record' && version > 1
                    ? {ids:[1], record:{document:structuredClone(doc), history:structuredClone(history)}}
                    : {ids: [1], list: [{...doc, updated: '2026-01-01 00:00:00'}, {...doc,id:2,name:'Destination draft',updated:'2026-01-01 00:00:00'}]};
            } else if (op === 'load') data = {document: structuredClone(revisions.get(payload.revision) || doc), history};
            else if (op === 'list') data = doc ? [{...doc, updated:'2026-01-01 00:00:00'}, {...doc,id:2,name:'Destination draft',updated:'2026-01-01 00:00:00'}] : [];
            else if (op === 'library_list') data = [];
            else if (op === 'search_text') data = payload.term === 'Mountain parcel' ? [34] : [];
            else if (op === 'thumbnails') data = Object.fromEntries((payload.ids || []).map(id => [id, {version:1, thumb:{accent:'#117766',surface:'#ffffff',blocks:['text']}}]));
            else if (op === 'test') data = {};
            else if (op === 'translate') data = [{store_id:2,existing:false,rows:{subject:{source:'Order update',value:'Order update',pending:true}}}];
            else if (op === 'assistance_translate') data = ['Commande actualisée'];
            else if (op === 'matrix_plan') data = [{name:'Destination draft',changed:true,before:[],after:['leaflet.txt']}];
            else if (op === 'team_board') data = {version:doc.version,editors:[],open:0,notes:[],assignees:payload.assignee_search ? [{id:7,name:'Morgan Lee'}] : [],more_assignees:!payload.assignee_search};
            else if (op === 'assistance_design') data = {surface:'#ffffff',ink:'#000000',accent:'#112233',alignment:'left',heading:'Example heading',paragraph:'Example copy',subject:'Example subject',preheader:'Example preview'};
            else if (op === 'assistance_template') {
                const design = structuredClone(payload.document.design);
                design.blocks.unshift({type:'text',text:'Generated example',secondary:''});
                data = {design, preview:{html:'<html><body>Generated example</body></html>',subject:'Generated subject',warnings:[]}};
            }
            else if (op === 'health') data = {bytes:1024,files:0,issues:[],checks:{},spam_risk:{score:38,level:'moderate',signals:[{code:'subject',points:38,message:'Review the subject',tip:'Use sentence case.'}]}};
            else if (op === 'compare') data = {before:null,current:{version:doc.version,saved_at:'2026-01-01',subject:'Sample',html:'<html><body>Sample</body></html>'}};
            else if (op === 'baseline') data = {};
            else if (op === 'dynamic_variables') data = {variables:[{code:'greeting',label:'Greeting'}]};
            else if (op === 'delivery_list') data = {rows:[],next:null};
            else if (op === 'delivery_stats') data = {};
            else if (op === 'validate') data = Object.fromEntries(['name','source','store_id','scope','design','mail'].filter(key => key in payload.document).map(key => [key, payload.document[key]]));
            else if (op === 'upload') data = payload.kind === 'image' ? {src:'https://example.com/image.png', text:'Example image', size:300, url:''} : {file:'example/leaflet.txt', filename:'leaflet.txt'};
            else if (op === 'forecast') data = [{filename:'leaflet.txt', match:true, reason:'Matches sample order'}];
            else if (op === 'inspect') data = {items:[{source:doc.source, store_id:1, scope:'stores', origin:'Example', matched:true, images:1, references:1, files:['leaflet.txt'], name:'Test'}], digest:'abc'};
            else if (op === 'scan') data = [{id:1, name:'Legacy example', source:doc.source}];
            else if (op === 'migration') data = {document:structuredClone(doc), warnings:[], attachments:[], plan:{status:'create', warnings:[]}, before:{subject:'Original',html:'<html><body>Original</body></html>'}, after:{subject:'Converted',html:'<html><body>Converted</body></html>',warnings:[]}};
            else throw Error('Unsupported synthetic operation: ' + op);
            const send = () => { if (!res.destroyed) { res.writeHead(200, {'Content-Type': 'application/json'}); res.end(JSON.stringify({ok:true, data})); } };
            if (gate && gate.op === op && gate.match(payload)) { gate.pending.push(send); gate.arrivedResolve(); }
            else send();
        } catch (error) { res.writeHead(200, {'Content-Type': 'application/json'}); res.end(JSON.stringify({ok:false, message:error.message})); }
    });
});
(async () => {
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    const engine = process.env.BROWSER_ENGINE === 'webkit' ? webkit : chromium;
    const browser = await engine.launch({headless:true, ...(engine === chromium && process.env.CHROMIUM_PATH ? {executablePath: process.env.CHROMIUM_PATH} : {})});
    try {
        if (!process.env.LIBRARY_ONLY) for (const width of (process.env.FOCUSED ? [768] : [1440, 1024, 768])) {
            visual = false;
            const page = await browser.newPage({viewport:{width, height:900}});
            const errors = []; page.on('pageerror', e => errors.push(e.message));
            await page.goto(`http://127.0.0.1:${server.address().port}/`);
            const initialize = (list = []) => page.evaluate(({sources, events, list}) => {
                const modules = {'mage/translate': text => text, 'mage/cookies': {}};
                function load(name) {
                    if (Object.hasOwn(modules, name)) return modules[name];
                    const key = name.replace(/^\.\//, '');
                    let result;
                    new Function('define', sources[key])((deps, factory) => { result = factory(...deps.map(load)); });
                    return modules[name] = result;
                }
                window.FORM_KEY = 'test';
                load('./studio')({url:'/api', admin:1, stores:[{id:1,name:'Example store',locale:'en_US'},{id:2,name:'French store',locale:'fr_FR'}], events, list, can:{upload:true,publish:true,delete:true,transfer:true,migrate:true,library:true,dynamic:true,approve:true,schedule:true,delivery:true,test:true,team:true,assistance:true}}, document.querySelector('#root'));
            }, {sources, events, list});
            await initialize();
            const homeTools = page.locator('details[data-tools="home"]');
            await homeTools.locator('summary').click();
            await page.waitForFunction(() => document.activeElement?.matches('[data-tools=home] [data-tool-find]'));
            await homeTools.locator('[data-tool-find]').fill('unlikely tool');
            await homeTools.locator('[data-tools-empty]').waitFor();
            await homeTools.locator('[data-tool-find]').press('Escape');
            assert.equal(await homeTools.getAttribute('open'), null);
            assert.equal(await homeTools.locator('summary').evaluate(el => el === document.activeElement), true, 'Escape returns focus to the menu');
            const quickStart = page.locator('[data-act="quick-start"]');
            await quickStart.focus();
            await page.keyboard.press('Enter');
            await page.getByRole('heading', {name:'Quick Start'}).waitFor();
            await page.keyboard.press('Escape');
            assert.equal(await page.locator('dialog[open]').count(), 0, 'Escape closes the dialog');
            await page.waitForFunction(() => document.activeElement?.matches('[data-act="quick-start"]'), null, {timeout:3000});
            await quickStart.click();
            await page.getByRole('heading', {name:'Quick Start'}).waitFor();
            if (process.env.SCREENSHOT_DIR && width === 1440) await page.screenshot({path:path.join(process.env.SCREENSHOT_DIR, 'quick-start.png')});
            assert.match(await page.locator('[data-quick-count]').innerText(), /2 emails selected/);
            await page.locator('[data-quick-advanced] summary').click();
            await page.locator('[data-field="quick-search"]').fill('order');
            assert.ok(await page.locator('[data-quick-event]').count() > 0);
            await page.locator('dialog [data-act="accept"]').click();
            assert.ok(await page.locator('[data-gallery-frame]').count() > 0);
            for (const group of ['Editorial','Retail']) {
                await page.locator(`[data-style-group="${group}"]`).click();
                assert.equal(await page.locator('[data-gallery-frame]').count(), 6);
            }
            await page.locator('[data-field="quick-kit"]').selectOption('custom');
            await page.locator('[data-field="quick-title"]').fill('Example shop');
            await page.locator('dialog [data-act="accept"]').click();
            await page.locator('[data-field="quick-name"]').fill('Example order');
            await page.locator('.ke-quick-back').click();
            assert.equal(await page.locator('[data-field="quick-title"]').inputValue(), 'Example shop');
            await page.locator('.ke-quick-back').click();
            assert.equal(await page.locator('[data-field="quick-search"]').inputValue(), 'order');
            await page.locator('dialog [data-act="accept"]').click();
            await page.locator('dialog [data-act="accept"]').click();
            assert.equal(await page.locator('[data-field="quick-name"]').inputValue(), 'Example order');
            await page.locator('dialog [data-act="close"]').first().click();
            const writesBeforeExample = requests.filter(r => ['save','publish','assign'].includes(r.op)).length;
            await clickAction(page, '[data-act="example"]');
            await clickAction(page, '[data-act="publish-menu"]');
            await page.getByRole('heading', {name:'Save your changes first'}).waitFor();
            await page.keyboard.press('Escape');
            assert.equal(requests.filter(r => ['save','publish','assign'].includes(r.op)).length, writesBeforeExample);
            await clickAction(page, '[data-act="back"]');
            await page.getByRole('heading', {name:'Save before leaving?'}).waitFor();
            await page.locator('dialog footer [data-act="close"]').click();
            await clickAction(page, '[data-act="back"]');
            await page.locator('dialog [data-act="leave"]').click();
            assert.equal(requests.filter(r => ['save','publish','assign'].includes(r.op)).length, writesBeforeExample);
            await page.locator('[data-act="new"]').first().click();
            assert.ok(await page.locator('[data-gallery-frame]').count() > 0);
            for (const group of ['Editorial','Retail']) {
                await page.locator(`[data-style-group="${group}"]`).click();
                assert.equal(await page.locator('[data-gallery-frame]').count(), 6);
            }
            await page.locator('[data-event="sales_email_order_template"]').check();
            assert.equal(await page.locator('[data-act="start-ai"]').isVisible(), true);
            await page.locator('[data-event="sales_email_order_guest_template"]').check();
            assert.equal(await page.locator('[data-act="start-ai"]').isVisible(), false);
            await page.locator('[data-event="sales_email_order_guest_template"]').uncheck();
            await page.locator('[data-act="start-ai"]').click();
            await page.getByRole('heading', {name:'Writing and design assistant'}).waitFor();
            await page.locator('dialog [data-act="close"]').first().click();
            await clickAction(page, '[data-act="back"]');
            await page.locator('dialog [data-act="leave"]').click();
            await page.locator('[data-act="new"]').first().click();
            await page.locator('[data-event="sales_email_order_template"]').check();
            await page.locator('dialog [data-act="accept"]').click();
            await page.locator('.ke-editor').waitFor();
            await clickAction(page, '[data-act="panel"][data-value="brand"]');
            await page.locator('[data-style-list]').selectOption('Editorial');
            assert.equal(await page.locator('[data-style-list]').inputValue(), 'Editorial');
            assert.equal(await page.locator('.ke-palettes [data-act="palette"]').count(), 6);
            await clickAction(page, '[data-act="panel"][data-value="block"]');
            assert.equal(await page.locator('.ke-editor').getAttribute('data-editor-level'), 'basic');
            await page.locator('[data-act="editor-level"][data-value="advanced"]').click();
            assert.equal(await page.locator('.ke-editor').getAttribute('data-editor-level'), 'advanced');
            await clickAction(page, '[data-act="test-sample"]');
            await page.getByRole('heading', {name:'Send a sample'}).waitFor();
            assert.ok(await page.locator('dialog [data-pdf] option').count() > 1);
            await page.locator('dialog [data-pdf]').selectOption('invoice');
            await page.locator('dialog [data-field="recipient"]').fill('reader@example.com');
            await page.locator('dialog [data-act="accept"]').click();
            await page.getByText('Sample submitted to the mail transport.').waitFor();
            assert.equal(requests.filter(r=>r.op==='test').at(-1).payload.sample_pdf,'invoice');
            assert.equal(requests.filter(r=>r.op==='test').at(-1).payload.email,'reader@example.com');
            await clickAction(page, '[data-act="pixel-diff"]');
            const pngs = await page.evaluate(() => [false,true].map(changed => {
                const canvas = document.createElement('canvas'); canvas.width=2; canvas.height=2;
                const ctx=canvas.getContext('2d'); ctx.fillStyle='white'; ctx.fillRect(0,0,2,2);
                if(changed) {ctx.fillStyle='black'; ctx.fillRect(0,0,1,1);}
                return canvas.toDataURL('image/png').split(',')[1];
            }));
            for (const [index,key] of ['old','new'].entries()) await page.locator(`[data-capture="${key}"]`).setInputFiles({name:`${key}.png`,mimeType:'image/png',buffer:Buffer.from(pngs[index],'base64')});
            await page.locator('dialog [data-act="accept"]').click();
            await page.getByText('1 changed pixels · 25.000% · 2 × 2').waitFor();
            await page.locator('dialog [data-act="close"]').first().click();
            await clickAction(page, '[data-act="save"]');
            await page.getByText('Draft saved.').waitFor();
            assert.equal(version > 0, true);
            const publishRequests = requests.filter(r => ['publish','assign'].includes(r.op)).length;
            await clickAction(page, '[data-act="publish-menu"]');
            await page.getByRole('heading', {name:'Publish this revision'}).waitFor();
            await page.getByRole('heading', {name:'Spam risk · Moderate · 38/100'}).waitFor();
            assert.equal(await page.locator('dialog').getByText('Preview checks passed.').count(), 0);
            assert.equal(await page.locator('[name="ke-publish-mode"][value="publish"]').isChecked(), true);
            await page.locator('[name="ke-publish-mode"][value="assign"]').check();
            assert.match(await page.locator('dialog [data-act="accept"]').innerText(), /Publish and assign/);
            await page.keyboard.press('Escape');
            assert.equal(requests.filter(r => ['publish','assign'].includes(r.op)).length, publishRequests);
            const orderItems = page.locator('[data-act="add"][data-value="sales-items"]');
            await orderItems.locator('xpath=ancestor::details').locator('summary').click();
            assert.equal(await orderItems.isEnabled(), true);
            await orderItems.click();
            assert.equal(await orderItems.isDisabled(), true, 'An order section cannot be inserted twice');
            await clickAction(page, '[data-act="undo"]');
            assert.equal(await orderItems.isEnabled(), true);
            await clickAction(page, '[data-act="team-board"]');
            await page.getByRole('heading', {name:'Team workspace'}).waitFor();
            await page.getByText('No discussion yet.').waitFor();
            await page.locator('dialog [data-field="body"]').fill('Review the heading');
            await page.locator('dialog [data-field="assignee-search"]').fill('Morgan');
            await page.locator('dialog [data-field="assignee-search"]').press('Enter');
            await page.locator('dialog [data-field="assignee"] option').filter({hasText:'Morgan Lee'}).waitFor({state:'attached'});
            assert.equal(await page.locator('dialog [data-field="body"]').inputValue(), 'Review the heading');
            await page.locator('dialog [data-field="assignee"]').selectOption('7');
            await page.locator('dialog [data-act="close"]').first().click();
            await clickAction(page, '[data-act="writing"]');
            await page.getByRole('heading', {name:'Writing and design assistant'}).waitFor();
            await page.locator('dialog [data-field="ai-mode"]').selectOption('copy');
            await page.locator('dialog [data-field="brief"]').fill('A friendly order update');
            await page.locator('dialog [data-field="consent"]').check();
            await page.locator('dialog [data-act="accept"]').click();
            await page.getByRole('heading', {name:'Review suggestion'}).waitFor();
            await page.getByText('Example heading').waitFor();
            await page.locator('dialog [data-act="close"]').first().click();
            // Generation is reviewed before it can change the draft; applying is one undo step.
            const openGenerator = async () => {
                await clickAction(page, '[data-act="writing"]');
                await page.getByRole('heading', {name:'Writing and design assistant'}).waitFor();
                await page.locator('dialog [data-field="brief"]').fill('A friendly order update');
            };
            const generatedBefore = requests.filter(r => r.op === 'assistance_template').length;
            const savesBeforeGeneration = requests.filter(r => r.op === 'save').length;
            await openGenerator();
            await page.locator('dialog [data-act="accept"]').click();
            assert.equal(requests.filter(r => r.op === 'assistance_template').length, generatedBefore, 'Consent is required before generation');
            await page.locator('dialog [data-field="consent"]').check();
            await page.locator('dialog [data-act="accept"]').click();
            await page.getByRole('heading', {name:'Review generated email'}).waitFor();
            assert.equal(await page.locator('dialog [data-ai-preview]').count(), 1);
            await page.getByRole('button', {name:'Edit description'}).click();
            assert.equal(await page.locator('dialog [data-field="brief"]').inputValue(), 'A friendly order update');
            assert.equal(await page.locator('dialog [data-field="consent"]').isChecked(), false);
            await page.locator('dialog [data-field="consent"]').check();
            await page.locator('dialog [data-act="accept"]').click();
            await page.getByRole('heading', {name:'Review generated email'}).waitFor();
            await page.locator('dialog [data-act="close"]').first().click();
            assert.equal(requests.filter(r => r.op === 'save').length, savesBeforeGeneration, 'Canceling generation does not save');
            assert.equal(await page.frameLocator('iframe').first().getByText('Generated example').count(), 0);
            await openGenerator();
            const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/aWQAAAAASUVORK5CYII=', 'base64');
            await page.locator('dialog [data-field="consent"]').check();
            await page.locator('dialog [data-ai-image]').setInputFiles({name:'example.png',mimeType:'image/png',buffer:png});
            assert.equal(await page.locator('dialog [data-field="consent"]').isChecked(), false);
            await page.locator('dialog [data-field="consent"]').check();
            await page.locator('dialog [data-act="accept"]').click();
            await page.getByRole('heading', {name:'Review generated email'}).waitFor();
            assert.equal(requests.filter(r => r.op === 'assistance_template').at(-1).payload.screenshot, true);
            assert.equal(requests.filter(r => r.op === 'assistance_template').at(-1).hasAsset, true);
            await page.locator('dialog [data-act="accept"]').click();
            await page.frameLocator('iframe').first().getByText('Generated example').waitFor();
            await clickAction(page, '[data-act="undo"]');
            await page.frameLocator('iframe').first().getByText('Generated example').waitFor({state:'detached'});
            assert.equal(await page.locator('iframe').count(), 1);
            const frame = page.frameLocator('iframe').first();
            const text = frame.locator('[data-kk-row]').filter({has:frame.locator('[data-kk-edit="text"]')}).filter({hasNot:frame.locator('img')}).locator('[data-kk-edit="text"]').filter({hasText: /\S/}).first();
            await text.waitFor();
            // Saving while an inline edit is active must include the latest typed text.
            await text.click();
            await text.fill('Saved while typing');
            // Exercise nested formatting through the real contenteditable serialization path.
            await text.evaluate(el => {
                el.innerHTML = '<strong>Saved <em>while typing</em></strong>';
                el.dispatchEvent(new Event('input', {bubbles:true}));
            });
            const priorVersion = version;
            await clickAction(page, '[data-act="save"]');
            for (let attempt = 0; version === priorVersion && attempt < 100; attempt++) await page.waitForTimeout(50);
            assert.ok(version > priorVersion, 'Saving an active inline edit must complete');
            assert.equal(requests.filter(r => r.op === 'save').at(-1).payload.response, 'record');
            assert.ok(JSON.stringify(doc.design).includes('<strong>Saved <em>while typing</em></strong>'));
            const original = 'Saved while typing';
            await clickAction(page, '[data-act="library"]');
            await page.getByRole('heading', {name:'Asset library'}).waitFor();
            await page.locator('[data-asset-search]').fill('example');
            await page.getByText('No matching assets.', {exact:false}).waitFor();
            await page.locator('dialog [data-act="brand-wizard"]').click();
            await page.getByRole('heading', {name:'Brand Kit setup'}).waitFor();
            assert.equal(await page.locator('dialog [data-field="light"]').inputValue(), '@logo');
            await page.locator('dialog [data-act="close"]').first().click();
            const toolbarBounds = await frame.locator('.kk-context').first().evaluate(el => ({right:el.getBoundingClientRect().right, width:el.ownerDocument.documentElement.clientWidth}));
            assert.ok(toolbarBounds.right <= toolbarBounds.width, 'Selected block controls must fit within the preview');
            if (process.env.SCREENSHOT_DIR) await page.screenshot({path:path.join(process.env.SCREENSHOT_DIR, `workspace-${width}.png`)});
            await clickAction(page, '[data-act="health"]');
            await page.getByRole('heading', {name:'Email health check'}).waitFor();
            await page.getByRole('heading', {name:'Spam risk · Moderate · 38/100'}).waitFor();
            assert.equal(await page.locator('dialog').getByText(/No (other )?issues found/).count(), 0);
            await page.getByText('Score breakdown').click();
            await page.getByText('Review the subject').waitFor();
            await page.getByText('Use sentence case.').waitFor();
            await page.locator('dialog [data-act="close"]').first().click();
            await clickAction(page, '[data-act="regression"]');
            await page.getByRole('heading', {name:'Rendering baseline'}).waitFor();
            const baselineCount = requests.filter(r => r.op === 'baseline').length;
            const baselineGate = hold('baseline');
            await page.locator('dialog [data-act="accept"]').dblclick();
            await baselineGate.arrived;
            assert.equal(requests.filter(r => r.op === 'baseline').length, baselineCount + 1, 'Double confirmation sends one request');
            baselineGate.release();
            await page.getByText('Reference render saved.').waitFor();
            assert.equal(requests.filter(r => r.op === 'baseline').length, baselineCount + 1, 'Confirmation remains single after completion');
            await clickAction(page, '[data-act="dynamic-variables"]');
            await page.getByRole('heading', {name:'Variables for this event'}).waitFor();
            await page.locator('dialog [data-dynamic-field="query"]').fill('greeting');
            await page.getByText('[[kk_global.greeting]]').waitFor();
            await page.locator('dialog [data-act="close"]').first().click();
            await clickAction(page, '[data-act="smart-conditions"]');
            await page.getByRole('heading', {name:'Smart conditions'}).waitFor();
            await page.locator('dialog [data-act="close"]').first().click();
            await clickAction(page, '[data-act="dual"]');
            await page.getByRole('heading', {name:'Compare screens'}).waitFor();
            assert.equal(await page.locator('dialog iframe').count(), 2);
            await page.locator('dialog [data-act="close"]').first().click();
            await clickAction(page, '[data-act="translate"]');
            await page.getByRole('heading', {name:'Translation Center'}).waitFor();
            assert.equal(await page.locator('[data-locale="2"]').count(), 1);
            await page.locator('[data-locale="2"]').check();
            await page.locator('dialog [data-act="accept"]').click();
            await page.getByRole('heading', {name:'Translate side by side'}).waitFor();
            await page.locator('dialog [data-field="consent"]').check();
            await page.locator('dialog [data-act="auto-translate"]').click();
            await page.waitForFunction(() => document.querySelector('[data-to="0"]')?.value === 'Commande actualisée');
            assert.deepEqual(requests.filter(r=>r.op==='assistance_translate').at(-1).payload.fields,['Order update']);
            await page.locator('dialog [data-act="close"]').first().click();
            await clickAction(page, '[data-act="workflow"]');
            await page.getByRole('heading', {name:'Review and publication'}).waitFor();
            assert.equal(await page.locator('[data-act="transition"][data-value="review"]').count(), 1);
            await page.locator('dialog [data-act="close"]').first().click();
            await page.locator('[data-find-block]').fill('unlikely search phrase');
            await page.locator('[data-find-block]').fill('');
            await page.locator('.ke-layer').first().click({button:'right'});
            await clickAction(page, '[data-act="block-copy"]');
            await page.getByText('Block copied. Paste it into any open design.').waitFor();
            await text.click();
            await text.evaluate(el => { el.innerHTML = '<strong>Edited synthetic text</strong>'; el.dispatchEvent(new Event('input', {bubbles:true})); });
            assert.equal(await page.locator('[data-act="save"]').isEnabled(), true);
            const validation = hold('validate', payload => JSON.stringify(payload).includes('Edited synthetic text'));
            await text.press('Control+Enter');
            await validation.arrived;
            await clickAction(page, '[data-act="undo"]');
            validation.release();
            try {
                await frame.locator('[data-kk-edit="text"]').filter({hasText:original}).first().waitFor({timeout:5000});
            } catch (error) {
                console.error('Undo diagnostics:', JSON.stringify({
                    previewBlocks: requests.filter(r => r.op === 'preview').at(-1)?.payload.document.design.blocks.slice(0, 2),
                    frame: await frame.locator('body').evaluate(body => ({text:body.innerText, active:body.ownerDocument.activeElement?.outerHTML,
                        nodes:[...body.querySelectorAll('[data-kk-edit], [contenteditable], [data-state]')].map(el => el.outerHTML)})), errors
                }));
                throw error;
            }
            await clickAction(page, '[data-act="redo"]');
            await frame.locator('[data-kk-edit="text"]').filter({hasText:'Edited synthetic text'}).first().waitFor();
            await clickAction(page, '[data-act="undo"]');
            await frame.locator('[data-kk-edit="text"]').filter({hasText:original}).first().waitFor();
            // A stale preview toolbar must not act on the block now occupying its old index.
            const staleRow = frame.locator('[data-kk-row="1"]');
            await staleRow.click();
            const movePreview = hold('preview');
            await staleRow.getByRole('button', {name:'Move down'}).click();
            await movePreview.arrived;
            const movedBlocks = structuredClone(requests.filter(r => r.op === 'preview').at(-1).payload.document.design.blocks);
            const staleRemove = staleRow.getByRole('button', {name:'Remove block'});
            if (await staleRemove.isVisible() && await staleRemove.isEnabled()) await staleRemove.click();
            movePreview.release();
            await clickAction(page, '[data-act="save"]');
            await page.getByText('Draft saved.').waitFor();
            assert.deepEqual(doc.design.blocks, movedBlocks, 'Stale preview controls must not remove another block');
            await frame.locator('[data-kk-edit="text"]').filter({hasText:original}).first().waitFor();
            await page.locator('[data-act="panel"][data-value="files"]').click();
            assert.equal(await page.locator('.ke-inspector').getByText(/attachment/i).count() > 0, true);
            let chooser = page.waitForEvent('filechooser');
            await clickAction(page, '[data-act="attachment-add"]');
            await (await chooser).setFiles({name:'leaflet.txt', mimeType:'text/plain', buffer:Buffer.from('Example')});
            const enabled = page.locator('[data-field="attachment.0.enabled"]');
            await enabled.waitFor();
            await enabled.uncheck();
            assert.equal(await page.locator('[data-field="attachment.0.enabled"]').isChecked(), false);
            await clickAction(page, '[data-act="forecast"]');
            await page.locator('dialog [data-act="accept"]').click();
            await page.getByText('Matches sample order').waitFor();
            await page.locator('dialog [data-act="close"]').first().click();
            await clickAction(page, '[data-act="undo"]');
            await clickAction(page, '[data-act="undo"]');
            await clickAction(page, '[data-act="history"]');
            await page.locator('dialog [data-act="compare"]').first().click();
            await page.getByRole('heading', {name:'Compare revisions'}).waitFor();
            assert.equal(await page.locator('dialog iframe').count(), 2);
            await page.locator('dialog [data-act="close"]').first().click();
            const editable = frame.locator('[data-kk-edit="text"]').filter({hasText: original}).first();
            await editable.click();
            await editable.fill('Changed for comparison');
            const comparisonPreview = page.waitForResponse(r => r.request().postData()?.includes('Changed for comparison'));
            await frame.locator('[contenteditable]').press('Control+Enter');
            await comparisonPreview;
            await clickAction(page, '[data-act="history"]');
            await page.locator('dialog [data-act="compare"]').first().click();
            await page.locator('dialog [data-field="content"]').check();
            await page.locator('dialog [data-act="accept"]').click();
            await frame.locator('[data-kk-edit="text"]').filter({hasText: original}).first().waitFor();
            await clickAction(page, '[data-act="undo"]');
            await frame.locator('[data-kk-edit="text"]').filter({hasText: 'Changed for comparison'}).first().waitFor();
            await clickAction(page, '[data-act="undo"]');
            await page.locator('.ke-layer').filter({hasText:events.sales_email_order_template.label}).click();
            await page.getByText('Sales content', {exact:true}).click();
            await page.locator('[data-sales="section.shipping"]').uncheck();
            assert.equal(await page.locator('[data-sales="section.shipping"]').isChecked(), false);
            await clickAction(page, '[data-act="undo"]');
            await page.getByText('Sales content', {exact:true}).click();
            assert.equal(await page.locator('[data-sales="section.shipping"]').isChecked(), true);
            await clickAction(page, '[data-act="add"][data-value="image"]');
            await frame.locator('[data-kk-row] img').last().click();
            await page.getByRole('heading', {name:'Change image'}).waitFor();
            chooser = page.waitForEvent('filechooser');
            await page.locator('dialog [data-act="image"]').click();
            await (await chooser).setFiles({name:'image.png', mimeType:'image/png', buffer:Buffer.from('synthetic image')});
            await page.waitForFunction(() => document.querySelector('[data-field="image.src"]')?.value === 'https://example.com/image.png');
            await page.locator('[data-field="image.text"]').fill('Example alt text');
            await page.locator('dialog [data-act="accept"]').click();
            await clickAction(page, '[data-act="undo"]');
            await clickAction(page, '[data-act="undo"]');
            assert.equal(await page.locator('.ke-work').evaluate(el => getComputedStyle(el).display), 'grid');
            const overflow = await page.evaluate(() => ({document: document.documentElement.scrollWidth - innerWidth, editor: document.querySelector('.ke-editor').scrollWidth - document.querySelector('.ke-editor').clientWidth}));
            assert.equal(overflow.document, 0);
            assert.equal(overflow.editor, 0);
            if (rendered && process.env.SCREENSHOT_DIR) {
                await page.evaluate(() => fetch('/visual'));
                await clickAction(page, '[data-act="add"][data-value="image"]');
                const visualPreview = page.waitForResponse(r => r.url().endsWith('/api') && r.request().postData()?.includes('name="operation"\r\n\r\npreview')) ;
                await clickAction(page, '[data-act="undo"]');
                await visualPreview;
                await page.screenshot({path:path.join(process.env.SCREENSHOT_DIR, `editor-${width}.png`)});
                await page.locator('[data-act="mode"][data-value="mobile"]').click();
                await page.screenshot({path:path.join(process.env.SCREENSHOT_DIR, `mobile-${width}.png`)});
                await clickAction(page, '[data-act="scenarios"]');
                await page.getByRole('heading', {name:'Test small screens'}).waitFor();
                const proofs = page.locator('dialog iframe');
                assert.equal(await proofs.count(), 3);
                const proofFrames = await Promise.all((await proofs.all()).map(el => el.contentFrame()));
                const proofText = await Promise.all(proofFrames.map(f => f.locator('body').innerText()));
                assert.match(proofText[1], /Alexandra Victoria Montgomery/);
                assert.notEqual(proofText[0], proofText[1]);
                assert.notEqual(proofText[0], proofText[2]);
                assert.equal(await proofFrames[2].locator('img[src]').count(), 0);
                const orderCells = proofFrames[0].locator('.order-details > tbody > tr > td');
                assert.ok(await orderCells.count() > 0, 'Order details must be present in the sample');
                for (const cell of await orderCells.all()) assert.equal(await cell.evaluate(el => getComputedStyle(el).display), 'block');
                const normalDetails = await proofFrames[0].locator('.order-details').innerText();
                const minimalDetails = await proofFrames[2].locator('.order-details').innerText();
                assert.match(normalDetails, /Shipping Info/);
                assert.doesNotMatch(minimalDetails, /Shipping Info|Shipping Method/);
                await page.screenshot({path:path.join(process.env.SCREENSHOT_DIR, `screens-${width}.png`)});
                await page.locator('dialog [data-act="close"]').first().click();
                visual = false;
            }
            console.log(`${width}px: created and saved synthetic draft; preview iframe present; overflow ${JSON.stringify(overflow)}`);
            assert.deepEqual(errors, []);
            await clickAction(page, '[data-act="back"]');
            await page.locator('[data-act="open"]').first().click();
            await page.locator('.ke-editor').waitFor();
            assert.equal(await page.locator('.ke-editor').getAttribute('data-editor-level'), 'advanced', 'Editor level persists after reopening');
            await page.frameLocator('iframe').first().locator('[data-kk-edit="text"]').filter({hasText:'Saved while typing'}).first().waitFor();
            const recoveryText = page.frameLocator('iframe').first().locator('[data-kk-edit="text"]').filter({hasText:'Saved while typing'}).first();
            await recoveryText.click();
            await recoveryText.fill('Recovered local edit');
            const pendingPreview = hold('preview', payload => JSON.stringify(payload).includes('Recovered local edit'));
            await page.frameLocator('iframe').first().locator('[contenteditable]').press('Control+Enter');
            await page.waitForFunction(() => Object.keys(localStorage).some(k => k.startsWith('kramkit.email.recovery.') && localStorage[k].includes('Recovered local edit')));
            await pendingPreview.arrived;
            await page.reload();
            pendingPreview.release();
            await initialize([{...doc, updated:'2026-01-01 00:00:00'}, {...doc,id:2,name:'Destination draft',updated:'2026-01-01 00:00:00'}]);
            await clickAction(page, '[data-act="resume"]');
            await page.getByRole('heading', {name:'Recover last local draft'}).waitFor();
            await page.locator('dialog [data-act="accept"]').click();
            await page.frameLocator('iframe').first().locator('[data-kk-edit="text"]').filter({hasText:'Recovered local edit'}).waitFor();
            assert.equal(await page.locator('.ke-editor').getAttribute('data-editor-level'), 'advanced', 'Editor level persists after reload');
            assert.equal(await page.locator('[data-act="save"]').isEnabled(), true, 'Recovered copy must be saveable immediately');
            await clickAction(page, '[data-act="back"]');
            await page.getByRole('heading', {name:'Save before leaving?'}).waitFor();
            await page.locator('dialog [data-act="accept"]').click();
            await page.getByText('Draft saved.').waitFor();
            await clickAction(page, '[data-act="file-matrix"]');
            await page.getByRole('heading', {name:'Attachment matrix'}).waitFor();
            await page.locator('[data-destination="2"]').check();
            await page.locator('dialog [data-act="accept"]').click();
            await page.getByRole('heading', {name:'Review attachment changes'}).waitFor();
            await page.getByText('After · leaflet.txt').waitFor();
            assert.equal(requests.filter(r=>r.op==='matrix_plan').at(-1).payload.targets[0].id,2);
            await page.locator('dialog [data-act="close"]').first().click();
            await clickAction(page, '[data-act="delivery"]');
            await page.getByRole('heading', {name:'Email delivery'}).waitFor();
            await page.getByText('No matching deliveries.').waitFor();
            await page.locator('dialog [data-act="close"]').first().click();
            await page.locator('[data-act="zip"]').first().locator('xpath=ancestor::details[not(@open)]').last().locator(':scope > summary').click();
            chooser = page.waitForEvent('filechooser');
            await page.locator('[data-act="zip"]').first().click();
            await (await chooser).setFiles({name:'example.zip', mimeType:'application/zip', buffer:Buffer.from('synthetic')});
            await page.getByRole('heading', {name:'Review design package'}).waitFor();
            assert.equal(await page.getByText('leaflet.txt').count(), 1);
            await page.locator('dialog [data-act="close"]').first().click();
            await clickAction(page, '[data-act="migration"]');
            await page.locator('[data-candidate]').selectOption('1');
            await page.locator('dialog [data-act="accept"]').click();
            await page.getByRole('heading', {name:'Review conversion'}).waitFor();
            assert.equal(await page.locator('dialog iframe').count(), 2);
            console.log(`${width}px: inline edit/apply/undo, attachments, compare, ZIP inspection and migration review passed`);
            await page.locator('dialog [data-act="close"]').first().click();
            await page.locator('[data-act="new"]').first().click();
            await page.locator('[data-event="design_email_footer_template"]').check();
            await page.locator('dialog [data-act="accept"]').click();
            await page.locator('.ke-editor').waitFor();
            await page.locator('[data-act="editor-level"][data-value="advanced"]').click();
            assert.equal(await page.locator('[data-act="panel"][data-value="files"]').count(), 0);
            assert.equal(await page.locator('[data-act="source-edit"]').count(), 0);
            for (const type of ['native','sales-items','sales-totals','products','coupon','review','order-timeline'])
                assert.equal(await page.locator(`[data-act="add"][data-value="${type}"]`).count(), 0, `${type} must be excluded from a shared footer`);
            assert.equal(await page.locator('[data-act="add"][data-value="heading"]').isEnabled(), true);
            await page.locator('[data-act="add"][data-value="heading"]').click();
            await page.locator('.ke-tabs [data-act="panel"][data-value="message"]').click();
            assert.equal(await page.locator('[data-field="design.subject"]').count(), 0);
            await clickAction(page, '[data-act="dynamic-variables"]');
            await page.getByText('[[kk_global.greeting]]').waitFor();
            await page.locator('dialog [data-act="close"]').first().click();
            console.log(`${width}px: shared footer restrictions and global variables passed`);
            await page.close();
        }
        // Exercise pagination and bulk selection with more designs than the selection limit.
        const libraryPage = await browser.newPage({viewport:{width:1440,height:900}});
        await libraryPage.goto(`http://127.0.0.1:${server.address().port}/`);
        await libraryPage.evaluate(({sources, events}) => {
            const modules = {'mage/translate': text => text, 'mage/cookies': {}};
            function load(name) {
                if (Object.hasOwn(modules, name)) return modules[name];
                let result;
                new Function('define', sources[name.replace(/^\.\//, '')])((deps, factory) => { result = factory(...deps.map(load)); });
                return modules[name] = result;
            }
            const list = Array.from({length:65}, (_, i) => ({id:i+1, name:`Design ${String(i+1).padStart(2,'0')}`,
                source:'sales_email_order_template', store_id:1, scope:'stores', version:1, published:0,
                assigned:false, workflow:i < 3 ? 'scheduled' : 'draft', updated:'2026-01-01 00:00:00'}));
            window.FORM_KEY = 'test';
            load('./studio')({url:'/api', admin:1, stores:[{id:1,name:'Example store',locale:'en_US'}], events, list,
                can:{upload:true,publish:true,delete:true,transfer:true,migrate:true,library:true,dynamic:true,approve:true,schedule:true,delivery:true,test:true,team:true,assistance:true}}, document.querySelector('#root'));
        }, {sources, events});
        if (process.env.SCREENSHOT_DIR) await libraryPage.screenshot({path:path.join(process.env.SCREENSHOT_DIR, 'library.png')});
        await libraryPage.locator('[data-act="favorite"][data-value="1"]').click();
        await libraryPage.locator('[data-act="favorites"]').click();
        assert.equal(await libraryPage.locator('[data-select]').count(), 1);
        await libraryPage.locator('[data-act="favorites"]').click();
        await libraryPage.locator('[data-query]').fill('Mountain parcel');
        await libraryPage.locator('[data-query]').press('Enter');
        await libraryPage.getByText('Including saved subjects and email text').waitFor();
        assert.equal(await libraryPage.locator('[data-select]').count(), 1);
        await libraryPage.locator('[data-act="save-view"]').click();
        await libraryPage.locator('[data-field="view-name"]').fill('Parcel search');
        await libraryPage.locator('dialog [data-act="accept"]').click();
        assert.equal(await libraryPage.locator('[data-view] option').count(), 2);
        await libraryPage.locator('[data-act="clear-filters"]').click();
        await libraryPage.locator('[data-view]').selectOption('0');
        await libraryPage.getByText('Including saved subjects and email text').waitFor();
        assert.equal(await libraryPage.locator('[data-select]').count(), 1);
        await libraryPage.locator('[data-act="clear-filters"]').click();
        assert.equal(await libraryPage.locator('[data-select]').count(), 20);
        await libraryPage.locator('[data-all]').check();
        assert.equal(await libraryPage.locator('[data-select]:checked').count(), 20);
        await libraryPage.locator('[data-act="page-next"]').click();
        assert.equal(await libraryPage.locator('[data-select]:checked').count(), 0, 'Select all applies only to the current page');
        await libraryPage.locator('[data-all]').check();
        await libraryPage.locator('[data-act="page-next"]').click();
        await libraryPage.locator('[data-all]').check();
        await libraryPage.locator('[data-act="page-next"]').click();
        assert.equal(await libraryPage.locator('[data-all]').isDisabled(), true, 'Selection cannot exceed 60 designs');
        await libraryPage.locator('[data-act="page-prev"]').focus();
        await libraryPage.keyboard.press('Enter');
        assert.equal(await libraryPage.locator('[data-select]').count(), 20);
        await libraryPage.locator('[data-status]').selectOption('scheduled');
        assert.equal(await libraryPage.locator('[data-select]').count(), 3);
        await libraryPage.locator('[data-act="clear-filters"]').click();
        assert.equal(await libraryPage.locator('[data-status]').inputValue(), '');
        assert.equal(await libraryPage.locator('[data-select]').count(), 20);
        await libraryPage.setViewportSize({width:768,height:900});
        await libraryPage.locator('.ke-thumb').first().waitFor();
        assert.equal(await libraryPage.evaluate(() => document.documentElement.scrollWidth - innerWidth), 0);
        assert.ok(await libraryPage.locator('.ke-table-wrap').evaluate(el => el.scrollWidth >= el.clientWidth));
        await libraryPage.close();
        console.log('Large library: pagination, selection limit, workflow filtering and keyboard passed');
    } finally { if (gate) { const pending = gate.pending; gate = null; pending.forEach(send => send()); } await browser.close(); await new Promise(resolve => server.close(resolve)); }
})().catch(error => { console.error(error); server.close(); process.exitCode = 1; });

define(["./tools","./canvas","mage/translate"], function (ui, canvas, $t) {
    'use strict';
    const {escape: e, t, clone, button: btn} = ui;
    const sections = {
        inbox: ['Subject and inbox text', ['subject', 'preheader', 'campaign']],
        theme: ['Theme', ['theme']],
        content: ['Blocks and sales layout', ['blocks']],
        delivery: ['Delivery and files', ['mail']]
    };
    const part = (doc, key) => (key === 'mail' ? doc : doc.design);
    const changed = (a, b) => JSON.stringify(a) !== JSON.stringify(b);
    const proof = (title, preview) => `<section><div class="ke-line"><strong>${e(title)}</strong>
        <span class="ke-badge">${(preview.bytes / 1024).toFixed(1)} KB</span></div>
        <p>${e(preview.subject)}</p><iframe class="ke-proof" title="${e(title)}" sandbox="allow-same-origin" referrerpolicy="no-referrer"></iframe>
        <small data-fit></small><small>${e(preview.warnings.join(' '))}</small></section>`;

    function mount(dialog, previews) {
        const frames = Array.from(dialog.querySelectorAll('iframe'));
        frames.forEach((frame, i) => {
            canvas.show(frame, previews[i].html, null, i === 2);
            frame.addEventListener('load', () => {
                const doc = frame.contentDocument;
                if (!doc) return;
                const width = doc.documentElement.clientWidth;
                const excess = doc.documentElement.scrollWidth - width;
                const missing = Array.from(doc.images).filter(image => !image.alt.trim()).length;
                frame.nextElementSibling.textContent = `${width} px · ` +
                    (excess > 1 ? `${$t('Horizontal overflow')} +${excess} px` : $t('Fits width')) +
                    (missing ? ` · ${missing} ${$t('images without alternative text')}` : '');
                if (excess > 1 || missing) frame.nextElementSibling.classList.add('ke-attention');
            }, {once: true});
        });
    }

    async function scenarios({api, state, dialog, modal}) {
        const previews = [];
        for (const scenario of ['normal', 'long', 'minimal']) {
            previews.push(await api('preview', {document: state.doc, scenario}));
        }
        const titles = ['Standard', 'Long names and addresses', 'Optional data and images off'];
        modal('Test small screens', `<p>${t('Compare synthetic examples at phone widths. Width checks use this browser. Check important links and readable fallback text in every version.')}</p>
            <div class="ke-proofs ke-stress">${previews.map((p, i) => proof($t(titles[i]), p)).join('')}</div>`);
        mount(dialog, previews);
    }

    async function compare({api, state, dialog, modal, remember, refresh}, revision) {
        const current = state.doc;
        const prior = (await api('load', {id: current.id, revision})).document;
        const previews = [await api('preview', {document: prior}), await api('preview', {document: current})];
        const diff = Object.entries(sections).filter(([, [, keys]]) =>
            keys.some(key => changed(part(prior, key)[key], part(current, key)[key])));
        const labels = diff.map(([id, [label]]) => ui.check(label, id, false)).join('');
        const before = prior.design.blocks, after = current.design.blocks;
        const blocks = Array.from({length: Math.max(before.length, after.length)}, (_, i) => i)
            .filter(i => changed(before[i], after[i])).map(i => {
                const summary = block => !block ? '—' : `${$t(ui.events[block.type][0])} ${block.text || block.src || ''}`.trim();
                const fields = Object.keys({...before[i], ...after[i]}).filter(k => changed(before[i]?.[k], after[i]?.[k]));
                return `<li>#${i + 1} · ${e(summary(before[i]))} → ${e(summary(after[i]))}<small>${e(fields.join(', '))}</small></li>`;
            }).join('');
        modal('Compare revisions', `<div class="ke-proofs">${proof('v' + revision, previews[0])}${proof($t('Working draft'), previews[1])}</div>
            ${blocks ? `<details><summary>${t('Changed block positions')}</summary><ol>${blocks}</ol></details>` : ''}
            <h3>${t(diff.length ? 'Restore selected sections to the working draft' : 'No content changes')}</h3>
            <div class="ke-actions">${labels}</div>`, diff.length ? 'Restore selection' : '', async () => {
            const selected = diff.filter(([id]) => dialog.querySelector(`[data-field="${id}"]`).checked);
            if (!selected.length) throw new Error($t('Select a section to restore.'));
            remember();
            for (const [, [, keys]] of selected) {
                for (const key of keys) {
                    const value = part(prior, key)[key];
                    if (value === undefined) delete part(current, key)[key];
                    else part(current, key)[key] = clone(value);
                }
            }
            dialog.close();
            refresh();
        });
        mount(dialog, previews);
    }
    return {scenarios, compare};
});

define(["mage/translate", "./layout", "./rich", "./tools"], function ($t, layout, rich, ui) {
    'use strict';

    const tags = new Set(('style table tbody thead tfoot tr td th colgroup col caption div span p strong b i em ' +
        'a img center font hr br h1 h2 h3 h4 h5 h6 small sub sup u s del ol ul li blockquote pre code address').split(' '));
    const attrs = new Set(('style class lang dir role align valign width height cellpadding cellspacing border bgcolor ' +
        'colspan rowspan color size face alt aria-hidden data-kk-row data-kk-edit data-kk-lane').split(' '));
    const policy = `<meta http-equiv="Content-Security-Policy" content="default-src 'none'; script-src 'none'; img-src https: http: data:; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'"><meta name="referrer" content="no-referrer">`;
    const dragType = 'application/x-kramkit-block';
    const editor = `[data-kk-row] {cursor:pointer}
        [data-kk-row]>td {position:relative}
        [data-kk-row][aria-selected=true]>td {outline:2px solid #12937d;outline-offset:-2px}
        [data-kk-edit] {cursor:text;white-space:pre-wrap}
        [data-kk-edit]:empty::before {content:'＋';color:#10725e}
        [data-kk-edit]:hover,[data-kk-edit]:focus {outline:2px dashed #12937d;outline-offset:3px}
        [contenteditable] {box-shadow:0 0 0 4px #14ad8720;overflow-wrap:anywhere}
        img[data-editable] {cursor:zoom-in}
        [data-kk-empty]::before {content:attr(data-kk-empty);display:block;text-align:center;padding:12px 4px;
            color:#34544f;font:12px Arial,sans-serif;border:1px dashed #729591}
        [data-kk-drop="before"]>td {box-shadow:inset 0 4px #087968}
        [data-kk-drop="after"]>td {box-shadow:inset 0 -4px #087968}
        [data-kk-drop="inside"] {outline:3px solid #087968;outline-offset:-3px}
        .kk-context {display:none;position:absolute;inset-block-start:1px;inset-inline-end:1px;
            z-index:2;background:#163d3c;padding:2px;border-radius:4px;color:#fff;gap:2px}
        [aria-selected=true]>td>.kk-context {display:flex}
        .kk-context button {font:13px Arial,sans-serif;background:#163d3c;color:#fff;border:1px solid #88b8aa;
            min-width:21px;padding:2px 3px;border-radius:3px;cursor:pointer}
        .kk-context [draggable] {cursor:grab}
        .kk-rich {font:13px Arial,sans-serif;position:fixed;inset:auto 0 0;z-index:20;color:#162f2d;background:#f8fffc;
            border-top:2px solid #217c6d;box-shadow:0 -4px 20px #173a3829;text-align:start;padding:5px}
        .kk-rich-actions,.kk-rich-extra:not([hidden]) {display:flex;flex-wrap:wrap;gap:4px;align-items:center}
        .kk-rich-extra {padding-top:5px}
        .kk-rich-extra label {display:flex;gap:4px;align-items:center;flex-wrap:wrap}
        .kk-rich button,.kk-rich select,.kk-rich input,.kk-rich textarea {font:inherit;color:inherit;background:#fff;
            border:1px solid #87a7a1;border-radius:3px;min-height:26px;padding:2px 5px}
        .kk-rich button {cursor:pointer}
        .kk-rich textarea {box-sizing:border-box;width:100%;font-family:monospace}
        .kk-rich .kk-rich-color {display:inline-flex;align-items:center;gap:2px}
        .kk-rich-color input {width:27px;padding:1px}
        .kk-rich[aria-busy=true] {opacity:.75;cursor:progress;pointer-events:none}
        .kk-rich-status {font-weight:bold;padding:4px 2px;color:#9a3017}
        .kk-rich [data-rich=bold] {font-weight:bold}
        .kk-rich [data-rich=italic] {font-style:italic}
        .kk-rich [data-rich=underline] {text-decoration:underline}
        .kk-rich [data-rich=strikeThrough] {text-decoration:line-through}
        .kk-rich [data-rich=apply] {background:#163d3c;color:#fff;font-weight:bold}`;
    const clean = value => /url\s*\(|@import|expression\s*\(|[\\<]/i.test(value) ? '' : value;

    function markup(html, interactive, hideImages) {
        const fragment = document.createElement('template');
        // A template fragment drops the document body and its layout attributes.
        // Use an ordinary wrapper so the same sanitizer can preserve them.
        fragment.innerHTML = html.replace(/<body\b([^>]*)>/i, '<div$1>').replace(/<\/body\s*>/i, '</div>');
        for (const node of fragment.content.querySelectorAll('*')) {
            if (node.namespaceURI !== 'http://www.w3.org/1999/xhtml' || !tags.has(node.localName)) {
                node.remove();
                continue;
            }
            if (node.localName === 'style') node.textContent = clean(node.textContent);
            for (const {name, value} of Array.from(node.attributes)) {
                if (name === 'src' && node.localName === 'img' && !hideImages &&
                    /^(?:https?:\/\/|data:image\/(?:gif|jpe?g|png|webp);base64,)/i.test(value)) continue;
                if (!attrs.has(name) || (name === 'style' && !clean(value))) node.removeAttribute(name);
            }
        }
        const dir = /<body\b[^>]*\bdir=["']rtl["']/i.test(html) ? 'rtl' : 'ltr';
        return `<!doctype html><html dir="${dir}"><head>${policy}<style>body{margin:0}${interactive ? editor : ''}</style></head><body>${fragment.innerHTML}</body></html>`;
    }

    function alignToolbar(doc) {
        const tools = doc.querySelector('[data-kk-row][aria-selected=true]>td>.kk-context');
        if (!tools) return;
        tools.style.transform = '';
        const bounds = tools.getBoundingClientRect();
        const edge = doc.documentElement.clientWidth;
        const offset = Math.max(4 - bounds.left, Math.min(0, edge - bounds.right - 4));
        if (offset) tools.style.transform = 'translateX(' + offset + 'px)';
    }

    function select(frame, path, scroll = false) {
        const doc = frame.contentDocument;
        if (!doc) return;
        doc.querySelectorAll('[data-kk-row]').forEach(row => {
            const active = layout.same(row.dataset.kkRow, path);
            row.setAttribute('aria-selected', String(active));
            if (active && scroll) row.scrollIntoView({block: 'nearest'});
        });
        alignToolbar(doc);
    }

    function contextual(doc, row, hooks) {
        if (!hooks.context && !hooks.drop) return;
        const path = row.dataset.kkRow;
        const tools = doc.createElement('div');
        tools.className = 'kk-context';
        const actions = [
            ['drag', '⠿', 'Drag block'], ['up', '↑', 'Move up'], ['down', '↓', 'Move down'],
            ['duplicate', '⧉', 'Duplicate block'], ['remove', '×', 'Remove block']
        ];
        actions.forEach(([action, icon, label]) => {
            const button = doc.createElement('button');
            button.type = 'button';
            button.textContent = icon;
            button.title = $t(label);
            button.setAttribute('aria-label', $t(label));
            if (action === 'drag') {
                button.draggable = true;
                button.addEventListener('dragstart', event => {
                    if (!hooks.ready()) return event.preventDefault();
                    event.dataTransfer.effectAllowed = 'move';
                    event.dataTransfer.setData(dragType, JSON.stringify({act: 'pick', value: path}));
                    event.dataTransfer.setData('text/plain', path);
                });
            } else {
                button.addEventListener('click', event => {
                    event.stopPropagation();
                    if (hooks.ready()) hooks.settle(() => hooks.context?.(path, action));
                });
            }
            tools.append(button);
        });
        row.cells[0]?.append(tools);
    }

    function destination(target, clientY, hooks) {
        const lane = target.closest('[data-kk-lane]');
        const row = target.closest('[data-kk-row]');
        if (lane && (!row || row.contains(lane))) {
            const parts = lane.dataset.kkLane.split('.');
            const column = +parts.pop(), parent = parts.join('.');
            const units = hooks.block(parent)?.columns?.[column]?.blocks;
            if (units) return {node: lane, mark: 'inside', where: {parent, column, at: units.length}};
        }
        if (!row) return null;
        const rect = row.getBoundingClientRect();
        const after = clientY > rect.top + rect.height / 2;
        return {node: row, mark: after ? 'after' : 'before', where: layout.place(row.dataset.kkRow, after)};
    }

    function bindDrag(doc, hooks) {
        let marker;
        const clear = () => {
            marker?.removeAttribute('data-kk-drop');
            marker = null;
        };
        doc.addEventListener('dragover', event => {
            if (!hooks.drop || !hooks.ready() || !event.dataTransfer.types.includes(dragType)) return;
            const target = destination(event.target, event.clientY, hooks);
            if (!target?.where) return clear();
            event.preventDefault();
            if (marker !== target.node) clear();
            marker = target.node;
            marker.dataset.kkDrop = target.mark;
        });
        doc.addEventListener('dragleave', event => { if (!event.relatedTarget) clear(); });
        doc.addEventListener('dragend', clear);
        doc.addEventListener('drop', event => {
            event.preventDefault();
            clear();
            const target = destination(event.target, event.clientY, hooks);
            const payload = event.dataTransfer.getData(dragType);
            if (!payload || !target?.where || !hooks.drop) return;
            let source;
            try {
                source = JSON.parse(payload);
            } catch {
                return;
            }
            if (!['pick', 'add'].includes(source?.act) || typeof source.value !== 'string') return;
            if (source.act === 'add' && !Object.hasOwn(ui.events, source.value)) return;
            if (hooks.ready()) hooks.settle(() => hooks.drop(source, target.where));
        });
    }

    function bind(frame, hooks) {
        const doc = frame.contentDocument;
        if (!doc) return;
        for (const row of doc.querySelectorAll('[data-kk-row]')) {
            const path = row.dataset.kkRow;
            const block = hooks.block(path);
            if (!block) continue;
            row.tabIndex = 0;
            contextual(doc, row, hooks);
            if (block.type === 'image') {
                row.querySelectorAll('img').forEach(image => {
                    image.dataset.editable = '';
                    image.tabIndex = 0;
                    image.title = $t('Change image');
                });
            }
            for (const node of row.querySelectorAll('[data-kk-edit]')) {
                if (node.closest('[data-kk-row]') !== row) continue;
                const key = node.dataset.kkEdit;
                if (!/^(text|secondary|copy\.[0-9a-f]{16})$/.test(key) || block.type === 'image') continue;
                node.tabIndex = 0;
                node.title = $t('Edit text. Press Escape to cancel or Ctrl+Enter to apply.');
                const edit = async () => {
                    if (node.isContentEditable || !hooks.ready()) return;
                    if (!(await rich.finish(doc)) || !hooks.ready()) return;
                    hooks.pick(path);
                    const start = hooks.value(path, key);
                    if (start != null) rich.begin(node, hooks, path, key, start, rich.scope(block.type, key));
                };
                node.addEventListener('click', event => { event.stopPropagation(); event.preventDefault(); edit(); });
                node.addEventListener('keydown', event => {
                    if (event.key === 'Enter' && !node.isContentEditable) {
                        event.preventDefault();
                        edit();
                    }
                });
            }
            const activate = async target => {
                if (!hooks.ready() || target.closest('[data-kk-row]') !== row || target.closest('.kk-context')) return;
                if (!(await rich.finish(doc)) || !hooks.ready()) return;
                hooks.pick(path);
                if (target.closest('img[data-editable]')) hooks.image(path);
            };
            row.addEventListener('click', event => {
                if (!event.target.isContentEditable) event.preventDefault();
                activate(event.target);
            });
            row.addEventListener('keydown', event => {
                if ((event.target === row || event.target.matches('img[data-editable]')) && ['Enter', ' '].includes(event.key)) {
                    event.preventDefault();
                    activate(event.target);
                }
            });
        }
        doc.querySelectorAll('[data-kk-lane]').forEach(lane => {
            if (!lane.querySelector('[data-kk-row]')) lane.dataset.kkEmpty = $t('Drop a block here');
        });
        doc.addEventListener('contextmenu', event => {
            const row = event.target.closest('[data-kk-row]');
            if (row && !event.target.isContentEditable && hooks.ready()) hooks.menu(event, row.dataset.kkRow);
        });
        bindDrag(doc, hooks);
        const align = () => alignToolbar(doc);
        doc.defaultView.addEventListener('resize', align);
        doc.defaultView.addEventListener('scroll', align, {passive:true});
        doc.addEventListener('keydown', event => {
            if (rich.active(doc) || !(event.metaKey || event.ctrlKey)) return;
            if (event.key.toLowerCase() === 'z') { event.preventDefault(); hooks.undo(event.shiftKey); }
            if (event.key.toLowerCase() === 's') { event.preventDefault(); hooks.save(); }
        });
    }

    function show(frame, html, hooks = null, hideImages = false) {
        if (rich.active(frame.contentDocument)) return;
        const top = frame.contentWindow?.scrollY || 0;
        frame.onload = () => {
            if (!frame.isConnected || !frame.contentDocument) return;
            frame.contentWindow.scrollTo(0, top);
            if (hooks) {
                bind(frame, hooks);
                select(frame, hooks.index());
            }
        };
        frame.srcdoc = markup(html, !!hooks, hideImages);
    }

    const active = frame => rich.active(frame?.contentDocument);
    const finish = frame => rich.finish(frame?.contentDocument);
    const cancel = frame => rich.cancel(frame?.contentDocument);
    function edit(frame, path, key) {
        const row = Array.from(frame?.contentDocument?.querySelectorAll('[data-kk-row]') || [])
            .find(item => layout.same(item.dataset.kkRow, path));
        const node = Array.from(row?.querySelectorAll('[data-kk-edit]') || [])
            .find(item => item.dataset.kkEdit === key && item.closest('[data-kk-row]') === row);
        node?.scrollIntoView({block: 'nearest'});
        node?.click();
    }

    return {show, select, active, finish, cancel, edit, dragType};
});

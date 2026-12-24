define(['mage/translate', './tools'], function ($t, ui) {
    'use strict';

    const sessions = new WeakMap();
    const fonts = ['Arial', 'Georgia', 'Tahoma', 'Trebuchet MS', 'Verdana'];
    const sizes = [10, 13, 16, 18, 24, 32, 48];
    const inline = new Set(['strong', 'b', 'em', 'i', 'u', 's', 'span', 'br', 'a', 'img']);
    const flow = new Set(['p', 'div', 'ol', 'ul', 'li', 'blockquote']);
    const aliases = {strike: 's', del: 's', font: 'span'};
    const basicAddress = (value, image) => value.startsWith('https://') ||
        (image ? value === '@logo' || value.startsWith('@media/') :
            ['@store', '@account', '@tracking'].includes(value) || /^(mailto|tel):/.test(value));

    function scope(type, field) {
        if (!['text', 'secondary'].includes(field)) return '';
        if (field === 'secondary' && !['links', 'columns', 'brand', 'note'].includes(type)) return '';
        if (['text', 'columns', 'note'].includes(type)) return 'flow';
        if (['heading', 'products', 'brand'].includes(type)) return 'inline';
        return ['button', 'links'].includes(type) ? 'label' : '';
    }

    function hex(color) {
        if (/^#[0-9a-f]{6}$/i.test(color)) return color;
        const rgb = color.match(/^rgb\(\s*(\d{1,3}),\s*(\d{1,3}),\s*(\d{1,3})\s*\)$/);
        return rgb ? '#' + rgb.slice(1).map(n => (+n).toString(16).padStart(2, '0')).join('') : '';
    }

    function fragment(node, mode) {
        const children = Array.from(node.childNodes).map(child => serialize(child, mode));
        return children.join('').replace(/(?:<br\/>)+$/, '');
    }

    function serialize(node, mode) {
        const e = ui.escape;
        if (node.nodeType === 3) return e(node.data).replace(/\u00a0/g, '&nbsp;');
        if (node.nodeType !== 1) return '';
        const name = node.localName;
        const tag = aliases[name] || name;
        const get = key => node.getAttribute(key) || '';
        if (tag === 'br') return '<br/>';
        if (tag === 'img' && mode === 'flow') {
            const src = get('data-kk-source') || get('src');
            const width = get('width');
            return basicAddress(src, true) ? `<img src="${e(src)}" alt="${e(get('alt'))}"` +
                (/^\d+$/.test(width) ? ` width="${width}"` : '') + '/>' : e(get('alt'));
        }

        let content = Array.from(node.childNodes).map(child => serialize(child, mode)).join('');
        if (flow.has(tag) && mode !== 'flow') return (node.previousSibling ? '<br/>' : '') + content;
        if (!flow.has(tag) && !inline.has(tag)) return content;
        if (tag === 'a') {
            const href = get('href');
            return mode !== 'label' && basicAddress(href, false) ? `<a href="${e(href)}">${content}</a>` : content;
        }
        const styles = [];
        const color = hex(node.style.color || get('color'));
        const font = (node.style.fontFamily || get('face')).replace(/^["']|["']$/g, '');
        const size = sizes[Number(get('size')) - 1] || parseInt(node.style.fontSize, 10);
        const align = node.style.textAlign || get('align');
        if (color) styles.push('color:' + color);
        if (fonts.includes(font)) styles.push('font-family:' + font);
        if (size >= 10 && size <= 60) styles.push('font-size:' + size + 'px');
        if (['bold', '700'].includes(node.style.fontWeight)) content = '<strong>' + content + '</strong>';
        if (node.style.fontStyle === 'italic') content = '<em>' + content + '</em>';
        if (node.style.textDecorationLine.includes('underline')) content = '<u>' + content + '</u>';
        if (node.style.textDecorationLine.includes('line-through')) content = '<s>' + content + '</s>';
        if (flow.has(tag)) {
            const editableTag = ['p', 'div', 'li', 'blockquote'].includes(tag);
            const blockStyles = editableTag && ['left', 'center', 'right', 'justify'].includes(align)
                ? ` style="text-align:${align};"` : '';
            if (styles.length && editableTag) content = `<span style="${styles.join(';')};">${content}</span>`;
            return '<' + tag + blockStyles + '>' + content + '</' + tag + '>';
        }
        if (tag === 'span' && !styles.length) return content;
        if (styles.length && tag !== 'span') content = `<span style="${styles.join(';')};">${content}</span>`;
        return '<' + tag + (tag === 'span' && styles.length ? ` style="${styles.join(';')};"` : '') +
            '>' + content + '</' + tag + '>';
    }

    function textOf(node) {
        return Array.from(node.childNodes).map(child => {
            if (child.nodeType === 3) return child.data;
            if (child.nodeType !== 1) return '';
            if (child.localName === 'br') return '\n';
            if (child.localName === 'img') return child.getAttribute('alt') || '';
            const value = textOf(child);
            return flow.has(child.localName) ? (child.previousSibling ? '\n' : '') + value : value;
        }).join('');
    }

    function toolbar(doc, mode, tokens) {
        const button = (action, label, title = label) =>
            `<button type="button" data-rich="${action}" title="${ui.t(title)}" aria-label="${ui.t(title)}">${ui.t(label)}</button>`;
        const select = (action, label, choices) =>
            `<select data-rich="${action}" aria-label="${ui.t(label)}">${ui.option('', $t(label), '')}
            ${choices.map(([value, name]) => ui.option(value, $t(name), '')).join('')}</select>`;
        const bar = doc.createElement('section');
        bar.className = 'kk-rich';
        bar.setAttribute('aria-label', $t('Text editing tools'));
        bar.innerHTML = `<div class="kk-rich-actions">
            ${button('bold', 'B', 'Bold')}${button('italic', 'I', 'Italic')}${button('underline', 'U', 'Underline')}
            ${button('strikeThrough', 'S', 'Strikethrough')}
            <label class="kk-rich-color" title="${ui.t('Text color')}">A<input type="color" data-rich="foreColor" aria-label="${ui.t('Text color')}"></label>
            ${select('fontName', 'Font', fonts.map(font => [font, font]))}
            ${select('fontSize', 'Size', sizes.map((size, index) => [index + 1, size + ' px']))}
            ${mode === 'flow' ? select('align', 'Align', [['Left', 'Left'], ['Center', 'Center'], ['Right', 'Right'], ['Full', 'Justify']]) : ''}
            ${mode !== 'label' ? button('link', 'Link') : ''}
            ${mode === 'flow' ? button('image', 'Image') + button('insertUnorderedList', '• List', 'Bulleted list') +
                button('insertOrderedList', '1. List', 'Numbered list') : ''}
            ${select('token', 'Variable', Object.entries(tokens))}
            ${button('clear', 'Clear formatting')}${button('source', 'HTML source')}
            ${button('apply', 'Apply')}${button('cancel', 'Cancel')}</div>
            <div class="kk-rich-extra" hidden></div><div class="kk-rich-status" role="status" hidden></div>`;
        doc.body.append(bar);
        return bar;
    }

    function begin(node, hooks, path, key, initial, mode) {
        const doc = node.ownerDocument;
        const prior = sessions.get(doc);
        if (prior) return;
        const originalMarkup = node.innerHTML;
        const originalBlock = hooks.block(path);
        const richKey = 'rich.' + key;
        const stored = mode ? hooks.value(path, richKey) : null;
        const bar = mode ? toolbar(doc, mode, hooks.tokens?.() || {}) : null;
        const extras = bar?.querySelector('.kk-rich-extra');
        const status = bar?.querySelector('.kk-rich-status');
        let range, pending, source, busy = false;

        function statusText(message = '') {
            if (!status) return;
            status.textContent = message;
            status.hidden = !message;
        }

        function draft(markup) {
            const holder = doc.createElement('template');
            holder.innerHTML = markup;
            holder.content.querySelectorAll('img').forEach(image => {
                const address = image.getAttribute('src') || '';
                image.dataset.kkSource = address;
                if (!address.startsWith('https://')) image.removeAttribute('src');
            });
            node.replaceChildren(holder.content);
        }

        function selection() {
            const current = doc.getSelection();
            if (current.rangeCount && node.contains(current.getRangeAt(0).commonAncestorContainer)) {
                range = current.getRangeAt(0).cloneRange();
            }
        }

        function restore() {
            node.focus({preventScroll: true});
            if (!range) return;
            const current = doc.getSelection();
            current.removeAllRanges();
            current.addRange(range);
        }

        function changed() {
            hooks.pending(true);
            statusText();
            selection();
        }

        function close() {
            doc.removeEventListener('selectionchange', selection);
            doc.removeEventListener('focusin', onFocus);
            node.removeEventListener('blur', onBlur);
            node.removeEventListener('input', changed);
            node.removeEventListener('keydown', onKey);
            node.removeEventListener('paste', onPaste);
            node.removeEventListener('drop', onDrop);
            node.removeAttribute('contenteditable');
            bar?.remove();
            sessions.delete(doc);
            hooks.pending(false);
        }

        function cancel() {
            if (busy) return false;
            node.innerHTML = originalMarkup;
            close();
            return true;
        }

        async function apply() {
            if (busy) return pending;
            if (hooks.block(path) !== originalBlock) {
                statusText($t('This block has changed. Copy your text, then press Escape to reopen the block.'));
                return false;
            }
            const simple = mode ? textOf(node) : node.innerText.replace(/\r\n/g, '\n');
            const html = mode ? fragment(node, mode) : '';
            const preserveMarkup = mode && (source || stored != null || /<(?!br\/)/.test(html));
            if (!source && (stored != null ? html === baseline : !preserveMarkup && simple === initial)) return cancel();
            const field = preserveMarkup ? richKey : key;
            const value = source ? source.value : preserveMarkup ? html : simple;
            busy = true;
            const editable = node.getAttribute('contenteditable');
            if (source) source.readOnly = true;
            if (editable !== null) node.contentEditable = 'false';
            bar?.setAttribute('aria-busy', 'true');
            pending = (async () => {
                try {
                    const normalized = preserveMarkup && hooks.validateRich
                        ? await hooks.validateRich(path, field, value) : value;
                    if (!node.isConnected || hooks.block(path) !== originalBlock) {
                        throw new Error($t('The selected block changed. Reopen the text editor.'));
                    }
                    close();
                    hooks.change(path, field, normalized);
                    return true;
                } catch (error) {
                    if (source) source.readOnly = false;
                    if (editable !== null) node.setAttribute('contenteditable', editable);
                    bar?.removeAttribute('aria-busy');
                    statusText(error.message || $t('Check the HTML and try again.'));
                    return false;
                } finally {
                    busy = false;
                }
            })();
            return pending;
        }

        function onKey(event) {
            if (event.isComposing || busy) return;
            const modifier = event.ctrlKey || event.metaKey;
            const save = modifier && event.key.toLowerCase() === 's';
            if (event.key === 'Escape' || save || (modifier && event.key === 'Enter')) {
                event.preventDefault();
                if (event.key === 'Escape') cancel();
                else apply().then(ok => { if (save && ok) hooks.save(); });
            }
        }

        function onFocus(event) {
            if (node.contains(event.target) || bar?.contains(event.target)) return;
            if (!extras || extras.hidden) apply();
        }

        function onBlur() {
            setTimeout(() => {
                if (sessions.get(doc)?.node !== node || !node.isConnected) return;
                const target = doc.activeElement;
                if (!node.contains(target) && !bar?.contains(target) && (!extras || extras.hidden)) apply();
            }, 0);
        }

        function onDrop(event) {
            if (!event.dataTransfer.types.includes('application/x-kramkit-block')) event.preventDefault();
        }

        function onPaste(event) {
            event.preventDefault();
            if (busy) return;
            doc.execCommand('insertText', false, event.clipboardData?.getData('text/plain') || '');
        }

        function command(action, value) {
            restore();
            doc.execCommand(action, false, value);
            changed();
        }

        function prompt(kind) {
            selection();
            node.removeAttribute('contenteditable');
            extras.hidden = false;
            if (kind === 'source') {
                extras.innerHTML = '<textarea rows="7" spellcheck="false"></textarea>';
                source = extras.querySelector('textarea');
                source.setAttribute('aria-label', $t('Edit HTML source'));
                source.value = fragment(node, mode);
                source.addEventListener('input', changed);
                source.focus();
                return;
            }
            const image = kind === 'image';
            const currentLink = range?.startContainer.parentElement?.closest('a');
            extras.innerHTML = `<label>${ui.t(image ? 'Image source' : 'Link destination')}<input data-address type="text"
                placeholder="${image ? '@media/path.png' : 'https://example.com/'}"></label>
                ${image ? `<label>${ui.t('Alternative text')}<input data-alt type="text"></label>` : ''}
                ${image && hooks.uploadRich ? `<label>${ui.t('Upload image')}<input type="file" accept="image/png,image/jpeg,image/webp"></label>` : ''}
                <button type="button" data-insert>${ui.t('Insert')}</button>
                ${!image && currentLink && node.contains(currentLink) ? `<button type="button" data-unlink>${ui.t('Remove link')}</button>` : ''}`;
            const address = extras.querySelector('[data-address]');
            const insert = extras.querySelector('[data-insert]');
            const file = extras.querySelector('[type=file]');
            if (!image && currentLink && node.contains(currentLink)) address.value = currentLink.getAttribute('href') || '';
            address.focus();
            const resume = () => {
                extras.hidden = true;
                node.contentEditable = 'true';
                restore();
            };
            extras.querySelector('[data-unlink]')?.addEventListener('click', () => {
                if (busy) return;
                resume();
                currentLink.replaceWith(...currentLink.childNodes);
                changed();
            });
            insert.addEventListener('click', () => {
                if (busy) return;
                const value = address.value.trim();
                if (!basicAddress(value, image)) {
                    statusText($t('Enter an HTTPS address or an available built-in destination.'));
                    return;
                }
                const alt = extras.querySelector('[data-alt]')?.value || '';
                resume();
                if (image) {
                    command('insertHTML', `<img data-kk-source="${ui.escape(value)}" alt="${ui.escape(alt)}">`);
                } else if (currentLink && node.contains(currentLink)) {
                    currentLink.setAttribute('href', value);
                    changed();
                } else if (range?.collapsed) {
                    command('insertHTML', `<a href="${ui.escape(value)}">${ui.escape(value)}</a>`);
                } else {
                    command('createLink', value);
                }
            });
            file?.addEventListener('change', async () => {
                if (!file.files[0]) return;
                insert.disabled = true;
                statusText($t('Uploading image…'));
                try {
                    address.value = await hooks.uploadRich(file.files[0]);
                    statusText();
                } catch (error) {
                    statusText(error.message);
                } finally {
                    insert.disabled = false;
                }
            });
        }

        node.contentEditable = mode ? 'true' : 'plaintext-only';
        if (stored != null) draft(stored);
        else node.textContent = initial;
        const baseline = mode ? fragment(node, mode) : '';
        node.focus();
        const all = doc.createRange();
        all.selectNodeContents(node);
        doc.getSelection().removeAllRanges();
        doc.getSelection().addRange(all);
        range = all.cloneRange();
        sessions.set(doc, {node, apply, cancel});
        doc.addEventListener('selectionchange', selection);
        doc.addEventListener('focusin', onFocus);
        node.addEventListener('blur', onBlur);
        node.addEventListener('input', changed);
        node.addEventListener('keydown', onKey);
        node.addEventListener('paste', onPaste);
        node.addEventListener('drop', onDrop);
        bar?.addEventListener('keydown', onKey);
        bar?.addEventListener('mousedown', event => {
            if (event.target.closest('button') && !event.target.closest('.kk-rich-extra')) event.preventDefault();
        });
        bar?.querySelector('.kk-rich-actions').addEventListener('click', event => {
            const action = event.target.closest('button')?.dataset.rich;
            if (!action || busy) return;
            if (action === 'apply') return apply();
            if (action === 'cancel') return cancel();
            if (!extras.hidden) {
                extras.hidden = true;
                source = null;
                node.contentEditable = 'true';
                restore();
                if (action === 'source') return;
            }
            if (['link', 'image', 'source'].includes(action)) return prompt(action);
            if (action === 'clear') {
                if (!range || range.collapsed) {
                    node.textContent = textOf(node);
                    const all = doc.createRange();
                    all.selectNodeContents(node);
                    range = all;
                    restore();
                    return changed();
                }
                const plain = textOf(range.cloneContents());
                command('removeFormat');
                command('insertText', plain);
                return;
            }
            command(action);
        });
        bar?.querySelector('.kk-rich-actions').addEventListener('change', event => {
            const control = event.target;
            const action = control.dataset.rich, value = control.value;
            if (!action || !value || !extras.hidden || busy) return;
            if (action === 'token') command('insertText', '[[' + value + ']]');
            else if (action === 'align') command('justify' + value);
            else command(action, value);
            if (control.localName === 'select') control.value = '';
        });
    }

    const finish = doc => sessions.get(doc)?.apply() ?? Promise.resolve(true);
    const cancel = doc => sessions.get(doc)?.cancel() ?? true;
    const active = doc => sessions.has(doc);

    return {begin, scope, finish, cancel, active};
});

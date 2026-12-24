define(["mage/translate", "./blocks"], function ($t, library) {
    'use strict';

    const {events} = library;
    const palettes = {
        tide: ['Tide', '#08665F', '#EDF3F1', '#FFFFFF', '#122F30', '#526B6B', 'Arial', 16],
        folio: ['Folio', '#96482B', '#F3EFE8', '#FFFCF5', '#382D25', '#765E4E', 'Georgia', 0],
        orbit: ['Orbit', '#4E46C5', '#ECEBF9', '#FFFFFF', '#20204D', '#5D5B7A', 'Trebuchet MS', 24],
        fern: ['Fern', '#3E622D', '#EAF0E2', '#FEFFF9', '#263A28', '#51644F', 'Verdana', 8],
        ink: ['Midnight', '#99E6D0', '#0E1828', '#1B293D', '#F9FAFC', '#BECDE0', 'Tahoma', 12],
        clay: ['Clay', '#9A304D', '#F9ECEB', '#FFFFFF', '#44212B', '#785561', 'Georgia', 20],
        ledger: ['Ledger', '#243D6D', '#E6EBF3', '#FFFFFF', '#172237', '#485A77', 'Arial', 0],
        gazette: ['Gazette', '#842D3B', '#F1E8D8', '#FFFCF5', '#2C2520', '#6C5546', 'Georgia', 0],
        monograph: ['Monograph', '#3B3731', '#E9E7E1', '#FBFAF7', '#201E1C', '#5B554F', 'Georgia', 0],
        correspondence: ['Correspondence', '#3D5168', '#EAEAF3', '#FFFFFF', '#252B3C', '#585E72', 'Georgia', 4],
        edition: ['Edition', '#563488', '#EEE7F4', '#FFFFFF', '#29173F', '#615274', 'Verdana', 14],
        pressroom: ['Pressroom', '#983516', '#F7E7DF', '#FFFCF9', '#251A16', '#634D43', 'Arial', 0],
        market: ['Market', '#375525', '#F6ECD6', '#FFFCF1', '#27351E', '#566149', 'Trebuchet MS', 12],
        isle: ['Isle', '#006666', '#DDF5EF', '#FBFFFE', '#08373C', '#376361', 'Arial', 22],
        counter: ['Counter', '#163AC2', '#E6ECFF', '#FFFFFF', '#1C2954', '#4E5A80', 'Tahoma', 6],
        parcel: ['Parcel', '#775016', '#F5E9D1', '#FFFDF7', '#30261B', '#68563E', 'Verdana', 4],
        atelier: ['Atelier', '#77294E', '#F5E7EB', '#FFFDFC', '#3D2331', '#6E4959', 'Georgia', 2],
        showroom: ['Showroom', '#414A24', '#EEF2DE', '#FFFFFF', '#262C21', '#535A48', 'Trebuchet MS', 24]
    };
    const styleGroups = {
        Essentials: ['tide', 'folio', 'orbit', 'fern', 'ink', 'clay'],
        Editorial: ['ledger', 'gazette', 'monograph', 'correspondence', 'edition', 'pressroom'],
        Retail: ['market', 'isle', 'counter', 'parcel', 'atelier', 'showroom']
    };
    const escape = value => String(value ?? '').replace(/[&<>"']/g, char => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    }[char]));
    const t = value => escape($t(value));
    const clone = obj => JSON.parse(JSON.stringify(obj));
    const button = (action, label, cls = '', info = '', extra = '') =>
        `<button type="button" class="ke-btn ${cls}" data-act="${action}" data-value="${escape(info)}" ${extra}>${t(label)}</button>`;
    const option = (value, label, current) =>
        `<option value="${escape(value)}"${String(value) === String(current) ? ' selected' : ''}>${escape(label)}</option>`;
    const field = (label, key, value, type = 'text', attrs = '') =>
        `<label class="ke-field"><span>${t(label)}</span>${type === 'area' ?
            `<textarea data-field="${key}" rows="3" ${attrs}>${escape(value)}</textarea>` :
            `<input data-field="${key}" type="${type}" value="${escape(value)}" ${attrs}>`}</label>`;
    const select = (label, key, options, current) =>
        `<label class="ke-field"><span>${t(label)}</span><select data-field="${key}">${Object.entries(options)
            .map(([value, name]) => option(value, $t(name), current)).join('')}</select></label>`;
    const check = (label, key, value) =>
        `<label class="ke-check"><input type="checkbox" data-field="${key}" ${value ? 'checked' : ''}>${t(label)}</label>`;

    function theme(key) {
        const [, accent, background, surface, ink, muted, font, radius] = palettes[key];
        return {accent, background, surface, ink, muted, font, font_stack: '', radius, width: 600, direction: 'ltr', css: ''};
    }

    function baseBlock(type, overrides = {}) {
        const [, , text, size, padding] = events[type];
        return Object.assign({
            type, text, size, padding, align: ['image', 'brand', 'links', 'button'].includes(type) ? 'center' : '',
            secondary: type === 'links' ? 'My account' : type === 'columns' ? 'Second column' : '',
            src: type === 'image' ? '@logo' : '', url: ['links', 'button'].includes(type) ? '@store' : '',
            condition: '', skus: '', color: '', background: ''
        }, overrides);
    }

    function block(type, overrides = {}) {
        return Object.assign(library.create(type, baseBlock), overrides);
    }

    function essentialBlocks(key, event) {
        const layouts = {
            tide: ['brand', 'divider', 'heading', 'native', 'links'],
            folio: ['brand', 'heading', 'native', 'divider', 'links'],
            orbit: ['image', 'heading', 'native', 'button', 'spacer'],
            fern: ['brand', 'native', 'divider', 'links'],
            ink: ['brand', 'heading', 'native', 'links'],
            clay: ['image', 'divider', 'native', 'links']
        };
        return layouts[key].map(type => {
            if (type === 'heading') return block(type, {text: event.heading, padding: 10});
            if (type === 'divider') return block(type, {padding: 2});
            if (type === 'brand' && key === 'folio') return block(type, {align: 'left', size: 23});
            return block(type);
        });
    }

    function eventDetails(source, event) {
        const notices = {
            newsletter_subscription_confirm_email_template: ['Subscription', 'You can ignore this email if you did not subscribe.'],
            newsletter_subscription_success_email_template: ['Subscription', 'Use the unsubscribe link in any newsletter to leave the mailing list.'],
            newsletter_subscription_un_email_template: ['Subscription', 'You can subscribe again from the storefront.'],
            customer_create_account_email_template: ['Customer account', 'Sign in to see your addresses and order history.'],
            customer_create_account_email_no_password_template: ['Customer account', 'Keep the setup link private.'],
            customer_create_account_email_confirmation_template: ['Customer account', 'You can ignore this email if you did not request an account.'],
            customer_create_account_email_confirmed_template: ['Customer account', 'Sign in to manage your details and addresses.'],
            customer_account_information_change_email_template: ['Account security', 'If you did not make this change, contact the store.'],
            customer_account_information_change_email_and_password_template: ['Account security', 'If you did not make this change, contact the store.'],
            customer_password_forgot_email_template: ['Password reset', 'You can ignore this email if you did not request a new password.'],
            customer_password_remind_email_template: ['Password reset', 'Keep your reset link private.'],
            customer_password_reset_password_template: ['Account security', 'If you did not make this change, contact the store.'],
            wishlist_email_email_template: ['Shared wish list', 'Use the link above to open the wish list.'],
            catalog_productalert_email_price_template: ['Price alert', 'Check the product page for the current price.'],
            catalog_productalert_email_stock_template: ['Availability alert', 'Check the product page for current availability.'],
            sendfriend_email_template: ['Product recommendation', 'Open the product link above to see the item.'],
            sales_cancellation_confirm_guest: ['Cancellation request', 'Use the link above if you wish to proceed with your request.'],
            contact_email_email_template: ['Store inbox', 'Use the sender’s email address above to reply.']
        };
        const sales = {
            order: ['Order confirmation', 'Keep your order number handy if you contact us.'],
            order_comment: ['Order update', 'Keep the latest update with your order records.'],
            order_ready_for_pickup: ['Store pickup', 'Have your order number ready for collection.'],
            invoice: ['Invoice', 'Save this invoice for your records.'],
            invoice_comment: ['Invoice update', 'Keep this update with the original invoice.'],
            shipment: ['Shipment', 'Use the tracking details above when available.'],
            shipment_comment: ['Shipment update', 'Refer to your shipment confirmation for the tracking details.'],
            creditmemo: ['Credit memo', 'Keep this credit memo with the original invoice.'],
            creditmemo_comment: ['Credit memo update', 'Keep this update with the original credit memo.']
        };
        const eventType = event.path?.split('/')[1];
        const [label, footnote] = notices[source] || (event.group === 'Sales' && sales[eventType]) || [event.group, ''];
        const order = event.tokens?.['order.increment_id'] ? 'Order #[[order.increment_id]]'
            : event.tokens?.order_id ? 'Order #[[order_id]]' : '';
        const account = [
            'customer_create_account_email_template', 'customer_create_account_email_confirmed_template',
            'sales_email_order_template'
        ].includes(source);
        return {label, footnote, order, account};
    }

    function premiumParts(source, event, colors) {
        const {label, footnote, order, account} = eventDetails(source, event);
        const {accent, background, muted} = colors;
        const logo = (options = {}) => block('image', {brand_slot: 'logo', ...options});
        const wordmark = (options = {}) => block('brand', {brand_slot: 'header', ...options});
        const title = (options = {}) => block('heading', {text: event.heading, size: 34, padding: 16, ...options});
        const tag = (options = {}) => block('text', {text: label, color: accent, size: 13, padding: 8, ...options});
        const intro = (options = {}) => block('text', {
            text: event.preheader, color: muted, size: 16, padding: 10, ...options
        });
        const rule = (options = {}) => block('divider', {color: accent, padding: 3, ...options});
        const space = (size, options = {}) => block('spacer', {size, ...options});
        const detail = block('native', {padding: 20});
        const close = (options = {}) => footnote ? [block('text', {
            text: footnote, color: muted, size: 14, padding: 16, ...options
        })] : [space(12)];
        const note = () => footnote ? [block('note', {text: footnote, padding: 10})] : [];
        const action = (options = {}) => account ? [block('links', {
            text: 'My account', url: '@account', secondary: '', padding: 16, ...options
        })] : [];
        const ref = (options = {}) => order ? [block('text', {
            text: order, size: 14, color: muted, padding: 8, ...options
        })] : [];
        const split = (width, first, second, options = {}) => block('columns', {
            text: '', secondary: '', padding: 0,
            columns: [{width, blocks: first}, {width: 100 - width, blocks: second}], ...options
        });
        return {logo, wordmark, title, tag, intro, rule, space, detail, close, note, action, ref, split};
    }

    function premiumBlocks(key, source, event, colors) {
        const {accent, background, direction} = colors;
        const start = direction === 'rtl' ? 'right' : 'left';
        const end = direction === 'rtl' ? 'left' : 'right';
        const center = {align: 'center'};
        const tinted = {background};
        const {logo, wordmark, title, tag, intro, rule, space, detail, close, note, action, ref, split} =
            premiumParts(source, event, colors);
        const layouts = {
            ledger: () => [
                rule({size: 5, padding: 0}), wordmark({align: start, size: 21, padding: 18}),
                tag({...tinted, padding: 14}), title({size: 36, padding: 22}), ...ref(), detail,
                rule({color: background}), ...close({align: start})
            ],
            gazette: () => [
                logo({size: 124, padding: 19}), rule({color: '#D5BFAB', padding: 4}),
                tag(center), title({...center, size: 40, padding: 9}), intro({...center, padding: 12}), detail,
                rule({color: '#D5BFAB'}), ...close({...center, ...tinted}), ...action(tinted)
            ],
            monograph: () => [
                space(17), wordmark({size: 17, padding: 10}), space(12), title({...center, size: 42, padding: 20}),
                ...ref(center), detail, ...close({...center, size: 13, padding: 18}), rule({padding: 9, color: '#B3ACA2'})
            ],
            correspondence: () => [
                logo({align: end, size: 124, padding: 22}), rule({color: '#D7D9E7'}),
                tag({background: accent, color: '#FFFFFF', padding: 11}), title({size: 34, padding: 18}),
                ...ref(), detail, ...note(), space(12)
            ],
            edition: () => [
                wordmark({size: 18, padding: 16, color: accent}),
                split(65, [title({size: 30, padding: 25, background: accent, color: '#FFFFFF'})],
                    [tag({...center, ...tinted, padding: 24}), ...ref({...center, ...tinted})], tinted),
                detail, ...close({...tinted, padding: 18}), ...action(center)
            ],
            pressroom: () => [
                wordmark({align: start, size: 25, padding: 17, background: '#251A16', color: '#FFFCF9'}),
                rule({size: 3, padding: 0}), tag({align: end, padding: 12}),
                title({...tinted, size: 40, padding: 22}), ...ref({...tinted, padding: 12}), detail,
                rule({size: 2, color: '#D3A998'}), ...close({align: end, size: 13})
            ],
            market: () => [
                logo({align: start, size: 150, padding: 16}), tag({background: '#DDE8C5', padding: 11}),
                title({color: accent, size: 37, padding: 15}), intro(), detail,
                ...note(), ...action({align: start}), space(8)
            ],
            isle: () => [
                logo({size: 111, padding: 15}), space(12, tinted), title({...center, ...tinted, size: 38, padding: 18}),
                tag({...center, ...tinted, padding: 12}), ...ref(center), detail,
                ...close({...center, background: accent, color: '#FFFFFF', padding: 19})
            ],
            counter: () => [
                rule({size: 6, padding: 0}), logo({align: end, size: 108, padding: 16}),
                split(35, [tag({...tinted, padding: 16}), ...ref({...tinted, padding: 12})],
                    [title({size: 32, padding: 17})]),
                detail, ...close({align: start}), ...action({align: start}), rule({color: background, padding: 0})
            ],
            parcel: () => [
                wordmark({align: start, size: 18, padding: 14}), rule({color: '#C4A574'}),
                split(55, [tag({background: '#F3DAA6', padding: 13})],
                    [...ref({background: '#F3DAA6', padding: 13, align: end})], {background: '#F3DAA6'}),
                title({size: 32, padding: 19}), detail, ...close(tinted), space(6, tinted)
            ],
            atelier: () => [
                logo({size: 142, padding: 23}), tag({...center, color: accent, padding: 6}),
                title({...center, size: 40, padding: 11}), rule({color: '#C999AE', padding: 9}),
                ...ref(center), detail, ...close({...center, ...tinted, padding: 17}), ...action(center)
            ],
            showroom: () => [
                wordmark({align: end, size: 22, padding: 20, background: '#262C21', color: '#FFFFFF'}),
                title({size: 42, padding: 27, background: '#DDE5BF'}), tag({background: '#DDE5BF', align: end}),
                ...ref(), detail, ...close({...tinted, align: end}), ...action({align: end, ...tinted})
            ]
        };
        return layouts[key]();
    }

    function fragmentBlocks(event, key, colors, premium) {
        const header = event.fragment === 'header';
        const content = header ? block('image') :
            block('text', {text: 'Thank you for shopping with [[store.frontend_name]].'});
        if (!premium) return [content];
        const align = ['ledger', 'market', 'parcel'].includes(key) ? '' : 'center';
        const identity = header ? {...content, align} :
            {...content, align, size: 14, color: colors.muted, padding: 16};
        const border = block('divider', {color: colors.accent, size: 2, padding: 3});
        return header ? [identity, border] : [border, identity];
    }

    function starter(source, event, store, scope, key) {
        const colors = theme(key);
        if (/^(ar|he|fa|ur)_/.test(store.locale)) colors.direction = 'rtl';
        const premium = !styleGroups.Essentials.includes(key);
        const blocks = event.fragment ? fragmentBlocks(event, key, colors, premium) :
            premium ? premiumBlocks(key, source, event, colors) : essentialBlocks(key, event);
        const name = `${event.label} · ${store.name}`.replace(/[\p{Cc}<>]/gu, '').trim();
        return {
            source, name: Array.from(name).slice(0, 110).join(''), store_id: store.id, scope,
            design: {subject: '', preheader: event.fragment ? '' : event.preheader, theme: colors,
                blocks},
            mail: {plain: true, pdf: false, file: '', filename: ''}
        };
    }

    function styleGroup(current, group) {
        if (Object.hasOwn(styleGroups, group)) return group;
        return Object.keys(styleGroups).find(name => styleGroups[name].includes(current)) || 'Essentials';
    }

    function swatches(current, group) {
        const active = styleGroup(current, group);
        const groups = Object.keys(styleGroups).map(name => option(name, $t(name), active)).join('');
        const swatchButtons = styleGroups[active].map(key => {
            const [label, accent, background, surface, ink, , font, radius] = palettes[key];
            return `<button type="button" data-act="palette" data-value="${key}" aria-pressed="${current === key}">
                <span class="ke-swatch" style="background:${background};color:${ink};font-family:${font}">
                <i style="background:${surface};border-radius:${radius / 2}px">Aa<b style="background:${accent}"></b></i></span>
                ${t(label)}</button>`;
        }).join('');
        return `<select data-style-list aria-label="${t('Style collection')}">${groups}</select>
            <div class="ke-palettes">${swatchButtons}</div>`;
    }

    function gallery(current, group) {
        const active = styleGroup(current, group);
        const groups = Object.keys(styleGroups).map(name => `<button type="button" data-style-group="${name}"
            aria-pressed="${name === active}">${t(name)}</button>`).join('');
        const cards = styleGroups[active].map(key => {
            const [label, , background] = palettes[key];
            return `<div class="ke-gallery-card">
            <div class="ke-gallery-window" style="background:${background}">
                <iframe title="${t(label)} ${t('template preview')}" data-gallery-frame="${key}" loading="lazy"
                    sandbox="allow-same-origin" referrerpolicy="no-referrer" tabindex="-1"></iframe>
                <small data-gallery-status aria-live="polite">${t('Rendering…')}</small>
            </div>${button('palette', label, '', key, `aria-pressed="${current === key}"`)}</div>`;
        }).join('');
        return `<div class="ke-style-groups" role="group" aria-label="${t('Style collection')}">${groups}</div>
            <div class="ke-gallery">${cards}</div>`;
    }

    const fonts = Object.fromEntries(['Arial', 'Georgia', 'Tahoma', 'Trebuchet MS', 'Verdana'].map(font => [font, font]));
    const presetCss = '.kk-heading { color: #045E56; }';
    const fontStack = (key, value) => field('Custom font stack', key, value, 'text', 'maxlength="320" placeholder="Avenir, Arial, sans-serif"');

    function download(data, file, type) {
        const link = document.createElement('a');
        link.href = URL.createObjectURL(new Blob([data], {type}));
        link.download = file;
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 5000);
    }

    return {events, palettes, styleGroups, fonts, presetCss, fontStack, escape, t, clone, button, option, field, select, check, theme,
        block, starter, swatches, gallery, download};
});

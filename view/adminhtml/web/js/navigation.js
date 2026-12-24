define(["./tools", "mage/translate"], function (ui, $t) {
    'use strict';
    const {escape:e, t} = ui;
    const zone = Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';
    const localDate = new Intl.DateTimeFormat(undefined, {dateStyle:'medium',timeStyle:'short'});
    function stamp(value) {
        if (!value) return '';
        const date = new Date(value.replace(' ', 'T') + 'Z');
        return Number.isNaN(date.getTime()) ? value : localDate.format(date);
    }

    // Reject gaps and ambiguous wall times instead of silently shifting a release by an hour.
    function schedule(value, useUTC) {
        if (!/^\d{4}-\d\d-\d\dT\d\d:\d\d$/.test(value)) throw new Error($t('Choose a date and time.'));
        const wall = Date.parse(value + 'Z'), local = new Date(value + (useUTC ? 'Z' : ''));
        if (!Number.isFinite(wall) || !Number.isFinite(local.getTime())) throw new Error($t('Choose a valid date and time.'));
        if (!useUTC) {
            const offsets = new Set([-1, 0, 1].map(day => new Date(+local + day * 86400000).getTimezoneOffset()));
            const matches = [...offsets].filter(offset => new Date(wall + offset * 60000).getTimezoneOffset() === offset);
            if (matches.length !== 1) throw new Error($t('This local time is skipped or repeated by a clock change. Use UTC or choose another time.'));
        }
        const check = new Date(+local - (useUTC ? 0 : local.getTimezoneOffset() * 60000));
        if (check.toISOString().slice(0,16) !== value) throw new Error($t('Choose a valid date and time.'));
        return local.toISOString().slice(0,19).replace('T', ' ');
    }

    function preferences(admin, advancedByDefault) {
        const key = 'kramkit.email.preferences.' + (Number(admin) || 0) + '.' + location.pathname.split('/kkmail/')[0];
        let stored;
        try { stored = JSON.parse(localStorage.getItem(key)); } catch (_) { /* Optional browser storage. */ }
        const stars = new Set(Array.isArray(stored?.stars) ? stored.stars.filter(Number.isSafeInteger) : []);
        const views = Array.isArray(stored?.views) ? stored.views.filter(item => item && typeof item.name === 'string'
            && typeof item.query === 'string' && typeof item.store === 'string' && typeof item.status === 'string').slice(0,12) : [];
        let level = ['basic', 'advanced'].includes(stored?.level) ? stored.level : undefined;
        const prefs = {
            stars,
            views,
            get level() { return level ?? (advancedByDefault ? 'advanced' : 'basic'); },
            set level(value) { level = value; }
        };
        prefs.save = () => {
            try {
                localStorage.setItem(key, JSON.stringify({level, stars:[...stars], views}));
                return true;
            } catch (_) { return false; }
        };
        return prefs;
    }

    function tools(name, title, groups) {
        const sections = groups.map(([label, items]) => {
            const actions = items.filter(Boolean).join('');
            return actions ? `<section><h3>${t(label)}</h3>${actions}</section>` : '';
        }).join('');
        if (!sections) return '';
        return `<details class="ke-dropdown" data-tools="${e(name)}"><summary>${t(title)}</summary>
            <div class="ke-tool-panel"><input type="search" data-tool-find aria-label="${t('Find a tool')}" placeholder="${t('Find a tool')}">
            <div class="ke-tool-groups">${sections}</div><small data-tools-empty hidden>${t('No matching tools.')}</small></div></details>`;
    }

    function bind(root) {
        const opened = () => root.querySelectorAll('details[data-tools][open]');
        const dismiss = (menu, focus = false) => {
            menu.open = false;
            if (focus) menu.querySelector('summary').focus();
        };
        function filter(input) {
            const term = input.value.toLocaleLowerCase().trim();
            const menu = input.closest('[data-tools]');
            let found = false;
            menu.querySelectorAll('section').forEach(section => {
                const whole = section.querySelector('h3').textContent.toLocaleLowerCase().includes(term);
                let any = false;
                for (const button of section.querySelectorAll('button')) {
                    button.hidden = !whole && !button.textContent.toLocaleLowerCase().includes(term);
                    if (!button.hidden && getComputedStyle(button).display !== 'none') any = true;
                }
                section.hidden = !any;
                found ||= any;
            });
            menu.querySelector('[data-tools-empty]').hidden = found;
        }
        root.addEventListener('input', ({target}) => {
            if (target.matches('[data-tool-find]')) filter(target);
        });
        root.addEventListener('toggle', ({target}) => {
            if (!target.matches('details[data-tools]')) return;
            const input = target.querySelector('[data-tool-find]');
            if (!target.open) {
                input.value = '';
                return;
            }
            for (const prior of opened()) if (prior !== target) dismiss(prior);
            filter(input);
            const panel = input.parentElement;
            panel.style.removeProperty('transform');
            const rect = panel.getBoundingClientRect();
            const delta = Math.min(0, innerWidth - 12 - rect.right) + Math.max(0, 12 - rect.left);
            panel.style.transform = `translateX(${delta}px)`;
            input.focus({preventScroll:true});
        }, true);
        document.addEventListener('pointerdown', ({target}) => {
            for (const menu of opened()) if (!menu.contains(target)) dismiss(menu);
        }, true);
        document.addEventListener('focusin', ({target}) => {
            for (const menu of opened()) if (!menu.contains(target)) dismiss(menu);
        });
        root.addEventListener('click', event => {
            const menu = event.target.closest('[data-tools]');
            if (menu && event.target.closest('button[data-act]')) dismiss(menu, true);
        }, true);
        root.addEventListener('keydown', event => {
            const menu = event.target.closest('[data-tools][open]');
            if (!menu || event.isComposing) return;
            if (event.key === 'Escape') {
                event.preventDefault();
                event.stopPropagation();
                dismiss(menu, true);
            } else if (['ArrowDown','ArrowUp','Enter'].includes(event.key)) {
                const input = menu.querySelector('input');
                const buttons = Array.from(menu.querySelectorAll('button')).filter(b => b.getClientRects().length);
                if (event.key === 'Enter' && event.target !== input) return;
                event.preventDefault();
                if (event.key === 'Enter') {
                    if (buttons.length === 1) buttons[0].click();
                    else buttons[0]?.focus();
                } else {
                    const list = [input, ...buttons];
                    const i = list.indexOf(event.target);
                    list[(i + list.length + (event.key === 'ArrowDown' ? 1 : -1)) % list.length].focus();
                }
            }
        });
    }

    return {tools, preferences, bind, stamp, schedule, zone};
});

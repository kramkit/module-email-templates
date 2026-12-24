define(['./tools', 'mage/translate'], function (ui, $t) {
    'use strict';

    const {escape: esc, t} = ui;
    const statuses = {
        pending: 'Awaiting result', submitted: 'Submitted to transport', failed: 'Transport failed',
        delivered: 'Provider delivered', bounced: 'Provider bounced', blocked: 'Blocked'
    };
    const stats = {
        submitted: 'Submitted', failed: 'Transport failures', delivered: 'Delivered', bounced: 'Bounced',
        opened: 'Opened', clicked: 'Clicked', purchased: 'Attributed purchases', recommended: 'Clicked product purchased'
    };
    const formatDate = time => time ? new Date(Number(time) * 1000).toLocaleString() : '—';

    function reports(panel, {api, run, tell, stores, permissions}) {
        const tabs = panel.querySelector('[data-delivery-reports]');
        if (!tabs || !stores.length) return;
        const output = tabs.querySelector('[data-report-result]');
        const store = tabs.querySelector('[data-report-store]');
        let report = '';
        let page = 1;

        const table = (labels, rows) => '<div class="ke-delivery-scroll"><table><thead><tr>' +
            labels.map(label => `<th scope="col">${t(label)}</th>`).join('') + '</tr></thead><tbody>' +
            rows.map(cells => '<tr>' + cells.map(value => '<td>' + value + '</td>').join('') + '</tr>').join('') +
            '</tbody></table></div>';

        function showExperiments(result) {
            const options = assigned => result.designs.filter(item => item.assigned === assigned).map(item =>
                ui.option(item.template_id, `#${item.template_id} · ${item.name} · ${item.source} · r${item.published}`, '')
            ).join('');
            const modes = {subject: 'Subject', design: 'Design', both: 'Subject and design'};
            const form = result.enabled ? `<form data-experiment-form class="ke-delivery-filters">
                <label>${t('Assigned control')}<select name="control" required>
                    <option value="">${t('Choose a template')}</option>${options(true)}</select></label>
                <label>${t('Unassigned variant')}<select name="variant" required>
                    <option value="">${t('Choose a template')}</option>${options(false)}</select></label>
                <label>${t('Test type')}<select name="mode">${Object.entries(modes).map(
                    ([id, label]) => ui.option(id, $t(label), '')).join('')}</select></label>
                <label>${t('Variant share (%)')}<input type="number" name="split" min="1" max="50" value="10" required></label>
                <button type="submit" class="ke-primary">${t('Start experiment')}</button>
            </form>` : `<p>${t('Email experiments are disabled in this store view’s delivery settings.')}</p>`;
            const activity = row => ['A', 'B'].map(arm => {
                const totals = row.totals?.[arm] || {};
                return `<div><strong>${arm}</strong> · ${['submitted', 'opened', 'clicked', 'purchased'].map(key =>
                    `${t(stats[key])} ${esc(totals[key] || 0)}`).join(' · ')}</div>`;
            }).join('');
            const rows = result.experiments.map(item => [
                esc(item.experiment_id), t(modes[item.mode] || 'Unknown'),
                `#${esc(item.control_template_id)} (r${esc(item.control_revision)}) · #${esc(item.variant_template_id)} (r${esc(item.variant_revision)})`,
                `${esc(item.split)}%`, esc(formatDate(item.started_at)), activity(item),
                item.active_template_id ? `<button type="button" class="ke-quiet" data-stop-experiment="${esc(item.experiment_id)}">${t('Stop')}</button>`
                    : t('Stopped')
            ]);
            output.innerHTML = form + `<p>${t('Both templates must be independently approved and published in this store view. A test pauses when either publication or its assignment changes.')}</p>` +
                (rows.length ? table(['ID', 'Test type', 'A / B templates', 'B share', 'Started', 'Retained activity', 'Action'], rows)
                    : `<p>${t('No experiments for this store view.')}</p>`);
        }

        function showRevenue(result) {
            if (!result.enabled) {
                output.innerHTML = `<p>${t('Enable delivery logging, clicks, purchase attribution and attributed revenue for this store view.')}</p>`;
                return;
            }
            const rows = result.rows.map(row => [
                esc(row.template_code), esc(row.revision), esc(row.revenue_block || $t('Unmapped')),
                row.experiment_id ? `#${esc(row.experiment_id)} · ${esc(row.experiment_arm)}` : '—',
                esc(row.orders), esc(row.revenue), esc(row.currency)
            ]);
            output.innerHTML = `<p>${t('Retained checkout orders credited to a tracked click. Revenue includes order tax and shipping and deducts recorded refunds.')}</p>` +
                (rows.length ? table(['Template ID', 'Revision', 'Block path', 'Experiment arm', 'Orders', 'Net paid', 'Currency'], rows)
                    : `<p>${t('No attributed revenue for this store view.')}</p>`) +
                (page > 1 || result.next ? `<div class="ke-actions">
                    <button type="button" data-report-page="${page - 1}" ${page > 1 ? '' : 'disabled'}>${t('Previous')}</button>
                    <button type="button" data-report-page="${page + 1}" ${result.next ? '' : 'disabled'}>${t('Next')}</button>
                </div>` : '');
        }

        async function refresh() {
            if (report === 'experiments') {
                showExperiments(await api('delivery_experiments', {store_id: store.value}));
            } else if (report === 'revenue') {
                showRevenue(await api('delivery_revenue', {store_id: store.value, page}));
            }
        }

        tabs.addEventListener('click', event => {
            const button = event.target.closest('button');
            if (!button) return;
            if (button.dataset.report) {
                report = button.dataset.report;
                page = 1;
                return run(refresh);
            }
            if (button.dataset.reportPage && report === 'revenue') {
                page = Number(button.dataset.reportPage);
                return run(refresh);
            }
            if (button.dataset.stopExperiment && permissions.experiments) {
                return run(async () => {
                    showExperiments(await api('delivery_experiment_stop', {id: button.dataset.stopExperiment, store_id: store.value}));
                    tell($t('Email experiment stopped.'));
                });
            }
        });
        store.addEventListener('change', () => {
            page = 1;
            return run(refresh);
        });
        output.addEventListener('submit', event => {
            if (!event.target.matches('[data-experiment-form]') || !permissions.experiments) return;
            event.preventDefault();
            return run(async () => {
                const data = Object.fromEntries(new FormData(event.target));
                showExperiments(await api('delivery_experiment_save', {...data, store_id: store.value}));
                tell($t('Email experiment started.'));
            });
        });
    }

    function render({state, api, modal, dialog, run, tell, stores = []}) {
        const permissions = state.can || state.permissions;
        if (!permissions?.delivery) return;
        modal('Email delivery', `<section class="ke-delivery">
            <div data-delivery-stats></div>
            <form class="ke-delivery-filters">
                <label>${t('Order number')}<input name="order_number" maxlength="50"></label>
                <label>${t('Template ID or event code')}<input name="template" maxlength="120"></label>
                <label>${t('Recipient email')}<input name="recipient" maxlength="320" type="email" autocomplete="off"></label>
                <label>${t('Status')}<select name="status"><option value="">${t('All statuses')}</option>
                    ${Object.entries(statuses).map(([id, label]) => ui.option(id, $t(label), '')).join('')}</select></label>
                ${stores.length ? `<label>${t('Store view')}<select name="store_id">
                    <option value="">${t('All stores')}</option>
                    ${stores.map(store => ui.option(store.id, store.name, '')).join('')}</select></label>` : ''}
                <button type="submit" class="ke-primary">${t('Search')}</button>
            </form>
            <p>${t('Showing retained delivery attempts. Open and click counts include activity from mail clients and scanners.')}</p>
            <div data-delivery-list></div><div data-delivery-confirm hidden></div>
            ${stores.length && (permissions.experiments || permissions.revenue) ? `<section data-delivery-reports>
                <h3>${t('Store reports')}</h3>
                <div class="ke-actions">
                    <label>${t('Store view')} <select data-report-store>
                        ${stores.map(store => ui.option(store.id, store.name, '')).join('')}
                    </select></label>
                    ${permissions.experiments ? `<button type="button" data-report="experiments">${t('A/B experiments')}</button>` : ''}
                    ${permissions.revenue ? `<button type="button" data-report="revenue">${t('Attributed revenue')}</button>` : ''}
                </div>
                <div data-report-result></div>
            </section>` : ''}
        </section>`);

        const panel = dialog.querySelector('.ke-delivery');
        reports(panel, {api, run, tell, stores, permissions});
        const form = panel.querySelector('form');
        const list = panel.querySelector('[data-delivery-list]');
        const summary = panel.querySelector('[data-delivery-stats]');
        const confirmation = panel.querySelector('[data-delivery-confirm]');
        let filters = {};
        let pages = [null];
        let rows = [];
        let next = null;
        let selected = null;

        async function load(showStats = false) {
            const result = await api('delivery_list', {...filters, before: pages[pages.length - 1]});
            if (showStats) {
                const totals = await api('delivery_stats', {store_id: filters.store_id || ''});
                summary.innerHTML = `<dl aria-label="${t('Retained delivery activity')}">${Object.entries(stats).map(
                    ([id, label]) => `<div><dt>${t(label)}</dt><dd>${esc(totals[id] || 0)}</dd></div>`
                ).join('')}</dl>`;
            }
            rows = result.rows;
            next = result.next;
            selected = null;
            confirmation.hidden = true;
            const cells = row => `
                <tr><td>${esc(formatDate(row.created_at))}</td><td>${esc(stores.find(s => Number(s.id) === Number(row.store_id))?.name || row.store_id)}</td>
                    <td>${esc(row.order_number || '—')}</td><td>${esc(row.template_code)}
                        ${row.revision ? `<small>${t('Revision')} ${esc(row.revision)}</small>` : ''}
                        ${row.experiment_id ? `<small>${t('Experiment')} #${esc(row.experiment_id)} · ${esc(row.experiment_arm)}</small>` : ''}
                        ${row.source !== row.template_code ? `<small>${esc(row.source)}</small>` : ''}</td>
                    <td>${esc(row.recipient_mask)}</td><td>${t(statuses[row.status] || 'Unknown')}
                        ${row.parent_id ? `<small>${t('Safe resend')}${row.author_id ? ` · ${t('Admin')} #${esc(row.author_id)}` : ''}</small>` : ''}</td>
                    <td>${esc([row.opened_at ? $t('Opened') : '', row.clicked_at ? $t('Clicked') : '',
                        row.purchased_at ? $t('Purchased') : ''].filter(Boolean).join(', ') || '—')}</td>
                    <td>${row.can_resend ? `<button type="button" class="ke-quiet" data-safe-resend="${esc(row.delivery_id)}">${t('Resend')}</button>` : ''}</td></tr>`;
            list.innerHTML = rows.length ? `<div class="ke-delivery-scroll"><table><thead><tr>
                ${['Time', 'Store', 'Order', 'Template', 'Recipient', 'Status', 'Activity', 'Action'].map(
                    item => `<th scope="col">${t(item)}</th>`
                ).join('')}</tr></thead><tbody>${rows.map(cells).join('')}</tbody></table></div>` :
                `<p>${t('No matching deliveries.')}</p>`;
            if (pages.length > 1 || next) {
                list.insertAdjacentHTML('beforeend', `<div class="ke-actions">
                    <button type="button" data-delivery-prev ${pages.length > 1 ? '' : 'disabled'}>${t('Previous')}</button>
                    <button type="button" data-delivery-next ${next ? '' : 'disabled'}>${t('Next')}</button></div>`);
            }
        }

        form.addEventListener('submit', event => {
            event.preventDefault();
            return run(async () => {
                filters = Object.fromEntries(new FormData(form));
                pages = [null];
                await load(true);
            });
        });
        panel.addEventListener('click', event => {
            const button = event.target.closest('button');
            if (!button) return;
            if (button.hasAttribute('data-delivery-prev') || button.hasAttribute('data-delivery-next')) {
                const more = button.hasAttribute('data-delivery-next');
                if ((more && !next) || (!more && pages.length < 2)) return;
                return run(async () => {
                    const previous = pages.slice();
                    if (more) pages.push(next);
                    else pages.pop();
                    try {
                        await load();
                    } catch (error) {
                        pages = previous;
                        throw error;
                    }
                });
            }
            if (button.hasAttribute('data-safe-resend')) {
                selected = rows.find(row => Number(row.delivery_id) === Number(button.dataset.safeResend));
                if (!selected) return;
                confirmation.innerHTML = `<p>${t('Send a new plain-text sales notice to the original recipient?')}
                    <strong>${esc(selected.recipient_mask)}</strong></p><div class="ke-actions">
                    ${selected.can_regenerate ? `<label class="ke-check"><input type="checkbox" data-regenerate>${t('Instead send the currently assigned design with fresh order details and no attachments.')}</label>` : ''}
                    <button type="button" data-resend-back>${t('Cancel')}</button>
                    <button type="button" class="ke-primary" data-resend-apply>${t('Send notice')}</button></div>`;
                confirmation.hidden = false;
                confirmation.querySelector('[data-resend-back]').focus();
            } else if (button.hasAttribute('data-resend-back')) {
                confirmation.hidden = true;
                selected = null;
            } else if (button.hasAttribute('data-resend-apply') && selected) {
                return run(async () => {
                    await api('delivery_resend', {id: Number(selected.delivery_id), confirm: true,
                        regenerate: !!confirmation.querySelector('[data-regenerate]')?.checked});
                    confirmation.hidden = true;
                    selected = null;
                    tell($t('Sales notice submitted to the mail transport.'));
                    await load(true);
                });
            }
        });
        return load(true);
    }

    return {render};
});

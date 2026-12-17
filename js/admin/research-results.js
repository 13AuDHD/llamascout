(function () {
    'use strict';
    document.querySelectorAll('[data-research-selection]').forEach(function (form) {
        const choices = Array.from(form.querySelectorAll('[data-research-choice]'));
        const count = form.querySelector('[data-research-count]');
        const selectedActions = form.querySelectorAll('[data-research-save-selected], [data-research-requires-selection]');
        const update = function () {
            const selected = choices.filter(function (choice) { return choice.checked; }).length;
            if (count) count.textContent = selected + ' selected';
            selectedActions.forEach(function (button) { button.disabled = selected === 0; });
        };
        form.querySelectorAll('[data-research-select]').forEach(function (button) {
            button.hidden = false;
            button.addEventListener('click', function () {
                choices.forEach(function (choice) { choice.checked = button.dataset.researchSelect === 'all'; });
                update();
            });
        });
        form.addEventListener('change', update);
        window.addEventListener('pageshow', update);
        update();
    });
})();

/* Progressively enhance the native per-rate disclosure rows. With JS off
 * every review and its form controls remain accessible below the rate. */
(function () {
    'use strict';
    document.querySelectorAll('[data-research-rate-toggle]').forEach(function (button) {
        const detail = document.getElementById(button.getAttribute('aria-controls'));
        if (!detail) return;
        if (button.dataset.rateBound) return;
        button.dataset.rateBound = '1';
        const disclosure = detail.querySelector('details');
        if (!disclosure) return;
        detail.hidden = true;
        button.hidden = false;
        button.addEventListener('click', function () {
            const open = detail.hidden;
            detail.hidden = !open;
            disclosure.open = open;
            button.setAttribute('aria-expanded', String(open));
        });
        disclosure.addEventListener('toggle', function () {
            if (!disclosure.open) {
                detail.hidden = true;
                button.setAttribute('aria-expanded', 'false');
            }
        });
        detail.addEventListener('change', function (event) {
            const control = event.target;
            if (!control.name || !/\[(?:groups|include|exclude)\](?:\[\])?$|\[matched\]$/.test(control.name)) return;
            const select = detail.previousElementSibling?.querySelector('[data-research-rate-selected]');
            if (!select) return;
            const controls = Array.from(detail.querySelectorAll('input[type="checkbox"]'));
            const groupOrSite = controls.some(function (input) {
                return input.checked && /\[(?:groups|include)\]\[\]$/.test(input.name);
            });
            const matched = controls.some(function (input) {
                return input.checked && /\[matched\]$/.test(input.name);
            });
            const excludes = controls.filter(function (input) { return /\[exclude\]\[\]$/.test(input.name); });
            select.checked = groupOrSite || (matched && (!excludes.length || excludes.some(function (input) { return !input.checked; })));
        });
    });
})();

/* The row selects the price; the nested controls select its Sites.
 * Keep both native controls in sync without inventing a separate payload. */
(function () {
    'use strict';
    document.querySelectorAll('[data-research-rate-form]').forEach(function (form) {
        if (form.dataset.rateSaveBound) return;
        form.dataset.rateSaveBound = '1';
        const rows = Array.from(form.querySelectorAll('[data-research-rate-selected]'));
        // Keep the original controls as the sole POST payload and no-script fallback.
        form.querySelectorAll('[data-rate-pool]').forEach(function (pool) {
            const sites = Array.from(pool.querySelectorAll('[data-rate-site]'));
            const rates = pool.dataset.ratePool.split(',').map(function (index) {
                const row = rows.find(input => input.value === index);
                if (!row) return null;
                const tr = row.closest('tr');
                const detail = tr.nextElementSibling;
                const controls = Array.from(detail.querySelectorAll('input[type="checkbox"]'));
                const members = controls.filter(input => /\[(include|exclude)\]\[\]$/.test(input.name));
                const byId = new Map(members.map(input => [input.value, input]));
                if (sites.some(site => !byId.has(site.dataset.rateSite))) return null;
                const matched = controls.find(input => input.name.endsWith('[matched]'));
                return {index, row, tr, detail, controls, byId, matched};
            });
            if (rates.some(rate => !rate)) return;
            const parts = Array.from(pool.querySelectorAll('[data-rate-part]'));
            const sync = function () {
                const assignments = new Map(sites.map(site => [site.dataset.rateSite, site.value]));
                const pending = sites.filter(site => site.value === '').length;
                pool.querySelector('[data-rate-remaining]').textContent = pending + ' unassigned';
                parts.forEach(function (part) {
                    const values = new Set(Array.from(part.querySelectorAll('[data-rate-site]'), site => site.value));
                    part.querySelector('[data-rate-bulk]').value = values.size === 1 ? [...values][0] : 'mixed';
                });
                rates.forEach(function (rate) {
                    rate.controls.forEach(input => { input.checked = false; });
                    rate.row.checked = sites.some(site => site.value === rate.index);
                    if (!rate.row.checked) return;
                    rate.byId.forEach(function (input, id) {
                        const chosen = assignments.get(id) === rate.index;
                        if (input.name.endsWith('[exclude][]')) {
                            input.checked = !chosen;
                            if (chosen && rate.matched) rate.matched.checked = true;
                        } else input.checked = chosen;
                    });
                });
            };
            rates.forEach(function (rate) {
                const fields = pool.querySelector('[data-rate-fields="' + rate.index + '"]');
                rate.tr.querySelectorAll('input[type="number"]').forEach(function (input, i) {
                    const label = document.createElement('label');
                    label.textContent = ['Base', 'Weekend', 'Holiday'][i];
                    label.append(input);
                    fields.append(label);
                    if (!i) input.addEventListener('input', function () {
                        pool.querySelectorAll('option[value="' + rate.index + '"]').forEach(function (option) {
                            option.textContent = input.value === '' ? 'Missing base' : '$' + Number(input.value).toFixed(2);
                        });
                    });
                });
                rate.tr.hidden = true;
                rate.detail.hidden = true;
                const table = rate.tr.closest('table');
                if (!table.querySelector('[data-research-rate-row]:not([hidden])')) table.parentElement.hidden = true;
            });
            pool.addEventListener('change', function (event) {
                if (event.target.matches('[data-rate-bulk]')) {
                    event.target.closest('tr').querySelectorAll('[data-rate-site]').forEach(site => { site.value = event.target.value; });
                }
                sync();
            });
            window.addEventListener('pageshow', sync);
            sync();
            pool.hidden = false;
        });
        const summary = form.querySelector('[data-research-rate-summary]');
        const error = form.querySelector('[data-research-rate-error]');
        const submit = form.querySelector('[data-research-rate-submit]');
        const update = function () {
            const n = rows.filter(function (row) { return row.checked; }).length;
            if (summary) summary.textContent = n + ' price rows selected';
            if (submit) submit.disabled = n === 0;
        };
        form.addEventListener('change', function () {
            if (error) error.hidden = true;
            update();
        });
        form.addEventListener('submit', function (event) {
            if (!rows.some(function (row) { return row.checked; })) {
                event.preventDefault();
                if (error) {
                    error.textContent = 'Select at least one price row.';
                    error.hidden = false;
                }
                return;
            }
            if (submit) {
                submit.disabled = true;
                submit.textContent = 'Saving…';
            }
        });
        window.addEventListener('pageshow', function () {
            if (submit) submit.textContent = 'Save selected rates';
            update();
        });
        update();
    });
})();

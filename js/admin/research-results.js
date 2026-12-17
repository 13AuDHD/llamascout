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

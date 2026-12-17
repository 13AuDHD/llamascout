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
            if (!control.checked || !control.name || !/\[(?:groups|include)\]\[\]$/.test(control.name)) return;
            const select = detail.previousElementSibling?.querySelector('[data-research-rate-selected]');
            if (select) select.checked = true;
        });
    });
})();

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

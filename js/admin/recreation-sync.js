(() => {
    'use strict';
    async function sync(form, retry) {
        const button = form.querySelector('button');
        const status = form.querySelector('[role=status]');
        if (button.disabled) return;
        button.disabled = true;
        status.textContent = 'Checking Recreation.gov…';
        try {
            const body = new FormData(form);
            if (retry) body.set('retry', '1');
            const response = await fetch(form.action, {method:'POST', body, credentials:'same-origin'});
            const result = await response.json();
            if (!result.message) throw new Error();
            status.textContent = 'Recreation.gov: ' + result.message;
        } catch {
            status.textContent = 'Could not confirm Recreation.gov sync. Check Seasons & Rates before retrying.';
        } finally {
            button.disabled = false;
        }
    }
    const forms = document.querySelectorAll('[data-recreation-sync]');
    for (const form of forms) form.addEventListener('submit', event => {
        event.preventDefault();
        sync(form, true);
    });
    // Keep batch imports to a single provider job in flight on shared hosting.
    (async () => {
        for (const form of forms) if (form.dataset.recreationSync === 'auto') await sync(form, false);
    })();
})();

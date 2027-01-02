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
            const batch = form.dataset.recreationSync === 'batch';
            const review = form.querySelector('[data-review]');
            if (batch) review.replaceChildren();
            do {
                const response = await fetch(form.action, {method:'POST', body, credentials:'same-origin'});
                const result = await response.json();
                if (!result.message) throw new Error();
                status.textContent = 'Recreation.gov: ' + result.message;
                if (form.dataset.recreationRetryOnly !== undefined) button.hidden = response.ok && result.retry_recommended !== true;
                if (batch && result.review) {
                    const link = document.createElement('a');
                    link.href = '/ridb-facility.php?id=' + encodeURIComponent(result.review);
                    link.textContent = 'Review facility ' + result.review;
                    review.append(link, document.createElement('br'));
                }
                if (!batch || !result.more) break;
                body.set('batch', 'next');
                await new Promise(resolve => setTimeout(resolve, 2000));
            } while (true);
        } catch {
            status.textContent = 'Could not confirm Recreation.gov sync. Check Seasons & Rates before retrying.';
            if (form.dataset.recreationRetryOnly !== undefined) button.hidden = false;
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

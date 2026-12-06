(() => {
    'use strict';
    const root = document.querySelector('[data-nps-place-bulk]');
    if (!root) return;
    const run = root.querySelector('[data-bulk-run]');
    const pause = root.querySelector('[data-bulk-pause]');
    const clear = root.querySelector('[data-bulk-clear] button');
    const message = root.querySelector('[data-bulk-message]');
    const progress = root.querySelector('[data-bulk-progress]');
    const csrf = root.querySelector('[name="csrf_token"]').value;
    let job, running = false, stopping = false;
    try { job = JSON.parse(root.dataset.job); } catch { run.disabled = true; return; }
    function render() {
        progress.value = job.next;
        job.items.forEach((item, i) => {
            const row = root.querySelector('[data-bulk-row="' + i + '"]');
            row.querySelector('[data-bulk-status]').textContent = item.status;
            row.querySelector('[data-bulk-result]').textContent = item.message;
            const link = row.querySelector('[data-bulk-place]');
            if (item.place_id) { link.href = '/place.php?id=' + Number(item.place_id); link.hidden = false; }
        });
        message.textContent = job.next + ' / ' + job.items.length + ' processed';
    }
    pause.addEventListener('click', () => {
        stopping = true;
        pause.disabled = true;
        message.textContent = 'Pausing after the current campground.';
    });
    window.addEventListener('pagehide', () => { stopping = true; });
    run.addEventListener('click', async () => {
        if (running) return;
        running = true; stopping = false; run.disabled = true; pause.disabled = false; clear.disabled = true;
        try {
            // Explicit user action only; no auto-resume on GET or page load.
            while (job.next < job.items.length && !stopping) {
                await new Promise(resolve => window.setTimeout(resolve, 3000));
                if (stopping) break;
                const response = await fetch(root.dataset.endpoint, {
                    method: 'POST', credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                    body: new URLSearchParams({csrf_token: csrf, token: job.token, next: String(job.next)})
                });
                if (response.redirected) throw new Error('Session changed. Reload before resuming.');
                const result = await response.json();
                if (!response.ok || !result.ok) throw new Error(result.message || 'Import stopped. Reload before resuming.');
                job = result.job; render();
                if (job.items[job.next - 1].status === 'error') {
                    stopping = true;
                    message.textContent += '. Paused after error. Inspect the failed campground before resuming.';
                    break;
                }
            }
            if (job.next === job.items.length) message.textContent += '. Batch complete.';
            else if (stopping && !message.textContent.includes('Paused after error')) message.textContent += '. Paused.';
        } catch (error) {
            message.textContent = 'Stopped: ' + (error.message || 'Connection interrupted') + ' Reload to see saved progress.';
            stopping = true;
        } finally {
            running = false; pause.disabled = true; clear.disabled = false;
            run.disabled = job.next >= job.items.length;
        }
    });
})();

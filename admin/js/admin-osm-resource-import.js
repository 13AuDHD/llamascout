(() => {
    'use strict';
    const state = document.querySelector('[data-resource-state]');
    if (state) state.addEventListener('change', () => state.form.submit());
    function openTarget() {
        const id = location.hash.slice(1);
        if (!id) return;
        const target = document.getElementById(id);
        if (!target) return;
        for (let node=target; node; node=node.parentElement) {
            if (node.tagName==='DETAILS') node.open=true;
        }
        target.scrollIntoView({block:'start'});
    }
    if (location.hash) openTarget();
    window.addEventListener('hashchange',openTarget);
    const root = document.querySelector('[data-osm-import-controls]');
    if (!root) return;
    const resume = root.querySelector('[data-osm-resume]');
    const pause = root.querySelector('[data-osm-pause]');
    const status = root.querySelector('[data-osm-status]');
    const progress = root.querySelector('[data-osm-progress]');
    let serverJob = root.dataset.serverJob === '1';
    let running = false;
    let pending = false;
    let timer = null;
    let retries = 0;
    let phase = 'download';
    function controls() {
        resume.disabled = running || pending;
        pause.disabled = !running;
    }
    function stop(message) {
        running = false;
        if (timer !== null) clearTimeout(timer);
        timer = null;
        status.textContent = message;
        controls();
    }
    function schedule(ms) {
        if (running) timer = setTimeout(step,ms);
    }
    async function step() {
        timer = null;
        if (!running || pending) return;
        pending = true;
        controls();
        try {
            const response = await fetch('/resource-map-data-step.php',{
                method:'POST',credentials:'same-origin',cache:'no-store',
                body:new URLSearchParams({csrf_token:root.dataset.csrf,region:root.dataset.region || '',phase}),
                headers:{Accept:'application/json'}
            });
            let payload;
            try { payload = await response.json(); }
            catch (_) { throw new Error('Import response unavailable. Reload Admin or resume.'); }
            if (!response.ok || !payload.ok) {
                if (payload.retry && running && retries < 4) {
                    retries++;
                    status.textContent = payload.error + ' Retrying...';
                    schedule(5000 * retries);
                    return;
                }
                throw new Error(payload.error || 'Import failed. Resume or restart the affected state.');
            }
            retries = 0;
            if (phase === 'process') {
                if (payload.waiting) {
                    stop(payload.message);
                    return;
                }
                const job=payload.processing;
                if (!job) throw new Error('Processing response unavailable. Resume to continue.');
                const totals=Number(job.reconciled).toLocaleString()+' matched · '+Number(job.updated_resources).toLocaleString()
                    +' updated · '+Number(job.published).toLocaleString()+' published · '+Number(job.held).toLocaleString()+' held';
                const stage=job.phase==='reconcile'?'Matching existing Resources':job.phase==='publish'?'Publishing eligible Resources':'Processing complete';
                status.textContent=stage+' · '+totals;
                if (payload.done) {
                    progress.max=100;
                    progress.value=100;
                    stop('Complete · '+totals+'. Refresh status to view the updated inventory.');
                } else if (running) {
                    progress.removeAttribute('value');
                    schedule(1000);
                } else stop('Paused. '+totals);
                return;
            }
            if (payload.waiting) { stop(payload.message); return; }
            if (payload.recheck) { if (running) schedule(1250); return; }
            if (payload.done) {
                if (root.dataset.processingReady==='1') {
                    phase='process';
                    progress.removeAttribute('value');
                    status.textContent='Download finished. Processing saved state data…';
                    if (running) schedule(1000);
                    else stop('Paused before processing. Resume when ready.');
                } else {
                    progress.value=100;
                    stop('Download finished. Run the processing SQL migration to enable automatic publication.');
                }
                return;
            }
            const job = payload.job;
            if (!job) throw new Error('State progress unavailable. Resume to check again.');
            serverJob = Boolean(payload.server);
            pause.textContent = serverJob ? 'Pause monitoring' : 'Pause';
            if (job.percent === null) progress.removeAttribute('value');
            else progress.value = job.percent;
            const stage = serverJob ? (job.status === 'queued' ? 'waiting for server worker' : 'server import in progress')
                : (job.status === 'complete' ? 'complete' : job.percent + '% scanned');
            status.textContent = job.name + ': ' + stage
                + ' · ' + Number(job.rows).toLocaleString() + ' service records. '
                + (job.message || '');
            if (!running) {
                stop(serverJob ? 'Monitoring paused. Server job may continue.' : 'Paused after saving the current step. Resume when ready.');
                return;
            }
            schedule(serverJob ? 8000 : 1250);
        } catch (error) {
            stop(error.message + ' Previously imported data remains available.');
        } finally {
            pending = false;
            controls();
        }
    }
    function start() {
        if (running || pending) return;
        running = true;
        phase = 'download';
        retries = 0;
        status.textContent = 'Starting the selected state...';
        controls();
        step();
    }
    resume.addEventListener('click',start);
    pause.addEventListener('click',() => stop(serverJob
        ? 'Monitoring paused. The scheduled server worker may continue.'
        : (pending ? 'Pausing after the current step finishes...' : 'Paused. Progress is saved.')));
    if (root.dataset.autoRun === '1') start();
    else controls();
})();

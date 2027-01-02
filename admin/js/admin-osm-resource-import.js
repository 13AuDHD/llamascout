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
    const overview=document.querySelector('[data-osm-overview]');
    let overviewPending=false;
    async function refreshOverview() {
        if(!overview||overviewPending||document.hidden)return;
        overviewPending=true;
        try {
            const response=await fetch('/resource-map-data-step.php',{method:'POST',credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'},body:new URLSearchParams({csrf_token:overview.dataset.csrf,region:overview.dataset.region,phase:'overview'})});
            const payload=await response.json();
            if(!response.ok||!payload.ok)throw new Error('Queue status unavailable');
            const data=payload.overview;
            overview.querySelector('[data-overview-worker]').textContent=data.active?'Server working on '+data.rows[data.active].name+': '+data.rows[data.active].stage:data.running?'Server worker active; checking job':'No active server worker detected';
            overview.querySelector('[data-overview-report]').textContent=data.worker?data.worker.message+' · '+new Date(data.worker.at).toLocaleString():'No worker report yet';
            overview.querySelector('[data-overview-summary]').textContent=Object.entries({complete:'Complete',active:'Working',queued:'Waiting',attention:'Needs attention',idle:'Not queued'}).map(([key,label])=>label+': '+data.summary[key]).join(' · ');
            overview.querySelector('[data-overview-warning]').textContent=!data.processing_ready?'Resource processing setup is incomplete; saved sources cannot publish automatically.':!data.requester_ready?'Publication authorization migration is missing.':'';
            for(const [region,row] of Object.entries(data.rows)){
                const tr=overview.querySelector('[data-overview-row="'+region+'"]');
                if(!tr)continue;
                tr.dataset.overviewGroup=row.group||'idle';
                tr.querySelector('[data-overview-stage]').textContent=row.stage;
                tr.querySelector('[data-overview-detail]').textContent=row.detail;
                const change=tr.querySelector('[data-overview-change]');
                change.textContent=row.updated?String(row.updated).slice(0,10):'—';
                change.title=row.updated||'';
                for(const el of tr.querySelectorAll('[data-overview-count]')) {
                    const value=row[el.dataset.overviewCount];
                    el.textContent=value==null?'—':Number(value).toLocaleString();
                }
            }
            overview.querySelector('[data-overview-updated]').textContent='Last checked '+new Date(data.checked_at).toLocaleString()+'. Closing this page does not stop server imports.';
            const selected=data.rows[overview.dataset.region];
            if(selected && document.querySelector('[data-osm-import-controls][data-server-job="1"]')){
                document.querySelector('[data-osm-status]').textContent=selected.stage+' · '+selected.detail;
                for(const [key,value] of Object.entries({published:selected.published,archived:selected.archived,held:selected.held,boundaries:selected.outlines,reconciled:selected.reconciled,updated:selected.updated_resources})){
                    const el=document.querySelector('[data-state-metric="'+key+'"]');if(el)el.textContent=value==null?'—':Number(value).toLocaleString();
                }
                const bar=document.querySelector('[data-osm-progress]');
                if(bar){bar.hidden=selected.percent==null;if(!bar.hidden)bar.value=selected.percent;}
                if(selected.source_date)document.querySelector('[data-state-snapshot]').textContent=selected.source_date;
                const button=document.querySelector('[data-osm-resume]');
                if(button&&button.disabled&&(selected.group==='complete'||selected.stage==='Failed')){
                    button.disabled=false;
                    button.textContent=selected.group==='complete'?'Refresh state':'Retry import';
                }
            }
        } catch (_) {
            overview.querySelector('[data-overview-updated]').textContent='Status refresh failed. Displaying last known results; reload to check again.';
        } finally {overviewPending=false;}
    }
    if(overview){setInterval(refreshOverview,30000);document.addEventListener('visibilitychange',refreshOverview);}
    const root = document.querySelector('[data-osm-import-controls]');
    if (!root || root.dataset.serverJob==='1') return;
    const resume = document.querySelector('[data-osm-resume]');
    const pause = root.querySelector('[data-osm-pause]');
    const status = root.querySelector('[data-osm-status]');
    const progress = root.querySelector('[data-osm-progress]');
    const phaseLabel = root.querySelector('[data-osm-phase]');
    const setMetric=(key,value)=>{const el=document.querySelector('[data-state-metric="'+key+'"]');if(el)el.textContent=value==null?'\u2014':Number(value).toLocaleString();};
    let metricsPending=false;
    async function refreshMetrics() {
        if(metricsPending)return;
        metricsPending=true;
        try {
            const response=await fetch('/resource-map-data-step.php',{method:'POST',credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'},body:new URLSearchParams({csrf_token:root.dataset.csrf,region:root.dataset.region,phase:'statistics'})});
            const data=await response.json();
            if(!response.ok||!data.ok)throw new Error('State totals unavailable');
            for(const [key,value] of Object.entries(data.metrics))setMetric(key,value);
            for(const [selector,value] of [['[data-state-snapshot]',data.snapshot_date],['[data-state-boundary-snapshot]',data.boundary_date]]){
                const el=document.querySelector(selector);if(el)el.textContent=value||'Not imported';
            }
        } catch (_) { status.textContent+=' Reload to refresh totals.'; }
        finally {metricsPending=false;}
    }
    window.addEventListener('osm-state-complete',refreshMetrics);
    window.addEventListener('osm-state-changed',refreshMetrics);
    let serverJob = root.dataset.serverJob === '1';
    let running = false;
    let pending = false;
    let timer = null;
    let retries = 0;
    let phase = 'download';
    const initialLabel=resume.textContent.trim();
    let nextLabel=initialLabel;
    function controls() {
        resume.disabled = running || pending;
        resume.textContent=running?'Updating…':nextLabel;
        pause.hidden=!running;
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
    function retry(message,after=0) {
        if (!running) return false;
        if (++retries>8) return false;
        const delay=Math.max(Math.min(120,5*2**(retries-1)),Math.min(900,Math.max(0,Number(after)||0)));
        status.textContent=message+' Retrying in '+delay+' seconds ('+retries+'/8). Saved progress retained.';
        schedule(delay*1000);
        return true;
    }
    async function step() {
        timer = null;
        if (!running || pending) return;
        pending = true;
        controls();
        try {
            let response;
            try {
                response = await fetch('/resource-map-data-step.php',{
                    method:'POST',credentials:'same-origin',cache:'no-store',
                    body:new URLSearchParams({csrf_token:root.dataset.csrf,region:root.dataset.region || '',phase,attempt:String(retries)}),
                    headers:{Accept:'application/json'}
                });
            } catch (_) {
                if(retry('Connection interrupted.'))return;
                throw new Error('Connection interrupted. Resume from saved progress.');
            }
            let payload;
            try { payload=await response.json(); }
            catch (_) {
                const message='Server returned HTTP '+response.status+' instead of an import response.';
                if ([408,429,500,502,503,504,520,522,524].includes(response.status)&&retry(message,response.headers.get('Retry-After')))return;
                throw new Error(message);
            }
            if (!response.ok || !payload.ok) {
                const message=payload.error||'Import request failed (HTTP '+response.status+').';
                if ((payload.retry||[408,429,502,503,504,520,522,524].includes(response.status))&&retry(message,payload.retry_after||response.headers.get('Retry-After')))return;
                throw new Error(message);
            }
            retries = 0;
            if (phase === 'property') {
                if (payload.done) {
                    phase='process';
                    status.textContent='Property identification complete. Processing saved Resources…';
                } else {
                    status.textContent='Identifying properties · '+Number(payload.checked).toLocaleString()+' locations checked · '+Number(payload.matched).toLocaleString()+' matched in this batch';
                }
                progress.hidden=true;
                if(running)schedule(1500);else stop('Paused. Property checks saved.');
                return;
            }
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
                if(phaseLabel)phaseLabel.textContent=stage;
                setMetric('reconciled',job.reconciled);
                setMetric('updated',job.updated_resources);
                status.textContent=stage+' · '+totals;
                if (payload.done) {
                    progress.max=100;
                    progress.value=100;
                    progress.hidden=false;
                    nextLabel='Refresh';
                    stop('Complete · '+totals+'.');
                    window.dispatchEvent(new Event('osm-state-complete'));
                } else if (running) {
                    progress.hidden=true;
                    schedule(1000);
                } else stop('Paused. '+totals);
                return;
            }
            if (payload.waiting) { stop(payload.message); return; }
            if (payload.recheck) { if (running) schedule(1250); return; }
            if (payload.done) {
                if (root.dataset.processingReady==='1') {
                    phase='property';
                    progress.hidden=true;
                    if(phaseLabel)phaseLabel.textContent='Processing saved state data';
                    status.textContent='Download finished. Identifying mapped properties…';
                    if (running) schedule(1000);
                    else stop('Paused before processing. Resume when ready.');
                } else {
                    progress.hidden=true;
                    if(phaseLabel)phaseLabel.textContent='Download complete; processing unavailable';
                    window.dispatchEvent(new Event('osm-state-changed'));
                    stop('Download finished. Run the processing SQL migration to enable automatic publication.');
                }
                return;
            }
            const job = payload.job;
            if (!job) throw new Error('State progress unavailable. Resume to check again.');
            serverJob = Boolean(payload.server);
            if (serverJob) { location.reload(); return; }
            pause.textContent = serverJob ? 'Pause monitoring' : 'Pause';
            if (job.percent === null) progress.hidden=true;
            else {progress.hidden=false;progress.value = job.percent;}
            const stage = serverJob ? (job.status === 'queued' ? 'waiting for server worker' : 'server import in progress')
                : (job.status === 'complete' ? 'complete' : job.percent + '% scanned');
            if(phaseLabel)phaseLabel.textContent=stage;
            status.textContent = job.name + ': ' + stage
                + ' · ' + Number(job.rows).toLocaleString() + ' service records. '
                + (job.message || '');
            if(job.status==='complete')progress.hidden=true;
            if (!running) {
                stop(serverJob ? 'Monitoring paused. Server job may continue.' : 'Paused after saving the current step. Resume when ready.');
                return;
            }
            schedule(serverJob ? 8000 : 1250);
        } catch (error) {
            nextLabel='Resume / retry';
            if(phaseLabel)phaseLabel.textContent='Stopped';
            stop(error.message + ' Previously imported data remains available.');
        } finally {
            pending = false;
            controls();
        }
    }
    function start() {
        if (running || pending) return;
        running = true;
        nextLabel='Resume';
        phase = 'download';
        retries = 0;
        status.textContent = 'Starting the selected state...';
        controls();
        step();
    }
    pause.addEventListener('click',() => stop(serverJob
        ? 'Monitoring paused. The scheduled server worker may continue.'
        : (pending ? 'Pausing after the current step finishes...' : 'Paused. Progress is saved.')));
    if (root.dataset.autoRun === '1') start();
    else controls();
})();

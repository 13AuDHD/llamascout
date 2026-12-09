(() => {
    'use strict';
    // Changing either selector immediately applies the intended scope.
    for (const form of document.querySelectorAll('[data-publication-preview],[data-inventory-preview]')) {
        for (const select of form.querySelectorAll('select')) {
            select.addEventListener('change', () => form.requestSubmit());
        }
    }
    const root=document.querySelector('[data-resource-bulk-publication]');
    if (!root) return;
    const start=root.querySelector('[data-publication-start]');
    const pause=root.querySelector('[data-publication-pause]');
    const status=root.querySelector('[data-publication-status]');
    let running=false,pending=false,timer=null,published=0,review=0;
    function controls() {
        start.disabled=running||pending;
        pause.disabled=!running;
    }
    function stop(message) {
        running=false;
        clearTimeout(timer);
        timer=null;
        status.textContent=message;
        controls();
    }
    async function step() {
        if (!running||pending) return;
        pending=true;
        controls();
        try {
            const response=await fetch('/resource-publication-step.php',{
                method:'POST',credentials:'same-origin',cache:'no-store',
                body:new URLSearchParams({region:root.dataset.region,category:root.dataset.category,csrf_token:root.dataset.csrf}),
                headers:{Accept:'application/json'}
            });
            const data=await response.json();
            if (!response.ok||!data.ok) throw new Error(data.error||'Publication failed.');
            published+=Number(data.published)||0;
            review+=Number(data.review)||0;
            const summary=published.toLocaleString()+' published; '+review.toLocaleString()+' held for review this session.';
            if (data.done) {
                stop('Complete. '+summary+' Refresh the preview to update the list.');
                return;
            }
            if (!running) { stop('Paused. '+summary); return; }
            status.textContent=summary;
            timer=setTimeout(step,1000);
        } catch (error) {
            stop(error.message+' Earlier completed batches are saved. Start again to resume.');
        } finally { pending=false;controls(); }
    }
    start.addEventListener('click',()=>{
        if (running||pending) return;
        running=true;
        status.textContent='Publishing selected scope and service…';
        controls();
        step();
    });
    pause.addEventListener('click',()=>stop(pending?'Pausing after current batch…':'Paused. Completed batches are saved.'));
    controls();
})();

(() => {
    'use strict';
    const root=document.querySelector('[data-osm-cleanup]');
    if (!root) return;
    const region=root.querySelector('[data-cleanup-region]');
    const preview=root.querySelector('[data-cleanup-preview]');
    const apply=root.querySelector('[data-cleanup-apply]');
    const pause=root.querySelector('[data-cleanup-pause]');
    const status=root.querySelector('[data-cleanup-status]');
    let running=false,pending=false,timer=null,ready=false,mode='',cursor=0,batch='',scope='';
    let totals={archived:0,reclassified:0,kept:0,preserved:0};
    function controls() {
        const busy=running||pending;
        region.disabled=busy;
        preview.disabled=busy;
        apply.disabled=busy||!ready||scope!==region.value;
        pause.disabled=!running;
    }
    function summary() {
        return Object.entries(totals).map(([key,value])=>value.toLocaleString()+' '+key).join('; ')+'.';
    }
    function stop(message) {
        running=false;
        clearTimeout(timer);
        timer=null;
        status.textContent=message;
        controls();
    }
    async function step() {
        if (!running||pending) return;
        pending=true;
        controls();
        try {
            const response=await fetch('/resource-publication-step.php',{
                method:'POST',credentials:'same-origin',cache:'no-store',
                headers:{Accept:'application/json'},
                body:new URLSearchParams({region:scope,csrf_token:root.dataset.csrf,cleanup_mode:mode,cursor:String(cursor),batch})
            });
            const data=await response.json();
            if (!response.ok||!data.ok) throw new Error(data.error||'Cleanup failed.');
            batch=data.batch;
            cursor=Number(data.cursor);
            for (const key of Object.keys(totals)) totals[key]+=Number(data[key])||0;
            if (data.done) {
                ready=mode==='preview'&&running;
                stop((mode==='preview'?'Preview complete. Would be: ':'Cleanup complete. ')+summary());
                return;
            }
            if (!running) { stop('Paused. '+summary()+' Preview again to resume.'); return; }
            status.textContent=(mode==='preview'?'Preview: ':'Cleanup: ')+summary();
            timer=setTimeout(step,1000);
        } catch (error) {
            ready=false;
            stop(error.message+' Earlier committed changes are saved. Preview again.');
        } finally {
            pending=false;
            controls();
        }
    }
    function start(nextMode) {
        if (running||pending) return;
        if (nextMode==='apply'&&(!ready||scope!==region.value)) return;
        if (nextMode==='apply'&&!window.confirm('Apply the previewed cleanup to '+region.options[region.selectedIndex].text+'? Archived records are retained.')) return;
        mode=nextMode;
        if (mode==='preview') { batch=''; scope=region.value; }
        ready=false;cursor=0;
        totals={archived:0,reclassified:0,kept:0,preserved:0};
        running=true;
        status.textContent=mode==='preview'?'Scanning published Resources…':'Applying cleanup…';
        controls();
        step();
    }
    region.addEventListener('change',()=>{ ready=false;batch='';status.textContent='';controls(); });
    preview.addEventListener('click',()=>start('preview'));
    apply.addEventListener('click',()=>start('apply'));
    pause.addEventListener('click',()=>{ready=false;stop(pending?'Pausing after current batch…':'Paused. '+summary()+' Preview again to resume.');});
    controls();
})();

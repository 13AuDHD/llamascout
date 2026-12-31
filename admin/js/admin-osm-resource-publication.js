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
                window.dispatchEvent(new Event('osm-state-changed'));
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
    const missing=root.querySelector('[data-cleanup-missing]');
    const review=root.querySelector('[data-cleanup-review]');
    const reviewSummary=root.querySelector('[data-cleanup-review-summary]');
    const reviewReasons=root.querySelector('[data-cleanup-reasons]');
    const reviewRows=root.querySelector('[data-cleanup-review-rows]');
    let reasons=new Map(),shown=0;
    function resetReview() {
        reasons=new Map();shown=0;review.hidden=true;review.open=false;
        reviewRows.replaceChildren();reviewReasons.replaceChildren();
    }
    function addReview(rows) {
        for (const item of rows||[]) {
            reasons.set(item.reason,(reasons.get(item.reason)||0)+1);
            if (shown>=500) continue;
            const tr=document.createElement('tr');
            const name=document.createElement('td');
            const link=document.createElement('a');
            link.href='/resources.php?id='+encodeURIComponent(item.id);
            link.target='_blank';link.rel='noopener';link.textContent=item.name;
            name.append(link);tr.append(name);
            const reason=document.createElement('td');reason.textContent=item.reason;tr.append(reason);
            reviewRows.append(tr);shown++;
        }
        const total=[...reasons.values()].reduce((a,b)=>a+b,0);
        review.hidden=!total;
        reviewSummary.textContent=total.toLocaleString()+' preserved Resources'+(total>shown?' (first '+shown+' shown)':'');
        reviewReasons.textContent=[...reasons].sort((a,b)=>b[1]-a[1]).map(([reason,count])=>count.toLocaleString()+' '+reason).join(' · ');
    }
    const preview=root.querySelector('[data-cleanup-preview]');
    const apply=root.querySelector('[data-cleanup-apply]');
    const pause=root.querySelector('[data-cleanup-pause]');
    const status=root.querySelector('[data-cleanup-status]');
    let running=false,pending=false,timer=null,ready=false,mode='',cursor=0,batch='',scope='',state=null;
    let totals={archived:0,reclassified:0,kept:0,preserved:0};
    function controls() {
        const busy=running||pending;
        region.disabled=busy;
        missing.disabled=busy;
        preview.disabled=busy||!state?.ready;
        apply.disabled=busy||!ready||!state?.ready||scope!==region.value;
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
    async function request(action,extra={}) {
        const response=await fetch('/resource-publication-step.php',{
            method:'POST',credentials:'same-origin',cache:'no-store',
            headers:{Accept:'application/json'},
            body:new URLSearchParams({region:scope,csrf_token:root.dataset.csrf,cleanup_mode:action,...extra})
        });
        const data=await response.json();
        if (!response.ok||!data.ok) {
            const error=new Error(data.error||'Request failed.');
            error.retry=!!data.retry;
            throw error;
        }
        return data;
    }
    function stateMessage(data) {
        return data.status==='importing'&&!data.local
            ? data.message+' '+data.percent+'% · '+data.rows.toLocaleString()+' records.'
            : data.message;
    }
    async function checkStatus() {
        scope=region.value;
        ready=false;batch='';state=null;pending=true;resetReview();
        status.textContent='Checking '+region.options[region.selectedIndex].text+'…';
        controls();
        try {
            state=await request('status');
            status.textContent=stateMessage(state);
        } catch(error) {
            status.textContent=error.message;
        } finally { pending=false;controls(); }
    }
    async function step() {
        if (!running||pending) return;
        pending=true;
        controls();
        try {
            const data=await request(mode,{cursor:String(cursor),batch,archive_missing:missing.checked?'1':'0'});
            batch=data.batch;
            cursor=Number(data.cursor);
            for (const key of Object.keys(totals)) totals[key]+=Number(data[key])||0;
            addReview(data.preserved_rows);
            if (data.done) {
                ready=mode==='preview'&&running;
                stop((mode==='preview'?'Preview complete. Would be: ':'Cleanup complete. ')+summary());
                if(mode==='apply')window.dispatchEvent(new Event('osm-state-changed'));
                return;
            }
            if (!running) { stop('Paused. '+summary()); return; }
            status.textContent=(mode==='preview'?'Preview: ':'Cleanup: ')+summary();
            timer=setTimeout(step,1000);
        } catch (error) {
            ready=false;
            try { state=await request('status'); } catch (_) { state=null; }
            stop(error.message+(mode==='apply'?' Earlier committed changes are saved.':''));
        } finally { pending=false;controls(); }
    }
    function start(nextMode) {
        if (running||pending||!state?.ready) return;
        if (nextMode==='apply'&&(!ready||scope!==region.value)) return;
        if (nextMode==='apply'&&!window.confirm('Apply cleanup to '+region.options[region.selectedIndex].text+'?')) return;
        mode=nextMode;
        if (mode==='preview') { batch=''; scope=region.value; }
        ready=false;cursor=0;resetReview();
        totals={archived:0,reclassified:0,kept:0,preserved:0};
        running=true;
        status.textContent=mode==='preview'?'Scanning published Resources…':'Applying cleanup…';
        controls();
        step();
    }
    region.addEventListener('change',checkStatus);
    missing.addEventListener('change',()=>{ ready=false;batch='';resetReview();status.textContent='Preview cleanup with the selected option.';controls(); });
    preview.addEventListener('click',()=>start('preview'));
    apply.addEventListener('click',()=>start('apply'));
    pause.addEventListener('click',()=>{ready=false;stop(pending?'Pausing after current batch…':'Paused. '+summary());});
    const panel=root.closest('details');
    if (!panel || panel.open) checkStatus();
    if(panel)panel.addEventListener('toggle',()=>{if(panel.open&&!running&&!pending)checkStatus();});
    window.addEventListener('osm-state-complete',()=>{if((!panel||panel.open)&&!running&&!pending)checkStatus();});
})();

// An intentional group decision, not a side effect of opening the review page.
for (const form of document.querySelectorAll('[data-property-archive]')) {
    form.addEventListener('submit', event => {
        const count = Number(form.elements.namedItem('expected_count').value);
        if (!window.confirm('Archive '+count.toLocaleString()+' unpublished fixtures in this property group? Existing Resources will not change.')) event.preventDefault();
    });
}

for (const form of document.querySelectorAll('[data-published-property-archive]')) {
    form.addEventListener('submit', event => {
        if (!window.confirm('Archive the eligible published Resources in this preview? Protected Resources will remain active.')) event.preventDefault();
    });
}

for (const form of document.querySelectorAll('[data-published-property-selected]')) {
    const rows=Array.from(document.querySelectorAll('[data-property-resource-select]')).filter(input=>input.form===form);
    const counter=form.querySelector('[data-property-selection-count]');
    const archive=form.querySelector('[data-property-archive-selected]');
    function selection() {
        const checked=rows.filter(input=>input.checked);
        return {count:checked.length,protectedCount:checked.filter(input=>input.dataset.protected==='1').length};
    }
    function refreshSelection() {
        const {count,protectedCount}=selection();
        archive.disabled=count===0;
        counter.textContent=count.toLocaleString()+' selected'+(protectedCount?' · '+protectedCount.toLocaleString()+' protected by automatic cleanup':'')+'.';
    }
    for (const row of rows) row.addEventListener('change',refreshSelection);
    form.querySelector('[data-property-select-all]').addEventListener('click',()=>{
        for (const row of rows) row.checked=true;
        refreshSelection();
    });
    form.querySelector('[data-property-clear]').addEventListener('click',()=>{
        for (const row of rows) row.checked=false;
        refreshSelection();
    });
    form.addEventListener('submit',event=>{
        const {count,protectedCount}=selection();
        if (!count || !window.confirm('Archive '+count.toLocaleString()+' explicitly selected Resources'+(protectedCount?', including '+protectedCount.toLocaleString()+' protected from automatic cleanup':'')+'? They can be restored from Archived Resources.')) event.preventDefault();
    });
    refreshSelection();
}

(() => {
    'use strict';
    const status=document.querySelector('[data-property-group-status]');
    const buttons=Array.from(document.querySelectorAll('[data-property-group-archive]'));
    if (!status || !buttons.length) return;
    let busy=false;
    for (const button of buttons) {
        button.hidden=false;
        button.addEventListener('click',async()=>{
            if (busy) return;
            busy=true;
            for (const b of buttons) b.disabled=true;
            const property=button.form.elements.namedItem('property_id').value;
            const params={region:button.dataset.region,property_id:property,csrf_token:button.form.elements.namedItem('csrf_token').value};
            const name=button.dataset.name;
            let writing=false;
            async function request(body) {
                const response=await fetch('/resource-property-cleanup.php',{
                    method:'POST',credentials:'same-origin',cache:'no-store',
                    body,headers:{Accept:'application/json'}
                });
                const data=await response.json();
                if (!response.ok||!data.ok) throw new Error(data.error||'Property cleanup failed.');
                return data;
            }
            try {
                status.textContent='Checking '+name+'…';
                const preview=await request(new URLSearchParams({...params,mode:'preview'}));
                if (!Array.isArray(preview.rows)||!preview.token) throw new Error('Invalid preview response.');
                if (!preview.rows.length) {
                    button.closest('tr').remove();
                    status.textContent=name+' has no remaining published fixtures.';
                    return;
                }
                const protectedCount=preview.rows.filter(row=>row.reason).length;
                const count=preview.rows.length;
                const reasons=[...new Set(preview.rows.filter(row=>row.reason).map(row=>row.reason))].join('; ');
                const message='Archive all '+count.toLocaleString()+' published Resources at '+name+'?'
                    +(protectedCount?' This explicitly includes '+protectedCount.toLocaleString()+' protected from automatic cleanup ('+reasons+'). Use Preview cleanup to select exceptions.':'')
                    +' They can be restored from Archived Resources.';
                if (!window.confirm(message)) { status.textContent='No Resources changed.'; return; }
                const body=new URLSearchParams({...params,mode:'archive',preview_token:preview.token});
                for (const row of preview.rows) body.append('selected_resource_ids[]',String(row.id));
                writing=true;
                status.textContent='Archiving '+name+'…';
                const result=await request(body);
                if (Number(result.archived)!==count) throw new Error('Archive count differs from preview. Refresh the list.');
                button.closest('tr').remove();
                const detail=document.querySelector('#published-property-preview');
                if (detail?.dataset.propertyId===property) detail.replaceChildren();
                status.textContent=count.toLocaleString()+' Resources archived at '+name+'.'
                    +(document.querySelector('[data-property-group-archive]')?'':' Refresh to load any remaining property groups.');
                window.dispatchEvent(new Event('osm-state-changed'));
            } catch(error) {
                status.textContent=(error.message||'Property cleanup failed.')+(writing?' Check the current list before retrying.':'');
            } finally {
                busy=false;
                for (const b of buttons) b.disabled=false;
            }
        });
    }
})();

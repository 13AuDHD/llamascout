(() => {
    'use strict';
    const root=document.querySelector('[data-address-enrichment]');
    if (!root) return;
    const recovery=root.dataset.recovery==='1';
    const button=root.querySelector('[data-address-start]');
    const status=root.querySelector('[data-address-status]');
    const results=root.querySelector('[data-address-results]');
    const spent=document.querySelector('[data-batch-spent]');
    const remaining=document.querySelector('[data-batch-remaining]');
    const phase=root.querySelector('[data-batch-phase]'), timing=root.querySelector('[data-batch-timing]'), counts=root.querySelector('[data-batch-counts]'), bar=root.querySelector('[data-batch-bar]'), detail=root.querySelector('[data-batch-detail]');
    let view=JSON.parse(root.querySelector('[data-address-initial]').textContent), pending=false, timer=null, running=false, checked=0, saved=0, lastCount=0, lastSaved=0;
    let receivedAt=Date.now(), requestStarted=0, requestAction='', pollDeadline=0, failure='';
    const keys=['street_address','city','county','state_region','postal_code','country_code'];
    const labels=['Street address','City','County','State','ZIP code','Country'];
    function address(values) {
        return keys.map(k=>values[k]||'').filter(Boolean).join(', ')||'No address';
    }
    function duration(seconds) {
        seconds=Math.max(0,Math.floor(seconds));
        return Math.floor(seconds/60)+'m '+String(seconds%60).padStart(2,'0')+'s';
    }
    function schedule(action,delay) {
        if (timer!==null) clearTimeout(timer);
        if (action==='poll') pollDeadline=Date.now()+delay;
        timer=setTimeout(()=>{timer=null;request(action);},delay);
    }
    function progress() {
        const state=view.status;
        const age=Math.max(0,Math.floor((Date.now()-receivedAt)/1000));
        const active=['pending','received','submitting'].includes(state);
        const total=Number(view.batch_size||0), done=Number(view.summary?.checked||0), fields=Number(view.summary?.fields_saved||0);
        timing.textContent=total?' · Batch elapsed: '+duration(Number(view.elapsed_seconds||0)+(active?age:0)):'';
        counts.textContent=(total?done.toLocaleString()+' / '+total.toLocaleString()+' Resources processed in this batch · '+fields.toLocaleString()+' address fields saved. ':'')+'Session: '+checked.toLocaleString()+' processed, '+saved.toLocaleString()+' fields saved.';
        bar.hidden=!(state==='received'||state==='complete') || (pending&&requestAction!=='status');
        bar.max=Math.max(1,total);
        bar.value=Math.min(done,bar.max);
        detail.textContent='';
        if (failure) {phase.textContent='Stopped';detail.textContent=failure;return;}
        if (pending) {
            phase.textContent=requestAction==='start'?'Submitting coordinates to Geoapify':requestAction==='poll'?'Checking Geoapify for results':'Saving returned addresses';
            detail.textContent='Request active: '+duration((Date.now()-requestStarted)/1000)+(running?'':' · Pausing after this request.');

        } else if (state==='pending') {
            phase.textContent=running?'Waiting for Geoapify':'Paused · Geoapify batch pending';

            detail.textContent=total.toLocaleString()+' coordinates submitted. Geoapify has not returned the results yet.';
            if (running) detail.textContent+=' Next result check in '+Math.max(0,Math.ceil((pollDeadline-Date.now())/1000))+'s.';
        } else if (state==='received') {
            phase.textContent=running?'Saving returned addresses':'Paused · Results safely stored';
            detail.textContent='Provider results received. '+Math.max(0,total-done).toLocaleString()+' records left to process.';
        } else if (state==='complete') {
            phase.textContent=running?'Batch complete · Preparing next batch':'Batch complete';
            if (!view.can_start) detail.textContent=view.remaining===0?'All selected records have been searched.':'Daily bulk allowance reached.';
        } else if (['blocked','submitting'].includes(state)) {
            phase.textContent='Submission needs review';detail.textContent='No automatic resubmission.';
        } else {
            phase.textContent='Ready';detail.textContent='Click Repair addresses to begin.';
        }
    }
    function render() {
        const state=view.status;
        button.textContent=running?'Pause repair':state==='pending'||state==='received'?'Resume saved batch':state==='blocked'||state==='submitting'?'Submission needs review':'Repair addresses';
        button.disabled=!running&&((recovery&&state==='complete')||pending||['blocked','submitting'].includes(state)||(['idle','complete'].includes(state)&&!view.can_start));
        spent.textContent=String(view.spent);
        remaining.textContent=String(view.remaining);
        status.textContent=(view.message||'Ready to repair addresses.')+(running?' Running.':'');
        if (!view.can_start&&['idle','complete'].includes(state)) status.textContent=view.remaining===0?'All selected coordinates have been searched.':'Daily bulk limit reached. Resume after the UTC reset.';
        if (state==='submitting') status.textContent='The submission was not confirmed. No new job will be started automatically.';
        progress();
        results.replaceChildren();
        if (!view.summary||!Array.isArray(view.summary.rows)) return;
        const title=document.createElement('p');
        title.textContent='This session: '+checked+' Resources checked; '+saved+' fields saved. Latest batch: '+view.summary.checked+' checked, '+view.summary.fields_saved+' fields saved. Up to 10 examples below.';
        results.append(title);
        for (const item of view.summary.rows) {
            const block=document.createElement('section');
            block.className='admin-panel';
            const heading=document.createElement('h3');
            const link=document.createElement('a');
            link.href='/resources.php?id='+encodeURIComponent(item.id);
            link.textContent=item.name;heading.append(link);block.append(heading);
            const note=document.createElement('p');note.textContent=item.message;block.append(note);
            if (Object.keys(item.before||{}).length) {
                const table=document.createElement('table');table.className='admin-table';
                const header=document.createElement('tr');
                for (const text of ['Field','Before','Saved']) {const th=document.createElement('th');th.textContent=text;header.append(th);}
                table.append(header);
                keys.forEach((k,i)=>{
                    const tr=document.createElement('tr');
                    const after=(item.after[k]||'Not provided')+((item.protected||[]).includes(k)?' (protected)':'');
                    for (const text of [labels[i],item.before[k]||'Not provided',after]) {const td=document.createElement('td');td.textContent=text;tr.append(td);}
                    table.append(tr);
                });
                block.append(table);
            }
            results.append(block);
        }
    }
    async function request(action) {
        if (pending) return;
        if (timer!==null) {clearTimeout(timer);timer=null;}
        pending=true;failure='';requestStarted=Date.now();requestAction=action;render();
        try {
            const response=await fetch('/resource-address-enrichment.php',{method:'POST',credentials:'same-origin',cache:'no-store',
                headers:{Accept:'application/json'},body:new URLSearchParams({action,csrf_token:root.dataset.csrf,state:root.dataset.state,recover_legacy:recovery?'1':'0'})});
            const data=await response.json();
            if (!response.ok||!data.ok) throw new Error(data.error||'Address repair failed.');
            if (data.job_id!==view.job_id) {lastCount=0;lastSaved=0;}
            const n=Number(data.summary?.checked||0), f=Number(data.summary?.fields_saved||0);
            checked+=Math.max(0,n-lastCount);saved+=Math.max(0,f-lastSaved);lastCount=n;lastSaved=f;
            view=data;receivedAt=Date.now();pending=false;
            if ((recovery&&view.status==='complete')||['blocked','submitting'].includes(view.status)||(['idle','complete'].includes(view.status)&&!view.can_start)) running=false;
            if (running) {
                if (view.status==='pending') schedule('poll',Math.max(1000,(Number(view.poll_in_seconds)||0)*1000));
                else if (view.status==='received') schedule('status',250);
                else if (view.status==='complete'&&view.can_start) schedule('start',250);
            }
            render();
        } catch (error) {
            // Do not repeat a failed submission: reload to inspect saved state.
            pending=false;running=false;failure=error.message+' Resume or reload to inspect the saved job.';render();status.textContent=failure;
        }
    }
    button.addEventListener('click',()=>{
        if (running) {running=false;if(timer!==null){clearTimeout(timer);timer=null;}render();return;}
        if (pending) return;
        running=true;failure='';render();request(view.status==='pending'?'poll':view.status==='received'?'status':recovery?'status':'start');
    });
    lastCount=Number(view.summary?.checked||0);lastSaved=Number(view.summary?.fields_saved||0);
    render();
    // Client-only clock; never calls the provider.
    setInterval(progress,1000);
})();

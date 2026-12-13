(() => {
    'use strict';
    const root=document.querySelector('[data-address-enrichment]');
    if (!root) return;
    const button=root.querySelector('[data-address-start]');
    const status=root.querySelector('[data-address-status]');
    const results=root.querySelector('[data-address-results]');
    const spent=document.querySelector('[data-batch-spent]');
    const remaining=document.querySelector('[data-batch-remaining]');
    let view=JSON.parse(root.querySelector('[data-address-initial]').textContent), pending=false, timer=null, running=false, checked=0, saved=0, lastCount=0, lastSaved=0;
    const keys=['street_address','city','county','state_region','postal_code','country_code'];
    const labels=['Street address','City','County','State','ZIP code','Country'];
    function address(values) {
        return keys.map(k=>values[k]||'').filter(Boolean).join(', ')||'No address';
    }
    function render() {
        const state=view.status;
        button.textContent=running?'Pause repair':state==='pending'||state==='received'?'Resume saved batch':state==='blocked'||state==='submitting'?'Submission needs review':'Repair addresses';
        button.disabled=!running&&(pending||['blocked','submitting'].includes(state)||(['idle','complete'].includes(state)&&!view.can_start));
        spent.textContent=String(view.spent);
        remaining.textContent=String(view.remaining);
        status.textContent=(view.message||'Ready to repair addresses.')+(running?' Running.':'');
        if (!view.can_start&&['idle','complete'].includes(state)) status.textContent=view.remaining===0?'All selected coordinates have been searched.':'Daily bulk limit reached. Resume after the UTC reset.';
        if (state==='submitting') status.textContent='The submission was not confirmed. No new job will be started automatically.';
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
        pending=true;render();
        try {
            const response=await fetch('/resource-address-enrichment.php',{method:'POST',credentials:'same-origin',cache:'no-store',
                headers:{Accept:'application/json'},body:new URLSearchParams({action,csrf_token:root.dataset.csrf,state:root.dataset.state})});
            const data=await response.json();
            if (!response.ok||!data.ok) throw new Error(data.error||'Address repair failed.');
            if (action==='start'&&['idle','complete'].includes(view.status)) {lastCount=0;lastSaved=0;}
            const n=Number(data.summary?.checked||0), f=Number(data.summary?.fields_saved||0);
            checked+=Math.max(0,n-lastCount);saved+=Math.max(0,f-lastSaved);lastCount=n;lastSaved=f;
            view=data;pending=false;
            if (['blocked','submitting'].includes(view.status)||(['idle','complete'].includes(view.status)&&!view.can_start)) running=false;
            render();
            if (running) {
                if (view.status==='pending') timer=setTimeout(()=>request('poll'),60000);
                else if (view.status==='received') timer=setTimeout(()=>request('status'),250);
                else if (view.status==='complete'&&view.can_start) timer=setTimeout(()=>request('start'),250);
            }
        } catch (error) {
            // Do not repeat a failed submission: reload to inspect saved state.
            pending=false;running=false;render();status.textContent=error.message+' Resume or reload to inspect the saved job.';
        }
    }
    button.addEventListener('click',()=>{
        if (running) {running=false;if(timer!==null){clearTimeout(timer);timer=null;}render();return;}
        if (pending) return;
        running=true;render();request(view.status==='pending'?'poll':view.status==='received'?'status':'start');
    });
    lastCount=Number(view.summary?.checked||0);lastSaved=Number(view.summary?.fields_saved||0);
    render();
})();

(() => {
    'use strict';
    const root=document.querySelector('[data-address-enrichment]');
    if (!root) return;
    const button=root.querySelector('[data-address-start]');
    const status=root.querySelector('[data-address-status]');
    const results=root.querySelector('[data-address-results]');
    const spent=document.querySelector('[data-batch-spent]');
    let view=JSON.parse(root.querySelector('[data-address-initial]').textContent), pending=false, timer=null;
    const keys=['street_address','city','county','state_region','postal_code','country_code'];
    const labels=['Street address','City','County','State','ZIP code','Country'];
    function address(values) {
        return keys.map(k=>values[k]||'').filter(Boolean).join(', ')||'No address';
    }
    function render() {
        const state=view.status;
        button.textContent=state==='idle'?'Repair 5 Hawaii addresses':state==='pending'?'Check saved batch':state==='received'?'Apply saved results':state==='complete'?'Pilot complete':'Submission needs review';
        button.disabled=pending||['complete','blocked','submitting'].includes(state);
        spent.textContent=String(view.spent);
        status.textContent=view.message||'Ready for the Hawaii pilot.';
        if (state==='submitting') status.textContent='The submission was not confirmed. No new job will be started automatically.';
        results.replaceChildren();
        if (!view.summary||!Array.isArray(view.summary.rows)) return;
        const title=document.createElement('p');
        title.textContent=view.summary.checked+' Resources checked; '+view.summary.fields_saved+' address fields saved.';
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
        pending=true;button.disabled=true;
        try {
            const response=await fetch('/resource-address-enrichment.php',{method:'POST',credentials:'same-origin',cache:'no-store',
                headers:{Accept:'application/json'},body:new URLSearchParams({action,csrf_token:root.dataset.csrf})});
            const data=await response.json();
            if (!response.ok||!data.ok) throw new Error(data.error||'Address repair failed.');
            view=data;pending=false;render();
            if (view.status==='pending') timer=setTimeout(()=>request('poll'),60000);
        } catch (error) {
            // Do not repeat a failed submission: reload to inspect saved state.
            pending=false;status.textContent=error.message+' Reload this page to inspect the saved job.';button.disabled=true;
        }
    }
    button.addEventListener('click',()=>request(view.status==='idle'?'start':view.status==='pending'?'poll':'status'));
    render();
    // Resume a saved job when opened; do not submit a new one.
    if (view.status==='pending') timer=setTimeout(()=>request('poll'),60000);
    if (view.status==='received') request('status');
})();

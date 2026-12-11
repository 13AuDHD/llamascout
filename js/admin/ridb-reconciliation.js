(() => {
    'use strict';
    const root=document.querySelector('[data-ridb-reconciliation]');
    if(!root) return;
    const q=s=>root.querySelector(s);
    const groups=JSON.parse(q('[data-groups]').textContent);
    const scan=q('[data-scan]'), apply=q('[data-apply]'), stop=q('[data-stop]');
    const progress=q('[data-progress]'), status=q('[data-status]');
    const results=q('[data-results]');
    const ready=q('[data-ready]'), blocked=q('[data-blocked]'), merged=q('[data-merged]');
    const policy=q('[data-policy]'), policyConfirm=q('[data-policy-confirm]');
    const currentPolicy=()=>policy.value==='current_prefix';
    const state=new Map();
    const completed=new Set();
    let busy=false, stopped=false;
    const el=(tag,txt,cls)=>{
        const n=document.createElement(tag);
        if(txt!==undefined)n.textContent=txt;
        if(cls)n.className=cls;
        return n;
    };
    const selection=()=>[...state.values()].filter(r=>r.status==='ready'&&r.checked);
    function sync(){
        for(const type of ['ready','blocked','merged']){
            const count=[...state.values()].filter(r=>r.status===type).length;
            q('[data-count-'+type+']').textContent=count;
            q('[data-'+type+'-total]').textContent='('+count+')';
        }
        const chosen=selection();
        apply.textContent=chosen.length?'Merge '+chosen.length+' selected Sites':'Merge selected Sites';
        apply.disabled=busy||!chosen.length;
        scan.disabled=busy||(currentPolicy()&&!policyConfirm.checked);
        policy.disabled=busy;policyConfirm.disabled=busy;
        q('[data-policy-help]').hidden=!currentPolicy();
        q('[data-policy-confirm-wrap]').hidden=!currentPolicy();
        stop.hidden=!busy;
        q('[data-select-all]').disabled=busy;
        q('[data-clear]').disabled=busy;
        ready.querySelectorAll('input').forEach(n=>{n.disabled=busy;});
    }
    function draw(r){
        r.card?.remove();
        const card=el('article',undefined,'ridb-reconcile-card');
        r.card=card;
        const heading=el('div',undefined,'ridb-reconcile-card-heading');
        const title=el('h3',r.group.name);
        heading.append(title);
        if(r.status==='ready'){
            const check=el('input');
            check.type='checkbox';check.checked=r.checked;
            check.setAttribute('aria-label','Select '+r.group.name+' '+r.group.loop);
            check.addEventListener('change',()=>{r.checked=check.checked;sync();});
            r.checkbox=check;heading.append(check);
        }
        card.append(heading,el('p',r.group.loop,'ridb-reconcile-loop'));
        if(r.status==='ready'){
            card.append(el('strong','Keep '+r.group.name+' • Site #'+r.result.target),
                el('p',r.result.donors+' duplicate'+(r.result.donors===1?'':'s')+' removed · '+r.result.photos+' photos preserved'),
                el('p',r.result.current_inventory?'Keep current GPS and answers; retain old source history':'GPS spread '+r.result.distance_m+' m','ridb-reconcile-evidence'));
        }else if(r.status==='blocked'){
            card.append(el('strong','Not merged'),el('p',r.message,'ridb-reconcile-reason'));
        }else{
            card.append(el('strong','Merged into Site #'+r.result.target),
                el('p',r.result.photos+' photos preserved'));
        }
        if(r.status!=='merged'){
            const details=el('details');
            details.append(el('summary','Source records ('+r.group.source_count+')'));
            for(const m of r.group.members){
                const line=el('p',m.name+' ('+m.loop+') · '+(m.owner===null?'Not imported':m.photos+' photos'));
                const url=new URL(root.dataset.endpoint,location.href);
                url.searchParams.set('campsite',m.id);
                url.searchParams.set('review_sources','1');
                url.hash='ridb-source-review';
                const link=el('a',' Review individually');
                link.href=url.href;link.target='_blank';link.rel='noopener';
                line.append(link);details.append(line);
            }
            card.append(details);
        }
        ({ready,blocked,merged})[r.status].append(card);
    }
    async function request(action,id,fingerprint){
        const body=new FormData();
        body.set('csrf_token',root.dataset.csrf);
        body.set('action',action);
        body.set('campsite',id);
        body.set('policy',policy.value);
        if(currentPolicy()&&policyConfirm.checked)body.set('confirm_current_inventory','1');
        if(fingerprint){
            body.set('source_fingerprint',fingerprint);
            body.set('confirm_physical_site','1');
        }
        const url=new URL(root.dataset.endpoint,location.href);
        url.searchParams.delete('campsite');
        const response=await fetch(url.href,{method:'POST',body,credentials:'same-origin',headers:{Accept:'application/json'}});
        let result;
        try{result=await response.json();}catch(_){throw new Error('Could not read server response. Reload or check the session.');}
        if(!response.ok||!result.success)throw new Error(result.message||'Server refused the operation.');
        return result;
    }
    scan.addEventListener('click',async()=>{
        if(busy)return;
        busy=true;stopped=false;results.hidden=false;
        const pending=groups.map(g=>{
            if(!currentPolicy())return g;
            const preferred=g.members.filter(m=>/^[a-z][0-9]+$/i.test(m.name));
            return preferred.length===1?{...g,id:preferred[0].id,name:preferred[0].name,loop:preferred[0].loop}:g;
        }).filter(g=>!g.members.some(m=>completed.has(m.id)));
        progress.max=Math.max(1,pending.length);progress.value=0;
        sync();
        let done=0;
        for(const group of pending){
            if(stopped)break;
            status.textContent='Checking '+(done+1)+' of '+pending.length+': '+group.name;
            const old=state.get(group.id);
            let r={group,card:old?.card,status:'ready',checked:true};
            try{r.result=await request('reconciliation_preview',group.id);}
            catch(e){r.status='blocked';r.checked=false;r.message=e.message;}
            state.set(group.id,r);draw(r);progress.value=++done;sync();
        }
        busy=false;sync();
        const n=selection().length;
        status.textContent=(stopped?'Check stopped. ':'Check complete. ')+n+' groups selected for merge. No new changes made.';
    });
    apply.addEventListener('click',async()=>{
        if(busy)return;
        const chosen=selection();
        if(!chosen.length||!window.confirm((currentPolicy()?'Keep the current letter-prefixed Sites and retire ':'Merge ')+chosen.length+' selected groups? '+chosen.reduce((n,r)=>n+r.result.donors,0)+' duplicate Site records will be removed. All photos and source IDs are retained.'))return;
        busy=true;stopped=false;progress.max=chosen.length;progress.value=0;sync();
        let done=0,success=0;
        for(const r of chosen){
            if(stopped)break;
            status.textContent='Merging '+(done+1)+' of '+chosen.length+': '+r.group.name;
            try{
                const result=await request('reconciliation_apply',r.result.primary_id,r.result.fingerprint);
                r.result.target=result.target;r.status='merged';success++;r.group.members.forEach(m=>completed.add(m.id));
            }catch(e){r.status='blocked';r.message=e.message;}
            r.checked=false;draw(r);progress.value=++done;sync();
        }
        busy=false;sync();
        status.textContent=(stopped?'Merge stopped. ':'Merge finished. ')+success+' groups merged. '+(done-success)+' blocked; any unchecked or unprocessed groups remain unchanged. Reload to refresh the facility inventory.';
        if(success)q('[data-merged-panel]').open=true;
    });
    const resetPolicy=()=>{
        for(const [id,r] of state)if(r.status!=='merged'){r.card?.remove();state.delete(id);}
        progress.value=0;status.textContent='Policy changed. Check all groups before merging.';sync();
    };
    policy.addEventListener('change',()=>{policyConfirm.checked=false;resetPolicy();});
    policyConfirm.addEventListener('change',resetPolicy);
    stop.addEventListener('click',()=>{stopped=true;status.textContent='Stopping after current group…';});
    q('[data-select-all]').addEventListener('click',()=>{for(const r of state.values())if(r.status==='ready'){r.checked=true;r.checkbox.checked=true;}sync();});
    q('[data-clear]').addEventListener('click',()=>{for(const r of state.values())if(r.status==='ready'){r.checked=false;r.checkbox.checked=false;}sync();});
    sync();
})();

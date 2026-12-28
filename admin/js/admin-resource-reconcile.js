(() => {
    'use strict';
    const root=document.querySelector('[data-state-reconcile]');
    if(!root)return;
    const start=root.querySelector('[data-reconcile-start]');
    const pause=root.querySelector('[data-reconcile-pause]');
    const status=root.querySelector('[data-reconcile-status]');
    const progress=root.querySelector('[data-reconcile-progress]');
    let running=false,pending=false,timer=null,retries=0;
    let run=root.dataset.run||'',newRun=root.dataset.runningJob!=='1',requestStart=false,phase='property',propertyDeferred=false;
    function controls(){
        start.disabled=running||pending;
        start.textContent=running?'Reconciling…':newRun?'Reconcile state':'Resume reconciliation';
        pause.hidden=!running;pause.disabled=!running;
    }
    function stop(message){running=false;clearTimeout(timer);status.textContent=message;controls();}
    function schedule(ms){if(running)timer=setTimeout(step,ms);}
    function retry(message,after=0){
        if(!running||++retries>8)return false;
        const seconds=Math.max(Math.min(120,5*2**(retries-1)),Math.min(900,Number(after)||0));
        status.textContent=message+' Retrying in '+seconds+' seconds. Saved changes are preserved.';
        schedule(seconds*1000);return true;
    }
    async function step(){
        if(!running||pending)return;
        pending=true;controls();
        try{
            let response;
            try{
                response=await fetch('/resource-reconcile-step.php',{method:'POST',credentials:'same-origin',cache:'no-store',
                    headers:{Accept:'application/json'},body:new URLSearchParams({csrf_token:root.dataset.csrf,region:root.dataset.region,start:requestStart?'1':'0',run,phase,attempt:String(retries)})});
            }catch(_){if(retry('Connection interrupted.'))return;throw new Error('Connection interrupted.');}
            let data;
            try{data=await response.json();}catch(_){
                const message='Server returned HTTP '+response.status+' without a reconciliation response.';
                if([408,429,500,502,503,504,520,522,524].includes(response.status)&&retry(message,response.headers.get('Retry-After')))return;
                throw new Error(message);
            }
            if(!response.ok||!data.ok){
                const message=data.error||'Reconciliation failed (HTTP '+response.status+').';
                if((data.retry||[408,429,502,503,504,520,522,524].includes(response.status))&&retry(message,response.headers.get('Retry-After')))return;
                throw new Error(message);
            }
            if(data.waiting){if(retry(data.message))return;throw new Error(data.message);}
            if(phase==='property'){
                retries=0;
                if(data.done){phase='reconcile';propertyDeferred=Boolean(data.deferred);status.textContent=propertyDeferred?'Property provider unavailable. Continuing with saved data…':'Property checks complete. Reconciling saved Resources…';}
                else status.textContent='Identifying properties · '+Number(data.checked).toLocaleString()+' checked · '+Number(data.matched).toLocaleString()+' matched in this batch';
                progress.removeAttribute('value');
                if(running)schedule(1500);else stop('Paused. Property checks saved.');
                return;
            }
            if(!data.job)throw new Error('No saved reconciliation. Reload this state.');
            retries=0;requestStart=false;run=data.job.run_id;newRun=data.job.status==='complete';
            const j=data.job;
            const summary=Number(j.checked).toLocaleString()+' checked · '+Number(j.updated).toLocaleString()+' updated · '+Number(j.review_count).toLocaleString()+' unchanged';
            progress.max=Math.max(1,Number(j.total),Number(j.checked));
            progress.value=newRun?progress.max:Number(j.checked);
            const option=Array.from(document.querySelectorAll('[data-resource-state] option')).find(o=>o.value===root.dataset.region);
            if(option&&option.dataset.stateName){
                const marker=newRun
                    ? (option.dataset.stateAddressRepaired==='1'?'✓ Reconciled after address repair':'✓ Saved data reconciled')
                    : 'Reconciliation in progress';
                option.textContent=option.dataset.stateName+' — '+marker;
            }
            if(newRun){stop((propertyDeferred?'Saved-data reconciliation complete. Property checks still pending. ':'Complete. ')+summary);return;}
            status.textContent=(propertyDeferred?'Property checks pending · ':'')+summary;
            if(running)schedule(750);else stop('Paused. '+summary);
        }catch(error){stop(error.message+' Saved progress retained.');}
        finally{pending=false;controls();}
    }
    start.addEventListener('click',()=>{
        if(running||pending)return;
        if(newRun){
            phase='property';propertyDeferred=false;
            run=Array.from(crypto.getRandomValues(new Uint8Array(16)),n=>n.toString(16).padStart(2,'0')).join('');
            newRun=false;requestStart=true;
        }
        retries=0;running=true;status.textContent='Reconciling saved Resources…';controls();step();
    });
    pause.addEventListener('click',()=>stop('Paused. Completed Resources remain saved.'));
    controls();
})();

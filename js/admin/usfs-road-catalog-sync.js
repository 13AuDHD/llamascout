(() => {
    'use strict';
    const form=document.querySelector('[data-usfs-cache-form]');
    if(!form)return;
    const start=form.querySelector('[data-cache-start]'),stop=form.querySelector('[data-cache-stop]'),status=form.querySelector('[data-cache-progress]');
    let running=false,stopRequested=false;
    let run=Number(form.dataset.runId||0);
    stop.addEventListener('click',()=>{stopRequested=true;stop.disabled=true;status.textContent='Stopping after the current batch…';});
    form.addEventListener('submit',async event=>{
        event.preventDefault();if(running)return;
        running=true;stopRequested=false;start.disabled=true;stop.disabled=false;stop.hidden=false;
        try{
            do{
                status.textContent='Downloading the next metadata batch…';
                const data=new FormData(form);data.set('run_id',String(run));
                const response=await fetch('/usfs-road-catalog-sync.php',{method:'POST',body:data,credentials:'same-origin',cache:'no-store'});
                const payload=await response.json();
                if(!response.ok||!payload.ok)throw new Error(payload.error||'Source unavailable.');
                const result=payload.result;run=Number(result.run_id);
                if(result.complete){status.textContent=result.processed.toLocaleString()+' roads cached. Opening the complete catalog…';window.location.reload();return;}
                status.textContent=result.processed.toLocaleString()+' roads saved. Preparing next batch…';
                if(!stopRequested)await new Promise(resolve=>window.setTimeout(resolve,1200));
            }while(!stopRequested);
            status.textContent='Paused. Saved progress is retained; resume when ready.';
        }catch(error){status.textContent=(error instanceof Error?error.message:'Source unavailable.')+' Saved progress is retained. Resume when ready.';}
        finally{running=false;start.disabled=false;start.textContent='Resume catalog download';stop.hidden=true;stop.disabled=false;}
    });
})();

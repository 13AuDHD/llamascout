(() => {
    'use strict';
    const root=document.querySelector('[data-ridb-refresh-monitor]');
    if (!root) return;
    const get=selector=>root.querySelector(selector);
    const nf=new Intl.NumberFormat();
    let busy=false;
    let timer=null;
    async function poll() {
        if (busy || document.hidden) return;
        busy=true;
        try {
            const response=await fetch('/api/ridb-refresh-status.php',{credentials:'same-origin',cache:'no-store'});
            const data=await response.json();
            if (!response.ok || !data.ok) throw new Error('Status unavailable');
            get('[data-ridb-refresh-state]').textContent=data.state[0].toUpperCase()+data.state.slice(1);
            get('[data-ridb-refresh-message]').textContent=data.message;
            get('[data-ridb-refresh-checkpoint]').textContent=data.updated_at || 'Not yet';
            for (const node of root.querySelectorAll('[data-ridb-refresh-count]')) {
                node.textContent=nf.format(Number(data[node.dataset.ridbRefreshCount])||0);
            }
            get('[data-ridb-refresh-start]').hidden=data.active&&!data.paused;
            get('[data-ridb-refresh-pause]').hidden=!data.active||data.paused;
            get('[data-ridb-refresh-start-label]').textContent=data.active?'Resume facility refresh':'Start facility source refresh';
            get('[data-ridb-refresh-results]').hidden=data.state!=='complete';
            if (!data.active && timer!==null) { clearInterval(timer); timer=null; }
        } catch {
            get('[data-ridb-refresh-message]').textContent='Unable to read current server progress. Saved data is not affected.';
        } finally {busy=false;}
    }
    if (root.dataset.refreshActive==='1') {
        timer=window.setInterval(poll,10000);
        document.addEventListener('visibilitychange',()=>{if(!document.hidden&&timer!==null)void poll();});
    }
})();

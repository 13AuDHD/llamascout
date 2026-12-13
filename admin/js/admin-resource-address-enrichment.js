(() => {
    'use strict';
    const root = document.querySelector('[data-address-enrichment]');
    if (!root) return;
    const start = root.querySelector('[data-address-start]');
    const cities = root.querySelector('[data-address-cities]');
    const local = root.querySelector('[data-address-local]');
    let mode = 'all', requests = 0, communities = 0, misses = 0;
    const NO_PROGRESS_LIMIT = 10;
    const pause = root.querySelector('[data-address-pause]');
    const status = root.querySelector('[data-address-status]');
    let running = false, pending = false, timer = null, checked = 0, fields = 0;
    function controls() { start.disabled = running || pending; if (cities) cities.disabled = running || pending; if (local) local.disabled = running || pending; pause.disabled = !running; }
    function stop(message) {
        running = false;
        if (timer !== null) clearTimeout(timer);
        timer = null; status.textContent = message; controls();
    }
    async function step() {
        timer = null;
        if (!running || pending) return;
        pending = true; controls();
        try {
            const response = await fetch('/resource-address-enrichment.php', {
                method:'POST', credentials:'same-origin', cache:'no-store',
                headers:{Accept:'application/json'},
                body:new URLSearchParams({action:'step',csrf_token:root.dataset.csrf,state:root.dataset.state,mode}),
            });
            const result = await response.json();
            if (!response.ok || !result.ok) throw new Error(result.error || 'Address lookup failed.');
            if (result.done) {
                stop(result.limit ? 'Daily bulk request limit reached. Resume after the next UTC day.' : 'All pending addresses checked. Refresh queue for remaining missing fields.');
                return;
            }
            const saved = result.field_count ?? result.applied.length;
            const used = Number(result.requests || 0);
            checked += result.processed || 1; fields += saved;
            requests += used; communities += Number(result.community_saved || 0);
            if (saved > 0) misses = 0;
            else if (used > 0) misses += used;
            const progress = checked + ' checked, ' + fields + ' address fields saved, ' + communities + ' nearby communities saved, ' + requests + ' API requests.';
            status.textContent = result.name + ': ' + progress;
            if (!running) { stop('Paused. ' + progress); return; }
            if (misses >= NO_PROGRESS_LIMIT) {
                stop('Paused automatically after 10 API requests without saving address fields. ' + progress + ' Use Find nearby communities for a no-credit alternative.');
                return;
            }
            timer = setTimeout(step,result.processed || mode === 'local' ? 100 : 1500);
        } catch(error) { stop(error.message+' Previous results are saved.'); }
        finally { pending = false; controls(); }
    }
    function begin(nextMode) { if (running || pending) return; mode = nextMode; running = true; checked = fields = requests = communities = misses = 0; controls(); step(); }
    start.addEventListener('click',()=>begin('all'));
    if (cities) cities.addEventListener('click',()=>begin('cities'));
    if (local) local.addEventListener('click',()=>begin('local'));
    pause.addEventListener('click',()=>stop(pending?'Pausing after current lookup…':'Paused. Results saved.'));
    controls();
})();

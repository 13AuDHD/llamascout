(() => {
    'use strict';
    const root = document.querySelector('[data-address-enrichment]');
    if (!root) return;
    const button = root.querySelector('[data-address-start]');
    const status = root.querySelector('[data-address-status]');
    const missing = document.querySelector('[data-city-missing]');
    const total = Number(root.dataset.total || 0);
    let running = false, pending = false, timer = null, cursor = 0;
    let checked = 0, cities = 0, zips = 0, unresolved = 0;
    function controls() {
        button.disabled = pending && !running;
        button.textContent = running ? 'Pause' : 'Fill missing cities';
    }
    function stop(message) {
        running = false;
        if (timer !== null) clearTimeout(timer);
        timer = null;
        status.textContent = message;
        controls();
    }
    function progress() {
        return checked + ' checked, ' + cities + ' cities saved, ' + zips + ' ZIP codes recovered, ' + unresolved + ' without a supported city. 0 API requests.';
    }
    async function step() {
        timer = null;
        if (!running || pending) return;
        pending = true;
        try {
            const response = await fetch('/resource-address-enrichment.php', {
                method:'POST', credentials:'same-origin', cache:'no-store',
                headers:{Accept:'application/json'},
                body:new URLSearchParams({action:'step',csrf_token:root.dataset.csrf,state:root.dataset.state,after_id:String(cursor)}),
            });
            const result = await response.json();
            if (!response.ok || !result.ok) throw new Error(result.error || 'City completion failed.');
            if (result.done) { stop('Complete. ' + progress() + ' Reload to view the remaining records.'); return; }
            if (!Number.isSafeInteger(result.next_id) || result.next_id <= cursor || result.requests !== 0) throw new Error('Unexpected completion result; stopped.');
            cursor = result.next_id;
            checked += result.processed; cities += result.cities_saved; zips += result.zip_saved; unresolved += result.unresolved;
            if (missing) missing.textContent = Math.max(0,total-cities).toLocaleString() + ' Resources missing a city.';
            status.textContent = progress();
            if (!running) { stop('Paused. ' + progress()); return; }
            timer = setTimeout(step,150);
        } catch(error) { stop(error.message+' Previously completed batches are saved.'); }
        finally { pending = false; controls(); }
    }
    button.addEventListener('click',()=>{
        if (running) { stop(pending?'Pausing after current batch…':'Paused. '+progress()); return; }
        if (pending) return;
        running = true;
        // Resume a paused pass; restart after a completed pass or reload.
        controls(); step();
    });
    controls();
})();

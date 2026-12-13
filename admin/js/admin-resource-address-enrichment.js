(() => {
    'use strict';
    const root = document.querySelector('[data-address-enrichment]');
    if (!root) return;
    const button = root.querySelector('[data-address-start]');
    const status = root.querySelector('[data-address-status]');
    const missing = document.querySelector('[data-address-missing]');
    const total = Number(root.dataset.total || 0);
    let running = false, pending = false, completed = false, timer = null, cursor = 0;
    let remaining = total;
    let checked = 0, cities = 0, zips = 0, fields = 0, completedAddresses = 0, unresolved = 0;
    function controls() {
        button.disabled = pending && !running;
        button.textContent = running ? 'Pause' : 'Fill missing addresses';
    }
    function stop(message) {
        running = false;
        if (timer !== null) clearTimeout(timer);
        timer = null;
        status.textContent = message;
        controls();
    }
    function progress() {
        return checked + ' checked, ' + fields + ' address fields saved, ' + completedAddresses + ' complete addresses, ' + unresolved + ' still incomplete. 0 API requests.';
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
            if (!response.ok || !result.ok) throw new Error(result.error || 'Address completion failed.');
            if (result.done) { completed = true; stop('Complete. ' + progress() + ' Reload to view the remaining records.'); return; }
            if (!Number.isSafeInteger(result.next_id) || result.next_id <= cursor || result.requests !== 0) throw new Error('Unexpected completion result; stopped.');
            cursor = result.next_id;
            checked += result.processed; cities += result.cities_saved; zips += result.zip_saved; unresolved += result.unresolved; fields += result.fields_saved; completedAddresses += result.completed_addresses;
            remaining = Math.max(0,remaining-result.completed_addresses);
            if (missing) missing.textContent = remaining.toLocaleString() + ' Resources with incomplete addresses.';
            status.textContent = progress();
            if (!running) { stop('Paused. ' + progress()); return; }
            timer = setTimeout(step,150);
        } catch(error) { stop(error.message+' Previously completed batches are saved.'); }
        finally { pending = false; controls(); }
    }
    button.addEventListener('click',()=>{
        if (running) { stop(pending?'Pausing after current batch…':'Paused. '+progress()); return; }
        if (pending) return;
        if (completed) { cursor = checked = cities = zips = fields = completedAddresses = unresolved = 0; completed = false; }
        running = true;
        // Resume a paused pass; restart after a completed pass or reload.
        controls(); step();
    });
    controls();
})();

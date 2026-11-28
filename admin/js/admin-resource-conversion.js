(() => {
    'use strict';
    const form = document.querySelector('[data-resource-conversion]');
    if (!form) return;
    const search = form.querySelector('[data-conversion-search]');
    const find = form.querySelector('[data-conversion-find]');
    const select = form.querySelector('[data-conversion-select]');
    const submit = form.querySelector('[data-conversion-submit]');
    const status = form.querySelector('[data-conversion-status]');
    let request = 0;
    function clear() {
        select.replaceChildren(new Option('Select a Place', ''));
        submit.disabled = true;
    }
    async function lookup() {
        const q = search.value.trim();
        const sequence = ++request;
        clear();
        if (q.length < 2 && !/^\d+$/.test(q)) {
            status.textContent = 'Enter a Place name, city or ID.';
            return;
        }
        find.disabled = true;
        status.textContent = 'Searching Places…';
        try {
            const response = await fetch('/partner-place-search.php?' + new URLSearchParams({q}), {
                credentials: 'same-origin', cache: 'no-store', headers: {Accept:'application/json'}
            });
            const data = await response.json();
            if (sequence !== request) return;
            if (!response.ok || !data.ok) throw new Error(data.error || 'Place search failed.');
            for (const place of data.results || []) {
                select.add(new Option(place.name + (place.meta ? ' · ' + place.meta : ''), String(place.id)));
            }
            status.textContent = select.options.length > 1 ? 'Choose the correct Parent Place.' : 'No matching Places found.';
        } catch (error) {
            if (sequence === request) status.textContent = error.message;
        } finally {
            if (sequence === request) find.disabled = false;
        }
    }
    search.addEventListener('input', () => { ++request; clear(); find.disabled = false; status.textContent = ''; });
    search.addEventListener('keydown', event => {
        if (event.key === 'Enter') { event.preventDefault(); lookup(); }
    });
    find.addEventListener('click', lookup);
    select.addEventListener('change', () => { submit.disabled = !select.value; });
    form.addEventListener('submit', event => {
        if (!select.value || !window.confirm('Convert this Resource to a Facility at ' + select.selectedOptions[0].textContent + '?')) event.preventDefault();
    });
})();

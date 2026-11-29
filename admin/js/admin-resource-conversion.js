(() => {
    'use strict';
    const form = document.querySelector('[data-resource-conversion]');
    if (!form) return;
    const search = form.querySelector('[data-conversion-search]');
    const find = form.querySelector('[data-conversion-find]');
    const select = form.querySelector('[data-conversion-select]');
    const submit = form.querySelector('[data-conversion-submit]');
    const status = form.querySelector('[data-conversion-status]');
    const choice = form.querySelector('[data-relationship-choice]');
    const picker = form.querySelector('[data-relationship-picker]');
    const selectWrapper = form.querySelector('[data-relationship-parent-select]');
    const initial = form.querySelector('[name="relationship_expected_parent_id"]').value;
    const initialName = select.selectedOptions[0]?.textContent || '';
    let request = 0;
    const linked = () => choice.value === 'yes';
    const syncButton = () => {
        submit.disabled = select.value === '' || select.value === initial
            || (linked() && !(Number(select.value) > 0));
    };
    function clear() {
        select.replaceChildren(new Option('Select a Place', ''));
        syncButton();
    }
    const syncChoice = () => {
        ++request;
        picker.hidden = !linked();
        selectWrapper.hidden = !linked();
        find.disabled = false;
        status.textContent = '';
        search.value = '';
        if (!linked()) {
            select.replaceChildren(new Option('Standalone Resource', '0'));
        } else if (Number(initial) > 0) {
            select.replaceChildren(new Option(initialName, initial));
        } else {
            clear();
        }
        syncButton();
    };
    async function lookup() {
        if (!linked()) return;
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
            if (sequence !== request || !linked()) return;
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
    choice.addEventListener('change', syncChoice);
    search.addEventListener('input', () => { ++request; clear(); find.disabled = false; status.textContent = ''; });
    search.addEventListener('keydown', event => {
        if (event.key === 'Enter') { event.preventDefault(); lookup(); }
    });
    find.addEventListener('click', lookup);
    select.addEventListener('change', syncButton);
    form.addEventListener('submit', event => {
        if (submit.disabled || (linked() && !(Number(select.value) > 0))) {
            event.preventDefault();
            return;
        }
        const message = linked()
            ? 'Move this Resource to ' + select.selectedOptions[0].textContent + '? Its public URL will change.'
            : 'Detach this Resource and make it standalone? Its public URL will change.';
        if (!window.confirm(message)) event.preventDefault();
    });
    syncChoice();
})();

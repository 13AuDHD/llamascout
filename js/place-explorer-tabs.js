(() => {
    const initialize = () => {
    'use strict';
    const scope = window.LlamaScoutSeasonScope?.current;
    const listen = (target, ...args) => scope ? scope.listen(target, ...args) : target.addEventListener(...args);
    const requestFetch = (...args) => scope ? scope.fetch(...args) : window.fetch(...args);

    const section = document.querySelector('[data-stay-options]');
    const tabs = section?.querySelector('[data-explorer-tabs]');
    if (!tabs) return;
    const panels = Object.fromEntries([...section.querySelectorAll('[data-explorer-panel]')]
        .map(panel => [panel.dataset.explorerPanel, panel]));
    const detail = section.querySelector('[data-explorer-resource-detail]');
    const report = document.querySelector('.scout-report');
    const resources = [...section.querySelectorAll('.place-linked-facility[data-explorer-resource]')];
    const legacy = [...section.querySelectorAll('[data-stay-area-id]')];
    const mapped = section.querySelectorAll('[data-stay-map-site-id]').length;
    const parent = tabs.dataset.parentSlug;
    const initial = new URLSearchParams(location.search);
    let catalogCount = window.LlamaScoutSiteCatalogCount;
    let mode = 'place';
    let selected = '';
    let selectionType = '';
    let request = null;
    let changing = false;

    const countResources = resources.length + legacy.length;
    const hasSites = () => catalogCount === undefined
        ? !!document.querySelector('[data-place-campsites-mount]') || mapped > 0
        : catalogCount + mapped > 0;
    const options = [
        { key: 'place', label: 'Place' },
        { key: 'sites', label: 'Sites', available: hasSites },
        { key: 'resources', label: 'Resources', available: () => countResources > 0 },
    ];
    tabs.setAttribute('role', 'tablist');
    tabs.setAttribute('aria-label', 'Explore this Place');
    tabs.classList.add('place-explorer-tabs');
    for (const option of options) {
        const button = document.createElement('button');
        button.type = 'button';
        button.id = 'place-explorer-tab-' + option.key;
        button.dataset.explorerTab = option.key;
        button.setAttribute('role', 'tab');
        button.setAttribute('aria-controls', panels[option.key].id);
        button.addEventListener('click', () => switchTab(option.key));
        tabs.append(button);
        panels[option.key].setAttribute('role', 'tabpanel');
        panels[option.key].setAttribute('aria-labelledby', button.id);
    }
    section.dataset.explorerTabsReady = '1';

    function setUrl(kind, id = '') {
        const url = new URL(location.href);
        for (const key of ['site', 'area', 'resource']) url.searchParams.delete(key);
        if (kind && id) url.searchParams.set(kind, id);
        if (url.href !== location.href) history.replaceState(history.state, '', url);
    }

    function clearResource() {
        request?.abort();
        request = null;
        detail.hidden = true;
        detail.replaceChildren();
        for (const row of resources) {
            row.classList.remove('is-selected');
            row.setAttribute('aria-current', 'false');
        }
    }

    function paint() {
        section.dataset.explorerTab = mode;
        for (const option of options) {
            const button = tabs.querySelector('[data-explorer-tab="' + option.key + '"]');
            const available = !option.available || option.available();
            button.hidden = !available;
            button.textContent = option.label + (option.key === 'sites' && catalogCount !== undefined
                ? ' (' + (catalogCount + mapped).toLocaleString() + ')'
                : option.key === 'resources' ? ' (' + countResources.toLocaleString() + ')' : '');
            button.setAttribute('aria-selected', String(option.key === mode));
            button.tabIndex = option.key === mode ? 0 : -1;
            panels[option.key].hidden = option.key !== mode;
        }
        const noChildren = !hasSites() && countResources === 0;
        tabs.hidden = noChildren;
        section.hidden = noChildren;
        if (report) {
            const show = mode === 'place' || (mode === 'sites' && selected !== '')
                || (mode === 'resources' && selectionType === 'area');
            report.toggleAttribute('data-explorer-tabs-report-hidden', !show);
        }
        if (mode === 'sites') window.dispatchEvent(new Event('resize'));
    }

    function resetToPlace() {
        changing = true;
        try {
            if (window.LlamaScoutExplorer) {
                window.LlamaScoutExplorer.selectPlace('initial');
            } else {
                window.LlamaScoutCampsiteBrowser?.clearSelection();
                window.dispatchEvent(new CustomEvent('llama:explorer-selection', {
                    detail: { kind: 'place', id: '', origin: 'tabs' },
                }));
            }
        } finally {
            changing = false;
        }
    }

    function switchTab(next) {
        if (next === mode) return;
        if (next === 'sites' && !hasSites()) return;
        if (next === 'resources' && !countResources) return;
        clearResource();
        resetToPlace();
        mode = next;
        selected = '';
        selectionType = '';
        setUrl('');
        paint();
    }

    async function selectResource(slug) {
        const row = resources.find(card => card.dataset.explorerResource === slug);
        if (!row) return false;
        clearResource();
        resetToPlace();
        mode = 'resources';
        selected = slug;
        selectionType = 'resource';
        row.classList.add('is-selected');
        row.setAttribute('aria-current', 'true');
        setUrl('resource', slug);
        paint();
        detail.hidden = false;
        detail.textContent = 'Loading Resource details and Scout Report…';
        const controller = new AbortController();
        request = controller;
        try {
            const query = new URLSearchParams({ slug, inline: '1', parent });
            const response = await requestFetch('/resource.php?' + query, {
                credentials: 'same-origin', cache: 'no-store', signal: controller.signal,
            });
            if (!response.ok) throw new Error('Resource unavailable');
            const html = await response.text();
            if (request !== controller) return true;
            detail.innerHTML = html;
        } catch (error) {
            if (request !== controller || error.name === 'AbortError') return true;
            const retry = document.createElement('button');
            retry.type = 'button';
            retry.textContent = 'Try again';
            retry.addEventListener('click', () => selectResource(slug));
            detail.replaceChildren(document.createTextNode('Resource details could not be loaded. '), retry);
        }
        return true;
    }

    function reflect(kind, id, origin = '') {
        if (changing) return;
        // The asynchronous Site catalog may announce the original Place after
        // a linked Resource deep link or an explicit tab choice was restored.
        if (kind === 'place' && origin === 'initial' && mode !== 'place') return;
        if (kind === 'place') {
            clearResource();
            mode = 'place';
            selected = '';
            selectionType = '';
            setUrl('');
        } else if (kind === 'site' || kind === 'mapped') {
            clearResource();
            mode = 'sites';
            selected = String(id || '');
            selectionType = kind;
            if (kind === 'site') setUrl('site', selected);
            else setUrl('');
        } else if (kind === 'area' || kind === 'parking') {
            clearResource();
            mode = 'resources';
            selected = String(id || '');
            selectionType = 'area';
            setUrl('area', selected);
        }
        paint();
    }

    listen(window, 'llama:explorer-selection', event => {
        reflect(event.detail?.kind, event.detail?.id, event.detail?.origin);
    });
    listen(window, 'llama:explorer-browser-site-selected', event => {
        if (event.detail?.id) reflect('site', event.detail.id);
    });
    listen(window, 'llama:explorer-browser-ready', event => {
        catalogCount = Number(event.detail?.count || 0);
        if (mode === 'sites' && !hasSites()) switchTab('place');
        if (mode === 'place' && event.detail?.selectedSite) reflect('site', event.detail.selectedSite);
        paint();
    });

    // Capture linked popup clicks before Leaflet's own propagation guard.
    listen(document, 'click', event => {
        const link = event.target.closest?.('[data-explorer-resource]');
        if (link && (section.contains(link) || link.closest('.place-map-card'))
            && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey) {
            event.preventDefault();
            event.stopPropagation();
            void selectResource(link.dataset.explorerResource);
        }
    }, true);

    listen(document, 'click', event => {
        const area = event.target.closest?.('[data-stay-area-id]');
        if (area && section.contains(area) && !window.LlamaScoutExplorer) {
            window.dispatchEvent(new CustomEvent('llama:explorer-selection', {
                detail: { kind: 'area', id: area.dataset.stayAreaId, origin: 'card' },
            }));
        }
        const mappedRow = event.target.closest?.('[data-stay-map-site-id]');
        if (mappedRow && section.contains(mappedRow)) reflect('mapped', mappedRow.dataset.stayMapSiteId);
    });

    tabs.addEventListener('keydown', event => {
        if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
        const available = [...tabs.querySelectorAll('button:not([hidden])')];
        const index = available.indexOf(document.activeElement);
        if (index < 0) return;
        event.preventDefault();
        const next = event.key === 'Home' ? 0 : event.key === 'End' ? available.length - 1
            : (index + (event.key === 'ArrowRight' ? 1 : -1) + available.length) % available.length;
        available[next].click();
        available[next].focus();
    });

    const intro = section.querySelector('.place-stay-intro');
    if (intro) intro.textContent = 'Choose Place, Sites or Resources to explore their details.';
    if (initial.get('resource') && resources.some(row => row.dataset.explorerResource === initial.get('resource'))) {
        void selectResource(initial.get('resource'));
    } else if (initial.get('area') && legacy.some(row => row.dataset.stayAreaId === initial.get('area'))) {
        reflect('area', initial.get('area'));
    } else if (initial.get('site') && hasSites()) {
        const current = window.LlamaScoutCampsiteBrowser?.selectedSite();
        mode = 'sites';
        selected = current || '';
        selectionType = current ? 'site' : '';
        paint();
    } else {
        if (initial.has('resource')) setUrl('');
        paint();
    }
    };
    window.LlamaScoutSeasonScope?.register?.('place-explorer-tabs.js', initialize);
    initialize();
})();

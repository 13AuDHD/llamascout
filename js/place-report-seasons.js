/* Calendar years and report seasons navigate in place. */
(() => {
    'use strict';
    const selector = '[data-place-operating-calendar]';
    const mapSelector = '[data-place-season-map]';
    const contentSelector = '[data-place-season-content]';
    if (!document.querySelector(selector)) return;
    let pending = null;
    let applying = false;
    let queued = null;
    const cache = new Map();
    const selectionKeys = ['site','area','resource'];
    const withSelection = target => {
        const current = new URL(window.location.href);
        for (const key of selectionKeys) {
            const value = current.searchParams.get(key);
            if (value && (key === 'resource' || /^[1-9][0-9]*$/.test(value))) target.searchParams.set(key,value);
            else target.searchParams.delete(key);
        }
        return target;
    };
    const fragmentKey = url => {
        const key = new URL(url);
        key.hash = '';
        for (const field of selectionKeys) key.searchParams.delete(field);
        key.searchParams.sort();
        return key.href;
    };
    const rememberCalendar = () => {
        const root = document.querySelector(selector);
        const url = new URL(window.location.href);
        if (!root) return;
        url.searchParams.set('calendar_year',root.dataset.calendarYear);
        cache.set(fragmentKey(url),root.outerHTML);
    };
    rememberCalendar();
    // Only these already trusted Place scripts initialize the replaced DOM.
    // Library scripts (Leaflet, H3, markers and preferences) remain loaded.
    const modules = new Set([
        'place-map.js','place-campsite-points.js','map-land-overlays.js',
        'map-weather-overlays.js','place-map-cell-overlays.js','map-tools.js',
        'place-dispersed-roads.js','place-campsites.js','place-explorer.js',
        'place-overnight-options.js','place-stay-selection-map.js',
        'place-campsite-detail-media.js','place-campsite-horizontal-scroll.js',
        'place-explorer-tabs.js','place-report-warnings.js'
    ]);
    function moduleUrl(script) {
        const value = script.getAttribute('src');
        if (!value) return null;
        const url = new URL(value,window.location.origin);
        if (url.origin !== window.location.origin || !url.pathname.startsWith('/js/')
            || !modules.has(url.pathname.slice(4))) return null;
        return url.href;
    }
    function runModule(src) {
        // Modules already loaded on the Place page retain their initializer.
        // No sequential network reloads or unbounded script-load wait.
        const name=new URL(src).pathname.split('/').pop();
        if (window.LlamaScoutSeasonScope.initialize(name)) return Promise.resolve();
        return new Promise((resolve,reject) => {
            const script = document.createElement('script');
            script.src = src;
            const timer=window.setTimeout(()=>finish(false),6000);
            function finish(ok) {
                window.clearTimeout(timer);
                script.remove();
                if (ok) resolve();
                else reject(new Error('Unable to initialize seasonal report'));
            }
            script.onload = () => finish(true);
            script.onerror = () => finish(false);
            document.head.append(script);
        });
    }
    function showPending(root, link) {
        root.querySelector('[data-calendar-update-status]')?.remove();
        const status=document.createElement('span');
        status.dataset.calendarUpdateStatus='1';
        status.setAttribute('role','status');
        const label=link.querySelector('strong')?.textContent?.trim() || link.getAttribute('aria-label') || link.textContent.trim();
        status.textContent=link.hasAttribute('data-calendar-season-link')
            ? 'Loading '+(label || 'report')+'…' : 'Loading calendar…';
        (root.querySelector('.oc-selection') || root.querySelector('.oc-header') || root).append(status);
    }
    async function replaceSeason(target, controller) {
        const endpoint = new URL(target);
        endpoint.hash = '';
        endpoint.searchParams.set('fragment','season');
        const response = await fetch(endpoint,{credentials:'same-origin',cache:'no-store',signal:controller.signal});
        const data = await response.json();
        if (!response.ok || !data.ok || data.slug !== target.searchParams.get('slug') || typeof data.html !== 'string') {
            throw new Error('Season unavailable');
        }
        const template = document.createElement('template');
        template.innerHTML = data.html;
        const nextMap = template.content.querySelector(mapSelector);
        const nextContent = template.content.querySelector(contentSelector);
        const nextCalendar = nextContent?.querySelector(selector);
        const oldMap = document.querySelector(mapSelector);
        const oldContent = document.querySelector(contentSelector);
        if (!nextMap || !nextContent || !oldMap || !oldContent || !nextCalendar
            || nextCalendar.dataset.calendarYear !== target.searchParams.get('calendar_year')
            || !window.LlamaScoutSeasonScope) throw new Error('Invalid season response');
        if (controller.signal.aborted) return;
        // If a Site/Resource was selected during the request, use that current
        // identity; the new browser will load its authorized seasonal details.
        withSelection(target);
        const oldInstance = window.LlamaScoutMap?.map;
        let view = null;
        try { if (oldInstance) view = {center:oldInstance.getCenter(),zoom:oldInstance.getZoom()}; } catch {}
        const hasFocus = document.activeElement?.matches('[data-calendar-season-link]');
        const focusHref = document.activeElement?.getAttribute('href');
        const scripts = [...template.content.querySelectorAll('script[src]')];
        const browserScript = [...document.querySelectorAll('script[src]')]
            .find(script => moduleUrl(script)?.includes('/js/place-campsites.js'));
        const immediate = scripts.filter(s => !s.defer).map(moduleUrl).filter(Boolean);
        if (browserScript) immediate.push(moduleUrl(browserScript));
        const deferred = scripts.filter(s => s.defer).map(moduleUrl).filter(Boolean);
        // Remove executable script tags; explicitly run only the allowed
        // modules, in their original synchronous/deferred order.
        scripts.forEach(script => script.remove());
        applying = true;
        window.LlamaScoutSeasonScope.reset(!!view);
        if (oldInstance) oldInstance.remove();
        for (const name of ['LlamaScoutMap','LlamaScoutSiteMap','LlamaScoutCampsiteBrowser',
            'LlamaScoutExplorer','LlamaScoutSiteCatalogCount','LlamaScoutReportWarnings','LlamaScoutReportWarningsState']) {
            delete window[name];
        }
        window.history.replaceState(null,'',target);
        oldMap.replaceWith(nextMap);
        oldContent.replaceWith(nextContent);
        nextCalendar.setAttribute('aria-busy','true');
        cache.clear();
        rememberCalendar();
        for (const src of [...new Set([...immediate,...deferred])]) await runModule(src);
        if (view && window.LlamaScoutMap?.map) window.LlamaScoutMap.map.setView(view.center,view.zoom,{animate:false});
        if (hasFocus && focusHref) {
            [...nextCalendar.querySelectorAll('[data-calendar-season-link]')]
                .find(link => link.getAttribute('href')===focusHref)?.focus({preventScroll:true});
        }
    }
    document.addEventListener('click', async event => {
        const link = event.target.closest?.('[data-calendar-year-link],[data-calendar-season-link]');
        if (!link || !link.closest(selector) || event.defaultPrevented || event.button !== 0
            || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const target = withSelection(new URL(link.getAttribute('href'),window.location.href));
        event.preventDefault();
        if (applying) {
            queued=target.href;
            showPending(document.querySelector(selector),link);
            return;
        }
        if (pending) pending.abort();
        const controller = new AbortController();
        pending = controller;
        const deadline=window.setTimeout(()=>{ if (pending===controller && !applying) { controller.abort(); window.location.assign(target.href); } },15000);
        const root = document.querySelector(selector);
        root.setAttribute('aria-busy','true');
        showPending(root,link);
        const focusDirection=link.getAttribute('aria-label');
        try {
            if (link.hasAttribute('data-calendar-season-link')) {
                await replaceSeason(target,controller);
                return;
            }
            const key=fragmentKey(target);
            let html=cache.get(key);
            if (!html) {
                const endpoint=new URL('/api/place-operating-calendar.php',window.location.origin);
                endpoint.search=target.search;
                const response=await fetch(endpoint,{credentials:'same-origin',cache:'no-store',signal:controller.signal});
                const data=await response.json();
                if (!response.ok || !data.ok || typeof data.html!=='string') throw new Error('Calendar unavailable');
                html=data.html;
            }
            if (controller.signal.aborted) return;
            const template=document.createElement('template');
            template.innerHTML=html;
            const next=template.content.querySelector(selector);
            if (!next || next.dataset.calendarYear!==target.searchParams.get('calendar_year')) throw new Error('Invalid calendar response');
            cache.set(key,html);
            const hadFocus=document.activeElement===link;
            root.replaceWith(next);
            const updated=new URL(window.location.href);
            updated.searchParams.set('calendar_year',next.dataset.calendarYear);
            window.history.replaceState(null,'',updated);
            if (hadFocus) [...next.querySelectorAll('[data-calendar-year-link]')]
                .find(a=>a.getAttribute('aria-label')===focusDirection)?.focus({preventScroll:true});
        } catch (error) {
            if (!controller.signal.aborted) {
                // Canonical URL still works if a request fails or an older
                // cached page lacks the new markup. Never show stale prices.
                window.location.assign(target.href);
            }
        } finally {
            window.clearTimeout(deadline);
            if (pending===controller) {
                applying=false; pending=null;
                const calendar=document.querySelector(selector);
                calendar?.removeAttribute('aria-busy');
                calendar?.querySelector('[data-calendar-update-status]')?.remove();
                // If a tap arrived during initialization, honor the latest one.
                if (queued) {
                    const url=new URL(queued);
                    queued=null;
                    const next=[...calendar?.querySelectorAll('[data-calendar-season-link],[data-calendar-year-link]') || []]
                        .find(a=>fragmentKey(new URL(a.getAttribute('href'),window.location.href))===fragmentKey(url));
                    next?.dispatchEvent(new MouseEvent('click',{bubbles:true,cancelable:true,button:0}));
                }
            }
        }
    });
})();

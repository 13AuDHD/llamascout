/* Calendar is the season picker. Year navigation updates only the calendar. */
(() => {
    'use strict';
    const selector = '[data-place-operating-calendar]';
    if (!document.querySelector(selector)) return;
    let pending = null;
    const cache = new Map();
    const currentSite = () => new URL(window.location.href).searchParams.get('site');
    const withSite = target => {
        const site = currentSite();
        if (site && /^[1-9][0-9]*$/.test(site)) target.searchParams.set('site', site);
        else target.searchParams.delete('site');
        return target;
    };
    const fragmentKey = url => {
        const key = new URL(url);
        key.hash = '';
        key.searchParams.delete('site'); // current Site is preserved at click time
        key.searchParams.sort();
        return key.href;
    };
    const initial = document.querySelector(selector);
    const current = new URL(window.location.href);
    current.searchParams.set('calendar_year', initial.dataset.calendarYear);
    cache.set(fragmentKey(current), initial.outerHTML);

    document.addEventListener('click', async event => {
        const link = event.target.closest?.('[data-calendar-year-link],[data-calendar-season-link]');
        if (!link || !link.closest(selector) || event.defaultPrevented || event.button !== 0
            || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const target = withSite(new URL(link.getAttribute('href'), window.location.href));
        // Season selection reloads the canonical report and its authorized Site
        // details. The year alone is presentation and never reloads the page.
        if (link.hasAttribute('data-calendar-season-link')) {
            link.setAttribute('href',target.pathname+target.search+target.hash);
            return;
        }
        event.preventDefault();
        if (pending) pending.abort();
        const controller = new AbortController();
        pending = controller;
        const root = document.querySelector(selector);
        root.setAttribute('aria-busy','true');
        const focusDirection=link.getAttribute('aria-label');
        try {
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
            // No page reload, no scroll jump, and no loss of selected Site.
            window.history.replaceState(null,'',updated);
            if (hadFocus) [...next.querySelectorAll('[data-calendar-year-link]')]
                .find(a=>a.getAttribute('aria-label')===focusDirection)?.focus({preventScroll:true});
        } catch (error) {
            if (!controller.signal.aborted) window.location.assign(target.href);
        } finally {
            if (pending===controller) { pending=null; document.querySelector(selector)?.removeAttribute('aria-busy'); }
        }
    });
})();

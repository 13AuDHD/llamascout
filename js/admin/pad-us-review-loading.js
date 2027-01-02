(() => {
    'use strict';
    const paths = new Set(['/pad-us-sync.php','/pad-us-units.php','/pad-us-classifications.php']);
    const overlay = document.createElement('div');
    overlay.className = 'pad-review-loading';
    overlay.hidden = true;
    overlay.setAttribute('role','status');
    overlay.setAttribute('aria-live','polite');
    const card = document.createElement('div');
    const spinner = document.createElement('span');
    spinner.className = 'pad-review-loading-spinner';
    spinner.setAttribute('aria-hidden','true');
    const copy = document.createElement('span');
    const title = document.createElement('strong');
    const detail = document.createElement('small');
    copy.append(title, detail);
    card.append(spinner,copy);
    overlay.append(card);
    document.body.append(overlay);
    const matches = value => {
        const url = new URL(value,location.href);
        return url.origin === location.origin && paths.has(url.pathname);
    };
    const show = () => {
        title.textContent = 'Loading PAD-US reference data…';
        detail.textContent = 'National results can take longer. Please wait.';
        overlay.hidden = false;
    };
    document.addEventListener('click', event => {
        if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        const link = event.target instanceof Element ? event.target.closest('a[href]') : null;
        if (!link || link.hasAttribute('download') || (link.target && link.target !== '_self')) return;
        if (matches(link.href) && new URL(link.href).hash === '') show();
    });
    document.addEventListener('submit', event => {
        const form = event.target;
        if (!event.defaultPrevented && form instanceof HTMLFormElement && form.method.toLowerCase() === 'get' && matches(form.action) && (!form.target || form.target === '_self')) show();
    });
    window.addEventListener('pageshow', () => { overlay.hidden = true; });
})();

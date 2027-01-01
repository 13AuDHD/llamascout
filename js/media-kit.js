(() => {
    'use strict';
    const root = document.querySelector('[data-media-kit]');
    if (!root) return;
    const status = root.querySelector('[data-mk-copy-status]');
    let timer;
    function announce(message) {
        status.textContent = message;
        clearTimeout(timer);
        timer = setTimeout(() => { status.textContent = ''; }, 3000);
    }
    async function copy(value) {
        try {
            if (navigator.clipboard && window.isSecureContext) {
                await navigator.clipboard.writeText(value);
            } else {
                const field = document.createElement('textarea');
                field.value = value;
                field.setAttribute('readonly', '');
                field.style.position = 'fixed';
                field.style.opacity = '0';
                root.append(field);
                field.select();
                const result = document.execCommand('copy');
                field.remove();
                if (!result) throw Error('Copy unavailable');
            }
            announce('Copied to clipboard.');
        } catch {
            announce('Copy unavailable. Select and copy the text manually.');
        }
    }
    root.addEventListener('click', (event) => {
        const button = event.target.closest('button[data-mk-copy], button[data-mk-copy-boilerplate]');
        if (!button) return;
        const value = button.dataset.mkCopy || root.querySelector('[data-mk-boilerplate]').textContent.trim();
        copy(value);
    });
})();

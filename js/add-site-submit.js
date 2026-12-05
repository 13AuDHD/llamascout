(() => {
    'use strict';
    const form = document.getElementById('add-site-main-form');
    if (!form) return;
    const status = form.querySelector('[data-site-submit-status]');
    if (!status) return;
    const show = message => {
        status.textContent = message;
        status.hidden = false;
        status.scrollIntoView?.({block:'nearest'});
    };
    form.addEventListener('llama:site-submit-blocked', event => {
        show(event.detail?.message || 'Check the Parent Place before submitting.');
    });
    let firstInvalid = null;
    form.addEventListener('invalid', event => {
        // Visit validation stays in card mode and is handled by the shared adapter.
        if (form.classList.contains('is-scout-card-view')
            && event.target.closest('[data-scout-card-group="Visit Details"]')) return;
        if (firstInvalid) return;
        firstInvalid = event.target;
        const field = firstInvalid;
        const wrapper = field.closest('.contribution-field, .contribution-check, [data-report-field]');
        const label = wrapper?.querySelector('label, .place-report-field-label, legend')?.textContent?.trim()
            || field.getAttribute('aria-label') || field.name || 'a required field';
        show('Check ' + label + ': ' + (field.validationMessage || 'This field needs an answer.'));
        // The shared card adapter switches to full view on invalid. Wait
        // until that synchronous handler has restored the original panels.
        queueMicrotask(() => {
            for (let node = field.parentElement; node && node !== form; node = node.parentElement) {
                if (node.tagName === 'DETAILS') node.open = true;
            }
            field.scrollIntoView?.({block:'center'});
            field.focus?.({preventScroll:true});
            firstInvalid = null;
        });
    }, true);
    form.addEventListener('submit', event => {
        if (event.defaultPrevented) return;
        if (form.querySelector('[data-photo-uploader][aria-busy="true"]')) {
            event.preventDefault();
            show('A photo is still uploading. Try again when the upload finishes.');
            return;
        }
        status.hidden = true;
        form.dispatchEvent(new CustomEvent('llama:photo-uploader-sync'));
    });
    // A cancelled submit is not a successful save; shared recovery must
    // remain active after any validation or upload block.
    form.addEventListener('submit', event => {
        queueMicrotask(() => {
            if (event.defaultPrevented) form.dispatchEvent(new CustomEvent('llama:place-draft-save-failed'));
        });
    });
})();

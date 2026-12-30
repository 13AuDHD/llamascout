(() => {
    'use strict';
    const header=document.querySelector('[data-order-status-refresh]');
    if (!header) return;
    const next=new URL(header.dataset.orderStatusRefresh,window.location.origin);
    if (next.origin!==window.location.origin||next.pathname!=='/checkout-complete.php') return;
    window.setTimeout(()=>window.location.replace(next.href),2000);
})();

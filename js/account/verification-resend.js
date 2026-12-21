(() => {
  for (const button of document.querySelectorAll('[data-verification-resend-wait]')) {
    const seconds = Number(button.dataset.verificationResendWait);
    if (seconds <= 0) continue;
    const deadline = Date.now() + seconds * 1000;
    const tick = () => {
      const left = Math.ceil((deadline - Date.now()) / 1000);
      if (left <= 0) {
        button.disabled = false;
        button.style.removeProperty('opacity');
        button.style.removeProperty('cursor');
        button.textContent = 'Resend Verification Email';
        return;
      }
      button.textContent = 'Resend Verification Email (' + left + 's)';
      setTimeout(tick, 200);
    };
    tick();
  }
})();

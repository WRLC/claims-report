(() => {
  const panel = document.querySelector('.partner-verification');
  const input = document.querySelector('#partner-verification-code');
  const button = document.querySelector('#partner-verify-button');
  const feedback = document.querySelector('#partner-code-help');
  if (!panel || !input || !button || !feedback) return;

  const update = () => {
    const digits = input.value.replace(/\D/g, '').slice(0, 6);
    if (digits !== input.value) input.value = digits;
    const remaining = 6 - digits.length;
    const ready = remaining === 0;
    button.disabled = !ready;
    feedback.classList.toggle('is-ready', ready);
    feedback.textContent = ready
      ? 'Code ready. Select “Verify code” to continue.'
      : `Enter ${remaining} more ${remaining === 1 ? 'digit' : 'digits'} from your email.`;
  };

  input.addEventListener('input', update);
  input.addEventListener('paste', () => window.setTimeout(update, 0));
  update();
  if (panel.dataset.codeSent === 'true') input.focus({ preventScroll: true });
})();

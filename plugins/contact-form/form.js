document.addEventListener('submit', async function (event) {
  const form = event.target;
  if (!form.matches('[data-contact-form]')) return;
  event.preventDefault();
  const button = form.querySelector('button[type="submit"]');
  const status = form.querySelector('[role="status"]');
  if (button.disabled) return;
  button.disabled = true;
  status.hidden = true;
  try {
    const response = await fetch(form.action, {method: 'POST', body: new FormData(form)});
    const result = await response.json();
    status.textContent = result.message;
    status.classList.toggle('is-error', !response.ok);
    if (response.ok) form.reset();
  } catch (error) {
    status.textContent = document.documentElement.lang === 'ru'
      ? 'Не удалось отправить заявку. Попробуйте позже.' : 'Unable to send. Please try again.';
    status.classList.add('is-error');
  } finally {
    button.disabled = false;
    status.hidden = false;
  }
});

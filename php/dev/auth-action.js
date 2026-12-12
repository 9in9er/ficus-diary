// Development only. Fragments are removed before any network request; no storage/analytics.
const fragment = new URLSearchParams(location.hash.slice(1));
let token = fragment.get('token') || '';
const purpose = fragment.get('purpose');
history.replaceState(null, '', location.pathname);
const form = document.getElementById('action-form');
const status = document.getElementById('status');
form.addEventListener('submit', async event => {
  event.preventDefault();
  const password = document.getElementById('password');
  const grant = document.getElementById('grant');
  const email = document.getElementById('email').value;
  const actions = {
    invitation: ['register', { invitationToken: token, email, password: password.value }],
    verify_email: ['email/verify', { token }],
    reset_password: ['password/reset', { token, newPassword: password.value }],
    email_change: ['email-change/confirm', { token }],
    activation: ['activation/start', { grant: grant.value, email }],
    activation_email: ['activation/finish', { grant: grant.value, emailToken: token, newPassword: password.value }],
  };
  const action = actions[purpose];
  if (!action) { status.textContent = 'Неизвестное действие.'; return; }
  form.querySelector('button').disabled = true;
  try {
    const bootstrap = await fetch('/api/v1/auth/session', { credentials: 'same-origin', cache: 'no-store' });
    const session = await bootstrap.json();
    if (!bootstrap.ok) throw new Error('session');
    const response = await fetch(`/api/v1/auth/${action[0]}`, {
      method: 'POST', credentials: 'same-origin', cache: 'no-store',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': session.data.csrfToken },
      body: JSON.stringify(action[1]),
    });
    status.textContent = response.ok ? 'Запрос принят. Проверьте тестовую почту, если действие требует подтверждения.' : 'Запрос не выполнен. Проверьте срок ссылки и данные.';
    if (response.ok) token = '';
  } catch { status.textContent = 'Сервис недоступен. Повторите запрос позже.'; }
  finally { password.value = ''; grant.value = ''; form.querySelector('button').disabled = false; }
});

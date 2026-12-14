let action = null;
const purposes = ['invitation', 'verify_email', 'reset_password', 'email_change', 'activation_email'];
export function captureAction(surface) {
  const fragment = surface.__ficusActionFragment || surface.location.hash;
  delete surface.__ficusActionFragment;
  if (surface.location.pathname !== '/auth/action' && !/purpose=|token=/.test(fragment)) return;
  surface.history.replaceState(null, '', surface.location.pathname + surface.location.search);
  const values = new URLSearchParams(fragment.slice(1));
  const purpose = values.get('purpose'), token = values.get('token');
  action = purposes.includes(purpose) && /^[a-f0-9]{64}$/.test(token || '') ? { purpose, token } : { purpose: 'invalid' };
}
// Single read; never persist proof in URL/storage or log it.
export function takeAction() { const value = action; action = null; return value; }

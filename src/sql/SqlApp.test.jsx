import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { AuthContext } from '../contexts/AuthContext';
import AuthGuard from '../components/AuthGuard';
import SqlApp, { SqlAuthScreen, errorText } from './SqlApp';
import { captureAction, takeAction } from './action';
jest.mock('../components/YandexMetrika', () => { throw Error('SQL must not initialize analytics'); });
const token = 'c'.repeat(64);
function setup(action, overrides = {}) {
  const auth = { user: null, authLoading: false, authError: null, retrySession: jest.fn(), login: jest.fn().mockResolvedValue({}), authAction: jest.fn().mockResolvedValue({}), ...overrides };
  render(<MemoryRouter><AuthContext.Provider value={auth}><SqlAuthScreen initialAction={action} /></AuthContext.Provider></MemoryRouter>); return auth;
}
test('default form has closed registration, no public registration button', () => { setup(); expect(screen.getByText('Регистрация доступна только по приглашению.')).toBeInTheDocument(); expect(screen.queryByRole('button', { name: /регистрац/i })).toBeNull(); });
test('login submits once and clears password', async () => { const auth = setup(); fireEvent.change(screen.getByLabelText('Email'), { target: { value: 'local@example.invalid' } }); fireEvent.change(screen.getByLabelText('Пароль'), { target: { value: 'ephemeral synthetic phrase' } }); const button = screen.getByRole('button', { name: 'Войти' }); fireEvent.click(button); fireEvent.click(button); await waitFor(() => expect(auth.login).toHaveBeenCalledTimes(1)); await waitFor(() => expect(screen.getByLabelText('Пароль')).toHaveValue('')); });
test('blocked/invalid password presents generic server contract message', async () => { setup(null, { login: jest.fn().mockRejectedValue({ code: 'invalid_credentials', status: 401 }) }); fireEvent.submit(screen.getByRole('button', { name: 'Войти' }).closest('form')); expect(await screen.findByRole('alert')).toHaveTextContent('Проверьте данные и доступность аккаунта'); });
test('registration requires a separate affirmative choice and keeps the invitation in the request only', async () => {
  const auth = setup({ purpose: 'invitation', token });
  const consent = screen.getByRole('checkbox', { name: /Я даю согласие/ });
  expect(consent).toBeRequired();
  expect(consent).not.toBeChecked();
  const form = consent.closest('form');
  fireEvent.submit(form);
  expect(auth.authAction).not.toHaveBeenCalled();
  expect(screen.getByRole('alert')).toHaveTextContent('требуется согласие');
  const links = screen.getAllByRole('link');
  expect(links.filter(link => link.pathname.startsWith('/legal/'))).toHaveLength(3);
  for (const link of links) {
    expect(link.href).not.toContain(token);
    expect(link).toHaveAttribute('target', '_blank');
  }
  fireEvent.click(consent);
  fireEvent.submit(form);
  await waitFor(() => expect(auth.authAction).toHaveBeenCalledWith('register', {
    invitationToken: token, email: '', password: '', consentAccepted: true, consentVersion: 'beta-1',
  }));
});

test.each([
  ['privacy', 'Политика обработки персональных данных'],
  ['terms', 'Условия использования'],
  ['consent/beta-1', 'Согласие на обработку персональных данных'],
  ['consent/unknown', 'Документ или версия не найдены'],
])('public document %s renders independently of the session', (path, title) => {
  const originCheck = jest.spyOn(require('../api/client'), 'assertSqlOrigin').mockImplementation(() => {});
  window.history.replaceState(null, '', '/legal/' + path);
  try {
    render(<SqlApp />);
    expect(screen.getByRole('heading', { level: 1, name: title })).toBeVisible();
    if (!path.includes('unknown')) expect(screen.getByText(/Черновик · Версия beta-1/)).toBeVisible();
    expect(screen.queryByRole('textbox')).toBeNull();
  } finally {
    originCheck.mockRestore();
    window.history.replaceState(null, '', '/');
  }
});

test.each([
  ['verify_email', 'email/verify', { token }],
  ['reset_password', 'password/reset', { token, newPassword: '' }],
  ['email_change', 'email-change/confirm', { token }],
  ['activation_email', 'activation/finish', { grant: '', emailToken: token, newPassword: '' }],
])('%s fragment invokes existing endpoint with proof in body only', async (purpose, route, body) => { const auth = setup({ purpose, token }); fireEvent.submit(screen.getByRole('button', { name: 'Продолжить' }).closest('form')); await waitFor(() => expect(auth.authAction).toHaveBeenCalledWith(route, body)); expect(await screen.findByRole('status')).toBeInTheDocument(); expect(window.location.href).not.toContain(token); });
test('forgot password keeps generic accepted message', async () => { const auth = setup(); fireEvent.click(screen.getByRole('button', { name: 'Забыли пароль?' })); fireEvent.submit(screen.getByRole('button', { name: 'Продолжить' }).closest('form')); await waitFor(() => expect(auth.authAction).toHaveBeenCalledWith('password/forgot', { email: '' })); expect(await screen.findByRole('status')).toHaveTextContent('Если данные подходят'); });
test('activation start uses owner grant and email', async () => { const auth = setup(); fireEvent.click(screen.getByRole('button', { name: 'Активация' })); fireEvent.submit(screen.getByRole('button', { name: 'Продолжить' }).closest('form')); await waitFor(() => expect(auth.authAction).toHaveBeenCalledWith('activation/start', { email: '', grant: '' })); });
test('expired/used action link explains generic rejection', async () => { setup({ purpose: 'reset_password', token }, { authAction: jest.fn().mockRejectedValue({ status: 422, code: 'invalid_token' }) }); fireEvent.submit(screen.getByRole('button', { name: 'Продолжить' }).closest('form')); expect(await screen.findByRole('alert')).toHaveTextContent('Ссылка недействительна, использована'); });
test('bootstrap error offers retry and does not display login form', () => { const auth = setup(null, { authError: new Error('network') }); expect(screen.queryByLabelText('Пароль')).toBeNull(); fireEvent.click(screen.getByRole('button', { name: 'Повторить проверку' })); expect(auth.retrySession).toHaveBeenCalledTimes(1); });
test('guard never exposes protected account on network failure', () => { const retrySession = jest.fn(); render(<AuthContext.Provider value={{ user: null, authError: {}, retrySession }}><AuthGuard>private</AuthGuard></AuthContext.Provider>); expect(screen.queryByText('private')).toBeNull(); fireEvent.click(screen.getByRole('button')); expect(retrySession).toHaveBeenCalled(); });
test('guard permits authenticated and waits while checking', () => { const view = render(<AuthContext.Provider value={{ user: null, authLoading: true }}><AuthGuard>private</AuthGuard></AuthContext.Provider>); expect(screen.queryByText('private')).toBeNull(); view.rerender(<AuthContext.Provider value={{ user: { id: 'local' }, authLoading: false }}><AuthGuard>private</AuthGuard></AuthContext.Provider>); expect(screen.getByText('private')).toBeInTheDocument(); });
test('early fragment extraction is single-read and removes global vault', () => { const replaceState = jest.fn(); const surface = { location: { pathname: '/auth/action', search: '', hash: '' }, __ficusActionFragment: `#purpose=reset_password&token=${token}`, history: { replaceState } }; captureAction(surface); expect(replaceState).toHaveBeenCalledWith(null, '', '/auth/action'); expect(surface.__ficusActionFragment).toBeUndefined(); expect(takeAction()).toEqual({ purpose: 'reset_password', token }); expect(takeAction()).toBeNull(); });
test('malformed fragments are scrubbed and rejected', () => { const surface = { location: { pathname: '/auth/action', search: '', hash: '#purpose=unknown&token=secret' }, history: { replaceState: jest.fn() } }; captureAction(surface); expect(takeAction()).toEqual({ purpose: 'invalid' }); expect(surface.history.replaceState).toHaveBeenCalled(); });
test.each([403, 409, 422, 429, 503])('safe UI explains %s without reflecting private server messages', status => { expect(errorText({ status, message: token, retryAfter: 3 })).not.toContain(token); expect(errorText({ status, retryAfter: 3 }).length).toBeGreaterThan(10); });
test('background session network error hides protected inputs but preserves unsaved state until retry', () => { const user = { id: 'local' }; const view = render(<AuthContext.Provider value={{ user, retainGuardState: true }}><AuthGuard><input aria-label='unsaved' defaultValue='draft' /></AuthGuard></AuthContext.Provider>); fireEvent.change(screen.getByLabelText('unsaved'), { target: { value: 'retained' } }); view.rerender(<AuthContext.Provider value={{ user, retainGuardState: true, authError: {}, retrySession: jest.fn() }}><AuthGuard><input aria-label='unsaved' defaultValue='draft' /></AuthGuard></AuthContext.Provider>); expect(screen.getByLabelText('unsaved')).not.toBeVisible(); view.rerender(<AuthContext.Provider value={{ user, retainGuardState: true }}><AuthGuard><input aria-label='unsaved' defaultValue='draft' /></AuthGuard></AuthContext.Provider>); expect(screen.getByLabelText('unsaved')).toHaveValue('retained'); });

test('unverified accounts can request confirmation without a sign-in or identity disclosure', async () => {
  const auth = setup();
  fireEvent.click(screen.getByRole('button', { name: 'Подтвердить почту' }));
  fireEvent.change(screen.getByLabelText('Email'), { target: { value: 'demo@example.invalid' } });
  fireEvent.submit(screen.getByRole('button', { name: 'Продолжить' }).closest('form'));
  expect(await screen.findByRole('status')).toHaveTextContent('Если данные подходят');
  expect(auth.authAction).toHaveBeenCalledWith('email/resend', { email: 'demo@example.invalid' });
});

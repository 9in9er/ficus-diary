import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import SqlAuthProvider from './SqlAuthProvider';
import { useAuth } from '../hooks/useAuth';
jest.mock('../api/client', () => {
  const actual = jest.requireActual('../api/client');
  return { ...actual, SqlApiClient: class extends actual.SqlApiClient { constructor() { super(global.fetch, 'https://localhost:3443'); } } };
});
const csrf = 'd'.repeat(64), user = { id: 'local', email: 'local@example.invalid', status: 'active', role: 'member', revision: 1, emailVerified: true };
let channels;
beforeEach(() => {
  channels = [];
  global.BroadcastChannel = class { constructor() { channels.push(this); } postMessage = jest.fn(); close = jest.fn(); };
  global.fetch = jest.fn().mockResolvedValue({ ok: true, json: async () => ({ data: { user: null, csrfToken: csrf } }) });
});
afterEach(() => { delete global.BroadcastChannel; delete global.fetch; });
function Consumer() { const auth = useAuth(); return <><p>{auth.authLoading ? 'checking' : auth.authError ? 'error' : auth.user?.email || 'anonymous'}</p><button onClick={() => { void auth.login(user.email, 'ephemeral'); }}>login</button></>; }
test('provider bootstraps and propagates logout message without polling or credentials in message', async () => {
  const view = render(<SqlAuthProvider><Consumer /></SqlAuthProvider>); expect(screen.getByText('checking')).toBeInTheDocument(); await screen.findByText('anonymous');
  global.fetch.mockResolvedValueOnce({ ok: true, json: async () => ({ data: { user, csrfToken: csrf } }) }); fireEvent.click(screen.getByText('login')); await screen.findByText(user.email);
  expect(channels[0].postMessage).toHaveBeenCalledWith({ type: 'changed' });
  await act(async () => { channels[0].onmessage({ data: { type: 'logout' } }); }); await screen.findByText('anonymous');
  const count = global.fetch.mock.calls.length; await act(async () => { channels[0].onmessage({ data: { type: 'untrusted' } }); }); expect(global.fetch).toHaveBeenCalledTimes(count);
  view.unmount(); expect(channels[0].close).toHaveBeenCalledTimes(1);
});
test('focus rechecks session when BroadcastChannel is unavailable', async () => {
  delete global.BroadcastChannel;
  render(<SqlAuthProvider><Consumer /></SqlAuthProvider>); await screen.findByText('anonymous');
  fireEvent.focus(window); await waitFor(() => expect(global.fetch).toHaveBeenCalledTimes(2)); await screen.findByText('anonymous');
});

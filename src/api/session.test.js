import { ApiError, SqlAuthApi, SqlApiClient } from './client';
import { SqlSession } from './session';
const csrf = 'b'.repeat(64);
const user = { id: 'synthetic', email: 'synthetic@example.invalid', status: 'active', role: 'member', revision: 1, emailVerified: true };
function setup() {
  const client = new SqlApiClient(jest.fn(), 'https://localhost:3443');
  const api = new SqlAuthApi(client); api.session = jest.fn().mockResolvedValue({ user: null, csrfToken: csrf }); api.logout = jest.fn().mockResolvedValue({}); api.login = jest.fn().mockResolvedValue({ user, csrfToken: csrf }); api.reauth = jest.fn().mockResolvedValue({ csrfToken: csrf });
  const broadcast = jest.fn(), session = new SqlSession(api, broadcast), states = []; session.subscribe(state => states.push(state));
  return { client, api, session, broadcast, states, last: () => states[states.length - 1] };
}
test.each([null, user])('bootstrap waits then installs anonymous/authenticated session', async identity => { const s = setup(); s.api.session.mockResolvedValue({ user: identity, csrfToken: csrf }); expect(s.last().status).toBe('checking'); await s.session.check(); expect(s.last()).toMatchObject({ status: identity ? 'authenticated' : 'anonymous', user: identity }); });
test('network/503 bootstrap is an error with retry, never anonymous', async () => { const s = setup(); s.api.session.mockRejectedValueOnce(new ApiError(503, 'unavailable')); await s.session.check(); expect(s.last().status).toBe('error'); await s.session.retry(); expect(s.last().status).toBe('anonymous'); });
test('successful login resets all registered user caches and broadcasts change', async () => { const s = setup(); const clear = jest.fn(); s.client.registerCache(clear); await s.session.check(); await s.session.login(user.email, 'ephemeral'); expect(s.last().user).toEqual(user); expect(clear).toHaveBeenCalledTimes(2); expect(s.broadcast).toHaveBeenCalledWith('changed'); });
test.each(['wrong password', 'blocked account'])('%s stays generic and anonymous', async () => { const s = setup(); await s.session.check(); s.api.login.mockRejectedValue(new ApiError(401, 'invalid_credentials')); await expect(s.session.login(user.email, 'ephemeral')).rejects.toMatchObject({ code: 'invalid_credentials' }); expect(s.last().status).toBe('anonymous'); });
test('logout hides account before network completes, clears caches and reboots anonymous', async () => { const s = setup(); await s.session.login(user.email, 'ephemeral'); const pending = s.session.logout(); expect(s.last().user).toBeNull(); await pending; expect(s.last().status).toBe('anonymous'); expect(s.broadcast).toHaveBeenCalledWith('logout'); });
test.each(['expired', 'revoked'])('%s cookie is cleared with Origin-protected logout before anonymous bootstrap', async () => { const s = setup(); s.api.session.mockRejectedValueOnce(new ApiError(401, 'unauthorized')); await s.session.check(); expect(s.api.logout).toHaveBeenCalledTimes(1); expect(s.last().status).toBe('anonymous'); });
test('confirmed unauthorized invalidates current account', async () => { const s = setup(); await s.session.login(user.email, 'ephemeral'); s.client.onUnauthorized(); expect(s.last().user).toBeNull(); await s.session.check(); expect(s.last().status).toBe('anonymous'); });
test('cross-tab logout suppresses late login and rechecks after busy operation', async () => { const s = setup(); let finish; s.api.login.mockImplementation(() => new Promise(resolve => { finish = resolve; })); const pending = s.session.login(user.email, 'ephemeral'); s.session.externalChange(); finish({ user, csrfToken: csrf }); await expect(pending).rejects.toThrow('stale_response'); await Promise.resolve(); expect(s.last().status).toBe('anonymous'); });
test('late reauthentication cannot replace another account CSRF', async () => { const s = setup(); let finish; s.api.reauth.mockImplementation(() => new Promise(resolve => { finish = resolve; })); const pending = s.session.reauth('ephemeral'); s.session.externalChange(); finish({ csrfToken: csrf }); await expect(pending).rejects.toThrow('stale_response'); await Promise.resolve(); expect(s.last().status).toBe('anonymous'); });
test('logout failure stays error and retry finishes logout', async () => { const s = setup(); s.api.logout.mockRejectedValueOnce(new ApiError(0, 'network_error')); await s.session.logout(); expect(s.last().status).toBe('error'); await s.session.retry(); expect(s.last().status).toBe('anonymous'); });
test('dispose prevents late account installation', async () => { const s = setup(); let finish; s.api.session.mockImplementation(() => new Promise(resolve => { finish = resolve; })); const pending = s.session.check(); s.session.dispose(); finish({ user, csrfToken: csrf }); await pending; expect(s.last().user).toBeNull(); });
test('focus confirmation of the same identity preserves drafts, caches and uncertain idempotency attempts', async () => { const s = setup(); await s.session.login(user.email, 'ephemeral'); const clear = jest.fn(); s.client.registerCache(clear); s.api.session.mockResolvedValue({ user, csrfToken: csrf }); await s.session.check(true); expect(clear).not.toHaveBeenCalled(); expect(s.last().user.id).toBe(user.id); });
test('focus network failure hides existing identity without discarding its private in-memory forms; retry confirms it', async () => { const s = setup(); await s.session.login(user.email, 'ephemeral'); const clear = jest.fn(); s.client.registerCache(clear); s.api.session.mockRejectedValueOnce(new ApiError(503, 'unavailable')).mockResolvedValueOnce({ user, csrfToken: csrf }); await s.session.check(true); expect(s.last()).toMatchObject({ status: 'error', user }); expect(clear).not.toHaveBeenCalled(); await s.session.retry(); expect(s.last().status).toBe('authenticated'); expect(clear).not.toHaveBeenCalled(); });
test('focus discovery of a different account clears all previous account caches', async () => { const s = setup(); await s.session.login(user.email, 'ephemeral'); const clear = jest.fn(); s.client.registerCache(clear); s.api.session.mockResolvedValue({ user: { ...user, id: 'other' }, csrfToken: csrf }); await s.session.check(true); expect(clear).toHaveBeenCalledTimes(1); expect(s.last().user.id).toBe('other'); });

test('password change confirmation clears account caches, broadcasts logout and opens anonymous session', async () => {
  const s = setup();
  await s.session.login(user.email, 'ephemeral');
  const clear = jest.fn();
  s.client.registerCache(clear);
  s.api.changePassword = jest.fn().mockResolvedValue({ changed: true });
  const anonymous = new Promise(resolve => s.session.subscribe(state => { if (state.status === 'anonymous') resolve(); }));
  await s.session.changePassword('synthetic original', 'synthetic new');
  await anonymous;
  expect(s.broadcast).toHaveBeenLastCalledWith('logout');
  expect(clear).toHaveBeenCalled();
  expect(s.last().status).toBe('anonymous');
});
test('verified focus reuses identity only for the same live session and account revision', async () => {
  const s = setup();
  await s.session.login(user.email, 'ephemeral');
  const first = s.last().user, reset = jest.fn();
  s.client.registerCache(reset);
  s.api.session.mockResolvedValue({ user: { ...user }, csrfToken: csrf });
  await s.session.check(true, true);
  expect(s.last().user).toBe(first);
  expect(s.last().verified.focus).toBe(true);
  await s.session.check(true);
  expect(s.last().verified.focus).toBe(false);
  s.api.session.mockResolvedValueOnce({ user: { ...user, revision: 2 }, csrfToken: csrf });
  await s.session.check(true, true);
  expect(s.last().verified.focus).toBe(false);
  expect(reset).not.toHaveBeenCalled();
  s.api.session.mockResolvedValueOnce({ user, csrfToken: 'e'.repeat(64) });
  await s.session.check(true, true);
  expect(reset).toHaveBeenCalledTimes(1);
  expect(s.last().verified.focus).toBe(false);
  expect(s.api.session).toHaveBeenCalledTimes(4);
  s.session.dispose();
});

test('thumbnail eligibility requires a known live session and ends at invalidation', () => {
  const { client } = setup();
  client.setCsrf(csrf);
  expect(client.canHoldThumbnail()).toBe(false);
  client.setCsrf(csrf, new Date(Date.now() - 1).toISOString());
  expect(client.canHoldThumbnail()).toBe(false);
  client.setCsrf(csrf, new Date(Date.now() + 60000).toISOString());
  expect(client.canHoldThumbnail()).toBe(true);
  client.invalidate(true);
  expect(client.canHoldThumbnail()).toBe(false);
});

test('a later focus response cannot downgrade a concurrent online check', async () => {
  const s = setup();
  await s.session.login(user.email, 'ephemeral');
  const data = { user, csrfToken: csrf };
  let finish;
  s.api.session.mockImplementationOnce(() => new Promise(resolve => { finish = resolve; })).mockResolvedValue(data);
  const online = s.session.check(true);
  await s.session.check(true, true);
  expect(s.last().verified.focus).toBe(false);
  finish(data); await online;
  await s.session.check(true, true);
  expect(s.last().verified.focus).toBe(true);
  s.session.dispose();
});

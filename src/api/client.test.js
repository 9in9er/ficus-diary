import { ApiError, SqlApiClient, SqlAuthApi, assertSqlOrigin, idempotencyKey } from './client';
beforeAll(() => { Object.defineProperty(globalThis, 'crypto', { configurable: true, value: require('crypto').webcrypto }); });
const csrf = 'a'.repeat(64);
const response = (data, status = 200, retry = null) => ({ ok: status < 400, status, json: async () => status < 400 ? { data } : { error: { code: data, message: 'do not expose' } }, headers: { get: () => retry } });
const setup = () => { const transport = jest.fn().mockResolvedValue(response({ ok: true })); return { transport, client: new SqlApiClient(transport, 'https://localhost:3443') }; };
test.each(['http://localhost', 'https://production.invalid', 'https://localhost/path'])('rejects nonlocal/nonHTTPS origin %s', origin => expect(() => new SqlApiClient(jest.fn(), origin)).toThrow('local_https_required'));
test('explicit SQL release origin permits only the approved canonical HTTPS origin', () => {
  expect(() => assertSqlOrigin('https://diary.example.invalid', 'https://diary.example.invalid')).not.toThrow();
  expect(() => assertSqlOrigin('https://other.example.invalid', 'https://diary.example.invalid')).toThrow('configured_https_required');
  expect(() => assertSqlOrigin('http://diary.example.invalid', 'http://diary.example.invalid')).toThrow('configured_https_required');
  expect(() => assertSqlOrigin('https://diary.example.invalid', 'https://diary.example.invalid/path')).toThrow('configured_https_required');
});
test.each(['https://evil.invalid/api/v1/a', '//evil.invalid/api/v1/a', '/api/v1/../secret', '/api/v1/%2e%2e/a', '/api/v1/a\\b', '/api/photos'])('rejects API escape %s', async path => { const { client, transport } = setup(); await expect(client.request(path)).rejects.toThrow('invalid_api_path'); expect(transport).not.toHaveBeenCalled(); });
test.each(['POST', 'PATCH', 'PUT', 'DELETE'])('%s uses JSON cookie CSRF and explicit mutation identity', async method => {
  const { client, transport } = setup(); client.setCsrf(csrf);
  const key = idempotencyKey(); await client.request('/api/v1/plants', { method, body: { name: 'synthetic' }, revision: 3, idempotencyKey: key });
  expect(transport).toHaveBeenCalledTimes(1); expect(transport.mock.calls[0][1]).toMatchObject({ credentials: 'same-origin', mode: 'same-origin', redirect: 'error', cache: 'no-store', referrerPolicy: 'no-referrer', body: JSON.stringify({ name: 'synthetic' }), headers: { 'X-CSRF-Token': csrf, 'If-Match': '3', 'Idempotency-Key': key } });
});
test('CSRF is required even for anonymous login; expired logout is the sole exception', async () => {
  const { client, transport } = setup(); const api = new SqlAuthApi(client);
  await expect(api.login('synthetic@example.invalid', 'value')).rejects.toThrow('csrf_not_ready');
  await api.logout(); expect(transport).toHaveBeenCalledTimes(1);
  await expect(client.request('/api/v1/plants', { method: 'POST', allowExpiredLogout: true })).rejects.toThrow('invalid_logout_request');
});
test.each([401, 403, 409, 422, 429, 503])('preserves HTTP %s, Retry-After and code, never retries', async status => {
  const { client, transport } = setup(); transport.mockResolvedValue(response('server_code', status, '17'));
  await expect(client.request('/api/v1/account')).rejects.toMatchObject({ status, code: 'server_code', retryAfter: 17, message: 'server_code' }); expect(transport).toHaveBeenCalledTimes(1);
});
test('confirmed unauthorized notifies coordinator', async () => { const { client, transport } = setup(); client.onUnauthorized = jest.fn(); transport.mockResolvedValue(response('unauthorized', 401)); await expect(client.request('/api/v1/account')).rejects.toBeInstanceOf(ApiError); expect(client.onUnauthorized).toHaveBeenCalledTimes(1); });
test('invalid JSON is a response error; network failure is distinct', async () => { const { client, transport } = setup(); transport.mockResolvedValue({ ok: true, status: 200, json: async () => { throw Error('private value'); } }); await expect(client.request('/api/v1/account')).rejects.toThrow('invalid_response'); transport.mockRejectedValue(Error('private value')); await expect(client.request('/api/v1/account')).rejects.toThrow('network_error'); });
test('binary upload/download retain shared transport controls', async () => { const { client, transport } = setup(); client.setCsrf(csrf); const blob = new Blob(['synthetic']); transport.mockResolvedValue({ ok: true, blob: async () => blob }); await expect(client.request('/api/v1/photos/ticket', { method: 'PUT', binary: blob, contentType: 'image/png', response: 'blob' })).resolves.toBe(blob); expect(transport.mock.calls[0][1]).toMatchObject({ body: blob, headers: { 'Content-Type': 'image/png' } }); });
test('account generation aborts pending requests, clears caches and rejects late responses', async () => {
  const { client, transport } = setup(); let finish; transport.mockImplementation(() => new Promise(resolve => { finish = resolve; }));
  const reset = jest.fn(); client.registerCache(reset); client.setCsrf(csrf); const pending = client.request('/api/v1/account'); client.invalidate();
  expect(transport.mock.calls[0][1].signal.aborted).toBe(true); expect(reset).toHaveBeenCalledTimes(1); finish(response({ oldAccount: true })); await expect(pending).rejects.toThrow('stale_response'); await expect(client.request('/api/v1/plants', { method: 'POST' })).rejects.toThrow('csrf_not_ready');
});
test('caller cancellation suppresses even an uncooperative late transport', async () => { const { client, transport } = setup(); const controller = new AbortController(); transport.mockImplementation(async () => { controller.abort(); return response({}); }); await expect(client.request('/api/v1/account', { signal: controller.signal })).rejects.toThrow('request_aborted'); });
test('timeout is controlled, no retry', async () => { jest.useFakeTimers(); const { client, transport } = setup(); transport.mockImplementation((url, options) => new Promise((resolve, reject) => options.signal.addEventListener('abort', () => reject(Error('abort'))))); const pending = client.request('/api/v1/account', { timeoutMs: 10 }); const assertion = expect(pending).rejects.toThrow('request_timeout'); jest.advanceTimersByTime(11); await assertion; expect(transport).toHaveBeenCalledTimes(1); jest.useRealTimers(); });
test('settings revision zero is sent unchanged, negative and fractional revisions remain rejected', async () => { const { client, transport } = setup(); client.setCsrf(csrf); await client.request('/api/v1/settings', { method: 'PATCH', revision: 0, body: { preferences: {} } }); expect(transport.mock.calls[0][1].headers['If-Match']).toBe('0'); for (const revision of [-1, 0.1]) await expect(client.request('/api/v1/settings', { method: 'PATCH', revision })).rejects.toThrow('invalid_revision'); });

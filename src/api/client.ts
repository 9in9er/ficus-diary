export interface SqlUser {
  id: string; email: string; emailVerified: boolean;
  status: string; role: 'member' | 'admin'; revision: number;
}
export interface SessionData { user: SqlUser | null; csrfToken: string; expiresAt?: string; accountDeletionEnabled?: boolean }
export interface ApiOptions {
  method?: 'GET' | 'POST' | 'PATCH' | 'DELETE' | 'PUT';
  body?: unknown; binary?: Blob; response?: 'json' | 'blob'; signal?: AbortSignal;
  accept?: 'application/json' | 'application/zip';
  timeoutMs?: number; idempotencyKey?: string; revision?: number;
  contentType?: 'image/jpeg' | 'image/png' | 'image/webp' | 'application/octet-stream';
  allowExpiredLogout?: boolean; handleUnauthorized?: boolean;
  revalidatePhoto?: boolean;
}
export class ApiError extends Error {
  constructor(public readonly status: number, public readonly code: string, public readonly retryAfter: number | null = null) {
    super(code); this.name = 'ApiError';
  }
}
export function idempotencyKey(): string {
  const bytes = new Uint8Array(16); globalThis.crypto.getRandomValues(bytes);
  return Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('');
}
export function assertLocalOrigin(origin: string): void {
  const url = new URL(origin);
  if (url.protocol !== 'https:' || !['localhost', '127.0.0.1', '[::1]'].includes(url.hostname) || url.origin !== origin) {
    throw new ApiError(0, 'local_https_required');
  }
}
declare const process: { env: { REACT_APP_SQL_ORIGIN?: string } };
export function assertSqlOrigin(origin: string, configured = process.env.REACT_APP_SQL_ORIGIN): void {
  if (configured === undefined) {
    assertLocalOrigin(origin);
    return;
  }
  const url = new URL(configured);
  if (url.protocol !== 'https:' || url.origin !== configured || origin !== configured) {
    throw new ApiError(0, 'configured_https_required');
  }
}
/** Same-origin cookies are exclusively browser-managed. No bearer is read or persisted. */
export class SqlApiClient {
  private csrf = '';
  private sessionExpiry = 0;
  private epoch = 0;
  private controllers = new Set<AbortController>();
  private resets = new Set<() => void>();
  onUnauthorized: (() => void) | null = null;
  constructor(private transport: typeof fetch = globalThis.fetch.bind(globalThis), private origin: string = window.location.origin) {
    assertSqlOrigin(origin);
  }
  sameSession(token: string): boolean { return !!this.csrf && this.csrf === token; }
  canHoldThumbnail(): boolean { return !!this.csrf && Date.now() < this.sessionExpiry; }
  setCsrf(token: string, expiresAt?: string): void {
    if (!/^[a-f0-9]{64}$/.test(token)) throw new ApiError(0, 'invalid_response');
    this.csrf = token;
    this.sessionExpiry = expiresAt ? Date.parse(expiresAt) : 0;
  }
  registerCache(clear: () => void): () => void { this.resets.add(clear); return () => this.resets.delete(clear); }
  invalidate(preserveCsrf = false): void {
    this.epoch++; this.controllers.forEach(c => c.abort()); this.controllers.clear();
    this.sessionExpiry = 0;
    if (!preserveCsrf) this.csrf = '';
    this.resets.forEach(clear => clear());
  }
  async request<T>(path: string, options: ApiOptions = {}): Promise<T> {
    const url = new URL(path, this.origin);
    if (!path.startsWith('/api/v1/') || path.startsWith('//') || /\\|\.\.|%2e|%2f|%5c/i.test(path.split('?')[0]) || url.hash || url.origin !== this.origin || !url.pathname.startsWith('/api/v1/')) throw new ApiError(0, 'invalid_api_path');
    const method = options.method || 'GET';
    if (options.revalidatePhoto && (method !== 'GET' || options.response !== 'blob' || !/^\/api\/v1\/plants\/[A-Za-z0-9_-]+\/photo$/.test(url.pathname))) throw new ApiError(0, 'invalid_photo_read');
    const timeout = options.timeoutMs ?? 30000;
    if (!Number.isFinite(timeout) || timeout < 1 || timeout > 120000) throw new ApiError(0, 'invalid_timeout');
    const headers: Record<string, string> = { Accept: options.accept ?? (options.response === 'blob' ? 'image/webp' : 'application/json') };
    if (method !== 'GET') {
      if (!this.csrf && !options.allowExpiredLogout) throw new ApiError(403, 'csrf_not_ready');
      if (this.csrf) headers['X-CSRF-Token'] = this.csrf;
      headers['Content-Type'] = options.binary ? options.contentType || 'application/octet-stream' : 'application/json';
    }
    if (options.allowExpiredLogout && (path !== '/api/v1/auth/logout' || method !== 'POST')) throw new ApiError(0, 'invalid_logout_request');
    if (options.idempotencyKey) {
      if (!/^[A-Za-z0-9._:-]{16,128}$/.test(options.idempotencyKey)) throw new ApiError(0, 'invalid_idempotency_key');
      headers['Idempotency-Key'] = options.idempotencyKey;
    }
    if (options.revision !== undefined) {
      if (!Number.isSafeInteger(options.revision) || options.revision < 0) throw new ApiError(0, 'invalid_revision');
      headers['If-Match'] = String(options.revision);
    }
    const epoch = this.epoch; const controller = new AbortController(); let timedOut = false;
    const abort = () => controller.abort(); options.signal?.addEventListener('abort', abort, { once: true });
    if (options.signal?.aborted) controller.abort();
    const timer = setTimeout(() => { timedOut = true; controller.abort(); }, timeout);
    this.controllers.add(controller);
    const current = () => {
      if (epoch !== this.epoch) throw new ApiError(0, 'stale_response');
      if (controller.signal.aborted) throw new ApiError(0, timedOut ? 'request_timeout' : 'request_aborted');
    };
    try {
      current();
      const response = await this.transport(url.href, {
        method, headers, body: method === 'GET' ? undefined : options.binary || JSON.stringify(options.body ?? {}),
        credentials: 'same-origin', mode: 'same-origin', redirect: 'error', cache: options.revalidatePhoto ? 'no-cache' : 'no-store', referrerPolicy: 'no-referrer', signal: controller.signal,
      });
      current();
      if (response.ok && options.response === 'blob') { const blob = await response.blob(); current(); if (options.revalidatePhoto && blob.type !== 'image/webp') throw new ApiError(0, 'invalid_response'); return blob as unknown as T; }
      let body;
      try { body = await response.json(); } catch { current(); if (response.ok) throw new ApiError(response.status, 'invalid_response'); }
      current();
      if (!response.ok) {
        const code = typeof body?.error?.code === 'string' ? body.error.code : 'request_failed';
        const retry = response.headers.get('Retry-After');
        const retryAfter = retry === null ? null : /^\d+$/.test(retry) ? Number(retry) : Math.max(0, Math.ceil((Date.parse(retry) - Date.now()) / 1000));
        if (response.status === 401 && code === 'unauthorized' && options.handleUnauthorized !== false) this.onUnauthorized?.();
        throw new ApiError(response.status, code, Number.isFinite(retryAfter) ? retryAfter : null);
      }
      if (!body || !Object.prototype.hasOwnProperty.call(body, 'data')) throw new ApiError(0, 'invalid_response');
      return body.data as T;
    } catch (error) {
      if (error instanceof ApiError) throw error;
      current(); throw new ApiError(0, 'network_error');
    } finally { clearTimeout(timer); options.signal?.removeEventListener('abort', abort); this.controllers.delete(controller); }
  }
}
export class SqlAuthApi {
  constructor(public readonly client: SqlApiClient) {}
  session(): Promise<SessionData> { return this.client.request('/api/v1/auth/session', { handleUnauthorized: false }); }
  post<T>(route: string, body: unknown): Promise<T> { return this.client.request(`/api/v1/auth/${route}`, { method: 'POST', body, handleUnauthorized: false }); }
  login(email: string, password: string): Promise<SessionData> { return this.post('login', { email, password }); }
  logout(): Promise<{ loggedOut: boolean }> { return this.client.request('/api/v1/auth/logout', { method: 'POST', allowExpiredLogout: true, handleUnauthorized: false }); }
  changeEmail(newEmail: string): Promise<{ accepted: boolean }> { return this.client.request('/api/v1/account/email-change', { method: 'POST', body: { newEmail } }); }
  changePassword(currentPassword: string, newPassword: string): Promise<{ changed: boolean }> {
    return this.client.request('/api/v1/account/password', { method: 'PATCH', body: { currentPassword, newPassword } });
  }
  reauth(password: string): Promise<{ csrfToken: string; reauthenticated: boolean }> { return this.post('reauth', { password }); }
  reauthForDeletion(password: string): Promise<{ csrfToken: string; proof: string }> {
    return this.post('reauth/account-deletion', { password });
  }
  deleteAccount(proof: string): Promise<{ accepted: boolean }> {
    return this.client.request('/api/v1/account/deletion', { method: 'POST', body: { proof } });
  }
}

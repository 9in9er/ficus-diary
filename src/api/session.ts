import { ApiError, SessionData, SqlAuthApi, SqlUser } from './client';
export interface AuthState {
  status: 'checking' | 'authenticated' | 'anonymous' | 'error';
  user: SqlUser | null;
  error: ApiError | null;
  accountDeletionEnabled?: boolean;
  verified?: { focus: boolean };
}
/** Context owns no bearer/CSRF. This coordinator suppresses late account responses. */
export class SqlSession {
  private epoch = 0; private disposed = false; private busy = false; private pendingLogout = false;
  private listeners = new Set<(s: AuthState) => void>();
  private state: AuthState = { status: 'checking', user: null, error: null };
  private forceRefresh = false;
  private refreshAfterBusy = false;
  private finish(): void { this.busy = false; if (this.refreshAfterBusy && !this.disposed) { this.refreshAfterBusy = false; void this.check(); } }
  constructor(public readonly api: SqlAuthApi, private broadcast: (type: 'logout' | 'changed') => void = () => {}) {
    api.client.onUnauthorized = () => { this.broadcast('logout'); this.externalChange(); };
  }
  subscribe(fn: (s: AuthState) => void): () => void { this.listeners.add(fn); fn(this.state); return () => this.listeners.delete(fn); }
  private publish(state: AuthState): void { if (!this.disposed) { this.state = state; this.listeners.forEach(fn => fn(state)); } }
  private install(data: SessionData, background = false, focus = false): void {
    const sameSession = this.api.client.sameSession(data.csrfToken);
    this.api.client.setCsrf(data.csrfToken, data.expiresAt);
    const value = data.user;
    const user = value === null ? null : { id: value.id, email: value.email, emailVerified: value.emailVerified, role: value.role, status: value.status, revision: value.revision };
    if (user && (typeof user.id !== 'string' || typeof user.email !== 'string' || typeof user.emailVerified !== 'boolean' || !['member', 'admin'].includes(user.role) || !Number.isSafeInteger(user.revision) || user.revision < 1 || user.status !== 'active')) throw new ApiError(0, 'invalid_response');
    const accountDeletionEnabled = data.accountDeletionEnabled ?? this.state.accountDeletionEnabled;
    const previous = this.state.user;
    const unchanged = user && previous && sameSession && this.state.status === 'authenticated'
      && (Object.keys(user) as Array<keyof SqlUser>).every(field => user[field] === previous[field]);
    const verified = background && user && previous?.id === user.id ? { focus: focus && !!unchanged } : undefined;
    this.forceRefresh = false;
    this.publish({ status: user ? 'authenticated' : 'anonymous', user: unchanged ? previous : user, error: null, accountDeletionEnabled, verified });
  }
  async check(background = false, focus = false): Promise<void> {
    if (this.disposed || this.busy) return;
    // A concurrent focus check may supersede the response, but never downgrade a reconnect.
    if (!focus) this.forceRefresh = true;
    const previousUser = this.state.user;
    const retain = background && (previousUser !== null || this.state.status === 'anonymous');
    const epoch = ++this.epoch;
    if (!retain) { this.api.client.invalidate(); this.publish({ status: 'checking', user: null, error: null }); }
    try {
      let data: SessionData;
      try { data = await this.api.session(); }
      catch (error) {
        if (!(error instanceof ApiError) || error.status !== 401) throw error;
        if (epoch !== this.epoch || this.disposed) return;
        if (retain) { this.api.client.invalidate(); this.publish({ status: 'checking', user: null, error: null }); }
        // Server contract: only this Origin-checked expired logout may clear an
        // invalid cookie. A changed active cookie rejects missing CSRF with403.
        await this.api.logout(); data = await this.api.session();
      }
      if (epoch === this.epoch && !this.disposed) {
        if (retain && (previousUser?.id !== data.user?.id || !this.api.client.sameSession(data.csrfToken))) this.api.client.invalidate();
        this.install(data, retain, focus && !this.forceRefresh);
      }
    } catch (error) { if (epoch === this.epoch && !this.disposed) this.publish({ status: 'error', user: retain ? this.state.user : null, error: error as ApiError }); }
  }
  async login(email: string, password: string): Promise<void> {
    if (this.busy) throw new ApiError(0, 'auth_busy');
    this.busy = true; const epoch = ++this.epoch;
    try { const data = await this.api.login(email, password); if (epoch !== this.epoch || this.disposed) throw new ApiError(0, 'stale_response'); this.api.client.invalidate(); this.install(data); this.broadcast('changed'); }
    finally { this.finish(); }
  }
  async logout(): Promise<void> {
    if (this.busy) throw new ApiError(0, 'auth_busy');
    this.busy = true; this.pendingLogout = true; const epoch = ++this.epoch; this.api.client.invalidate(); this.publish({ status: 'checking', user: null, error: null });
    try {
      try { const data = await this.api.session(); if (epoch !== this.epoch || this.disposed) return; this.api.client.setCsrf(data.csrfToken); } catch (e) { if (!(e instanceof ApiError) || e.status !== 401) throw e; }
      if (epoch !== this.epoch || this.disposed) return;
      await this.api.logout(); if (epoch !== this.epoch || this.disposed) return;
      this.api.client.invalidate(); this.pendingLogout = false; this.broadcast('logout');
      const data = await this.api.session(); if (epoch === this.epoch && !this.disposed) this.install(data);
    } catch (error) { if (epoch === this.epoch && !this.disposed) this.publish({ status: 'error', user: null, error: error as ApiError }); }
    finally { this.finish(); }
  }
  retry(): Promise<void> { return this.pendingLogout ? this.logout() : this.check(this.state.status === 'error' && this.state.user !== null); }
  externalChange(): void { ++this.epoch; this.api.client.invalidate(); this.publish({ status: 'checking', user: null, error: null }); if (this.busy) this.refreshAfterBusy = true; else void this.check(); }
  async reauth(password: string): Promise<void> {
    if (this.busy) throw new ApiError(0, 'auth_busy');
    this.busy = true; const epoch = ++this.epoch;
    try { const data = await this.api.reauth(password); if (epoch !== this.epoch || this.disposed) throw new ApiError(0, 'stale_response'); this.api.client.invalidate(); this.api.client.setCsrf(data.csrfToken); this.broadcast('changed'); }
    finally { this.finish(); }
  }
  async changePassword(currentPassword: string, newPassword: string): Promise<void> {
    if (this.busy) throw new ApiError(0, 'auth_busy');
    this.busy = true;
    const epoch = ++this.epoch;
    let changed = false;
    let uncertain = false;
    try {
      const result = await this.api.changePassword(currentPassword, newPassword);
      if (epoch !== this.epoch || this.disposed) throw new ApiError(0, 'stale_response');
      if (!result.changed) throw new ApiError(0, 'invalid_response');
      changed = true;
      this.broadcast('logout');
    } catch (error) {
      // A lost response might already have revoked every session.
      uncertain = error instanceof ApiError && (!error.status || error.status >= 500);
      throw error;
    } finally {
      if (changed && epoch === this.epoch && !this.disposed) {
        this.api.client.invalidate();
        this.publish({ status: 'checking', user: null, error: null });
        this.refreshAfterBusy = true;
      }
      this.finish();
      if (uncertain && epoch === this.epoch && !this.disposed) void this.check(true);
    }
  }
  async deleteAccount(password: string, accepted: () => void): Promise<void> {
    if (this.busy) throw new ApiError(0, 'auth_busy');
    this.busy = true;
    const epoch = ++this.epoch;
    let rotated = false;
    let deleted = false;
    let submitting = false;
    try {
      const { csrfToken, proof } = await this.api.reauthForDeletion(password);
      if (epoch !== this.epoch || this.disposed) throw new ApiError(0, 'stale_response');
      rotated = true;
      this.api.client.invalidate();
      this.api.client.setCsrf(csrfToken);
      if (typeof proof !== 'string' || !proof) throw new ApiError(0, 'invalid_response');
      submitting = true;
      const result = await this.api.deleteAccount(proof);
      if (!result.accepted) throw new ApiError(0, 'invalid_response');
      deleted = true;
      if (!this.disposed) accepted();
      this.broadcast('logout');
    } catch (error) {
      if (submitting && error instanceof ApiError && (!error.status || error.status >= 500)) this.refreshAfterBusy = true;
      throw error;
    } finally {
      if (rotated && !deleted) this.broadcast('changed');
      if (deleted && !this.disposed) {
        this.api.client.invalidate();
        this.publish({ status: 'checking', user: null, error: null });
        this.refreshAfterBusy = true;
      }
      this.finish();
    }
  }
  dispose(): void { this.disposed = true; ++this.epoch; this.api.client.invalidate(); this.api.client.onUnauthorized = null; this.listeners.clear(); }
}

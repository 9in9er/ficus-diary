import { useEffect, useRef, useState } from 'react';
import { AuthContext } from '../contexts/AuthContext';
import { SqlApiClient, SqlAuthApi } from '../api/client';
import { SqlSession } from '../api/session';

export default function SqlAuthProvider({ children }) {
  const [state, setState] = useState({ status: 'checking', user: null, error: null });
  const [deletionAccepted, setDeletionAccepted] = useState(false);
  const ref = useRef(null);
  useEffect(() => {
    let channel;
    try { channel = new BroadcastChannel('ficus-sql-session'); } catch { /* focus check below */ }
    const eventKey = 'ficus-sql-session-change';
    const session = new SqlSession(new SqlAuthApi(new SqlApiClient()), type => {
      if (channel) channel.postMessage({ type });
      else try { localStorage.setItem(eventKey, String(Date.now())); localStorage.removeItem(eventKey); } catch { /* focus check below */ }
    });
    ref.current = session;
    const unsubscribe = session.subscribe(setState);
    if (channel) channel.onmessage = event => { if (['logout', 'changed'].includes(event.data?.type)) session.externalChange(); };
    const storage = event => { if (event.key === eventKey && event.newValue) session.externalChange(); };
    const focus = () => { void session.check(true, true); };
    const online = () => { void session.check(true); };
    window.addEventListener('focus', focus);
    window.addEventListener('online', online);
    window.addEventListener('storage', storage);
    void session.check();
    return () => { unsubscribe(); session.dispose(); channel?.close(); window.removeEventListener('focus', focus); window.removeEventListener('online', online); window.removeEventListener('storage', storage); ref.current = null; };
  }, []);
  const value = { user: state.user, verified: state.verified, authLoading: state.status === 'checking', authError: state.error,
    retainGuardState: true,
    apiClient: ref.current?.api.client,
    retrySession: () => ref.current?.retry(), login: (email, password) => { setDeletionAccepted(false); return ref.current.login(email, password); },
    logout: () => ref.current.logout(), reauth: password => ref.current.reauth(password),
    authAction: (route, body) => ref.current.api.post(route, body),
    changeEmail: email => ref.current.api.changeEmail(email),
    changePassword: (current, next) => ref.current.changePassword(current, next),
    accountDeletionEnabled: state.accountDeletionEnabled,
    deletionAccepted,
    deleteAccount: password => ref.current.deleteAccount(password, () => setDeletionAccepted(true)),
  };
  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}

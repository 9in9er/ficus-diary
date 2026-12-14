import { useEffect, useRef, useState } from 'react';
import { BrowserRouter, Navigate, Route, Routes, Link, Outlet } from 'react-router-dom';
import { AuthProvider } from '../contexts/AuthContext';
import { useAuth } from '../hooks/useAuth';
import AuthGuard from '../components/AuthGuard';
import Header from '../components/Header';
import { assertLocalOrigin } from '../api/client';
import { takeAction } from './action';
import '../styles/AuthScreen.scss';
import '../styles/Base.scss';
import '../styles/App.scss';

export function errorText(error) {
  if (error?.status === 429) return `Слишком много попыток. Повторите позже${error.retryAfter !== null ? ` (через ${error.retryAfter} сек.)` : ''}.`;
  const messages = {
    invalid_credentials: 'Не удалось войти. Проверьте данные и доступность аккаунта.',
    invalid_token: 'Ссылка недействительна, использована или срок её действия истёк.',
    invalid_grant: 'Данные активации недействительны или срок их действия истёк.',
    csrf_failed: 'Сессия изменилась. Повторите проверку соединения.',
    csrf_not_ready: 'Дождитесь проверки сессии.',
    request_timeout: 'Сервер не ответил вовремя. Повторите попытку.',
    request_aborted: 'Запрос отменён.', stale_response: 'Сессия изменилась. Повторите действие.',
    auth_busy: 'Дождитесь завершения предыдущего действия.',
  };
  return messages[error?.code] || ({ 403: 'Действие недоступно. Проверьте сессию.', 409: 'Данные изменились. Обновите страницу.', 422: 'Проверьте введённые данные.', 503: 'Сервис временно недоступен. Повторите позже.' })[error?.status] || 'Не удалось выполнить запрос. Проверьте соединение и повторите попытку.';
}
const modeFor = { invitation: 'register', verify_email: 'verify', reset_password: 'reset', email_change: 'email-change', activation_email: 'activate-finish', invalid: 'invalid' };
const titles = { login: 'Вход в аккаунт', register: 'Регистрация по приглашению', forgot: 'Восстановление пароля', reset: 'Новый пароль', verify: 'Подтверждение email', 'email-change': 'Подтверждение нового email', activate: 'Активация аккаунта', 'activate-finish': 'Завершение активации', invalid: 'Ссылка недействительна' };

export function SqlAuthScreen({ initialAction = null, consumeAction }) {
  const auth = useAuth();
  const proof = useRef('');
  const [mode, setMode] = useState(() => {
    const action = consumeAction ? consumeAction() || { purpose: 'invalid' } : initialAction;
    proof.current = action?.token || '';
    return modeFor[action?.purpose] || 'login';
  });
  const [fields, setFields] = useState({ email: '', password: '', grant: '' });
  const [busy, setBusy] = useState(false), [feedback, setFeedback] = useState(''), [error, setError] = useState('');
  const locked = useRef(false), generation = useRef(0);
  const account = auth.user?.id || null, previousAccount = useRef(account);
  useEffect(() => {
    if (previousAccount.current === account) return;
    previousAccount.current = account; generation.current++; proof.current = '';
    setFields({ email: '', password: '', grant: '' }); setFeedback('');
    setError('Сессия изменилась. Для действия по ссылке откройте её заново.');
  }, [account]);
  // Component unmount suppresses stale account feedback, and discards proofs.
  const mounted = useRef(true);
  // Cleanup is intentionally independent from the form's current fields.
  useEffect(() => {
    mounted.current = true;
    const expiry = setTimeout(() => { proof.current = ''; }, 15 * 60 * 1000);
    return () => { clearTimeout(expiry); mounted.current = false; proof.current = ''; };
  }, []);
  const changeMode = next => { generation.current++; proof.current = ''; setFields({ email: '', password: '', grant: '' }); setFeedback(''); setError(''); setMode(next); };
  async function submit(event) {
    event.preventDefault(); if (locked.current) return;
    locked.current = true; setBusy(true); setError(''); setFeedback(''); const current = generation.current;
    try {
      const { email, password, grant } = fields;
      if (mode === 'login') await auth.login(email, password);
      else if (mode === 'register') await auth.authAction('register', { invitationToken: proof.current, email, password });
      else if (mode === 'forgot') await auth.authAction('password/forgot', { email });
      else if (mode === 'activate') await auth.authAction('activation/start', { grant, email });
      else if (mode === 'reset') await auth.authAction('password/reset', { token: proof.current, newPassword: password });
      else if (mode === 'verify') await auth.authAction('email/verify', { token: proof.current });
      else if (mode === 'email-change') await auth.authAction('email-change/confirm', { token: proof.current });
      else if (mode === 'activate-finish') await auth.authAction('activation/finish', { grant, emailToken: proof.current, newPassword: password });
      if (!mounted.current || current !== generation.current) return;
      proof.current = '';
      setFields({ email: '', password: '', grant: '' });
      if (['register', 'forgot', 'activate'].includes(mode)) setFeedback('Если данные подходят, письмо с дальнейшими инструкциями будет подготовлено.');
      else if (mode !== 'login') { proof.current = ''; setFeedback('Готово. Теперь можно войти в аккаунт.'); if (['reset', 'email-change'].includes(mode)) await auth.retrySession(); }
    } catch (failure) { if (mounted.current && current === generation.current) setError(errorText(failure)); }
    finally { locked.current = false; if (mounted.current) { setBusy(false); setFields(value => ({ ...value, password: '', grant: '' })); } }
  }
  if (auth.authLoading) return <p role='status'>Проверяем сессию…</p>;
  if (auth.authError) return <div role='alert'>Не удалось проверить сессию. <button onClick={auth.retrySession}>Повторить проверку</button></div>;
  if (auth.user && mode === 'login') return <Navigate to='/' replace />;
  const email = ['login', 'register', 'forgot', 'activate'].includes(mode);
  const password = ['login', 'register', 'reset', 'activate-finish'].includes(mode);
  const grant = ['activate', 'activate-finish'].includes(mode);
  return <div className='mainBlock'><Header showCount={false} /><div className='authScreen'>
    <form className='authForm' onSubmit={submit} aria-busy={busy}>
      <h1 className='appTitle'>{titles[mode]}</h1>
      {email && <label className='authField'>Email<input className='inputLogin' name='email' type='email' autoComplete='username' required disabled={busy} value={fields.email} onChange={e => setFields({ ...fields, email: e.target.value })} /></label>}
      {password && <label className='authField'>Пароль<input className='inputPass' name='password' type='password' autoComplete={mode === 'login' ? 'current-password' : 'new-password'} minLength={mode === 'login' ? undefined : 12} required disabled={busy} value={fields.password} onChange={e => setFields({ ...fields, password: e.target.value })} /></label>}
      {grant && <label className='authField'>Код активации<input className='inputPass' name='grant' type='password' autoComplete='off' required disabled={busy} value={fields.grant} onChange={e => setFields({ ...fields, grant: e.target.value })} /></label>}
      {password && mode !== 'login' && <small>Не менее 12 символов.</small>}
      {mode === 'invalid' ? <p>Откройте полную ссылку из письма или запросите новую.</p> : <button className='btn btnSubmit' disabled={busy || !!feedback} type='submit'>{busy ? 'Выполняем…' : mode === 'login' ? 'Войти' : 'Продолжить'}</button>}
      {error && <div className='authError' role='alert'>{error} <button type='button' disabled={busy} onClick={auth.retrySession}>Обновить сессию</button></div>}
      {feedback && <p role='status'>{feedback}</p>}
      <div className='authToggle'><button className='btn btnToggle' type='button' disabled={busy} onClick={() => changeMode('login')}>Вход</button><button className='btn btnToggle' type='button' disabled={busy} onClick={() => changeMode('forgot')}>Забыли пароль?</button><button className='btn btnToggle' type='button' disabled={busy} onClick={() => changeMode('activate')}>Активация</button></div>
      <small>Регистрация доступна только по приглашению.</small>
    </form></div></div>;
}
function LocalAccount() {
  const { user, logout, reauth } = useAuth();
  const [password, setPassword] = useState(''), [message, setMessage] = useState(''), [busy, setBusy] = useState(false);
  return <div className='mainBlock'><Header showCount={false} /><p>Локальный SQL-режим: {user.email}</p>
    <p>Фотографии и расширенная статистика будут подключены на следующих этапах.</p>
    <form onSubmit={async e => { e.preventDefault(); if (busy) return; setBusy(true); try { await reauth(password); setMessage('Личность подтверждена.'); } catch (error) { setMessage(errorText(error)); } finally { setPassword(''); setBusy(false); } }}><label>Подтвердите пароль<input type='password' autoComplete='current-password' required value={password} disabled={busy} onChange={e => setPassword(e.target.value)} /></label><button disabled={busy}>Подтвердить</button></form><p role='status'>{message}</p>
    <button disabled={busy} onClick={() => { void logout(); }}>Выйти</button> <Link to='/'>На главную</Link></div>;
}
export default function SqlApp() {
  assertLocalOrigin(window.location.origin);
  const SqlPlantsPage = require('./SqlPlantsPage').default;
  const SqlPlantDomain = require('./SqlPlantsPage').SqlPlantDomain;
  const SqlCarePage = require('./SqlCarePage').default;
  return <BrowserRouter><AuthProvider><Routes>
    <Route path='/login' element={<SqlAuthScreen />} />
    <Route path='/auth/action' element={<SqlAuthScreen consumeAction={takeAction} />} />
    <Route path='/' element={<Navigate to='/plants' replace />} />
    <Route element={<AuthGuard><SqlPlantDomain><Outlet /></SqlPlantDomain></AuthGuard>}>
      <Route path='/plants' element={<SqlPlantsPage />} />
      <Route path='/wishlist' element={<SqlPlantsPage isWishlist />} />
      <Route path='/care' element={<SqlCarePage />} />
    </Route>
    <Route path='*' element={<AuthGuard><LocalAccount /></AuthGuard>} />
  </Routes></AuthProvider></BrowserRouter>;
}

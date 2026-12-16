import { useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { useAuth } from '../hooks/useAuth';
import { PlantApi, PlantStore } from '../api/plants';
import Header from '../components/Header';
import Footer from '../components/Footer';
import { errorText } from './SqlApp';
import '../styles/AccountPage.scss';

const messages = {
  reauth_required: 'Для продолжения подтвердите текущий пароль.',
  invalid_password: 'Введите новый пароль длиной от 12 символов.',
  invalid_email: 'Проверьте адрес электронной почты.',
  invalid_timezone: 'Укажите часовой пояс в формате Europe/Moscow.',
  pending_mutation: 'Результат сохранения неизвестен. Повторите с прежними данными или перечитайте настройки.',
  revision_conflict: 'Настройки изменились в другой вкладке. Перечитайте их перед сохранением.',
};

export default function SqlAccountPage() {
  const auth = useAuth();
  return <Account key={auth.user.id} auth={auth} />;
}

function Account({ auth }) {
  const { user, apiClient } = auth;
  const [store] = useState(() => new PlantStore(new PlantApi(apiClient), 'collection', false));
  const [settings, setSettings] = useState(null);
  const [timezone, setTimezone] = useState(null);
  const [email, setEmail] = useState('');
  const [busy, setBusy] = useState(false);
  const [feedback, setFeedback] = useState(null);
  const lock = useRef(false);
  const alive = useRef(false);
  useEffect(() => {
    alive.current = true;
    const unsubscribe = store.subscribe(state => setSettings(state.settings));
    void store.refreshSettings().catch(error => { if (alive.current) setFeedback({ error }); });
    return () => { alive.current = false; unsubscribe(); store.dispose(); };
  }, [store]);

  async function run(section, operation, message) {
    if (lock.current) return;
    lock.current = true;
    setBusy(true);
    setFeedback(null);
    try {
      await operation();
      if (alive.current && message) setFeedback({ section, message });
    } catch (error) {
      if (alive.current) setFeedback({ section, error });
    } finally {
      lock.current = false;
      if (alive.current) setBusy(false);
    }
  }

  function submitCredentials(event, section) {
    event.preventDefault();
    if (lock.current) return;
    const form = event.currentTarget;
    const { currentPassword, newPassword, confirmPassword, newEmail } = Object.fromEntries(new FormData(form));
    if (section === 'password' && newPassword !== confirmPassword) {
      setFeedback({ section, message: 'Новые пароли не совпадают.', invalid: true });
      form.elements.confirmPassword.value = '';
      return;
    }
    form.reset();
    void run(section, async () => {
      try {
        await auth.reauth(currentPassword);
        if (!alive.current) return;
        if (section === 'password') await auth.changePassword(currentPassword, newPassword);
        else { await auth.changeEmail(newEmail); if (alive.current) setEmail(''); }
      } finally {
        if (alive.current) void store.refreshSettings().catch(() => {});
      }
    }, section === 'email' ? 'Запрос принят. Подтвердите новый адрес по ссылке из письма.' : null);
  }

  const status = section => {
    if (!feedback || (feedback.section ?? 'settings') !== section) return null;
    if (feedback.error || feedback.invalid) return <p role='alert'>{feedback.message || messages[feedback.error.code] || errorText(feedback.error)}</p>;
    return <p role='status'>{feedback.message}</p>;
  };

  return <><div className='mainBlock accountPage'>
    <div className='pageHeader'><Header showCount={false} /><button className='btn btnCancel' disabled={busy}
      onClick={() => void run('account', auth.logout)}>Выйти</button></div>
    <Link className='accountBackLink' to='/plants'>← К растениям</Link>
    <main className='accountPanel'>
      <h1>Личный кабинет</h1>
      <p className='accountEmail'>{user.email}</p>
      <p>{user.emailVerified ? 'Почта подтверждена' : 'Почта не подтверждена'}</p>
      {!user.emailVerified && <button className='btn btnToggle' disabled={busy}
        onClick={() => void run('account', () => auth.authAction('email/resend', { email: user.email }), 'Запрос на подтверждение принят.')}>Отправить подтверждение ещё раз</button>}
      {status('account')}
      <form className='passwordForm' aria-labelledby='sql-email-title' aria-busy={busy} onSubmit={event => submitCredentials(event, 'email')}>
        <h2 id='sql-email-title'>Смена почты</h2>
        <div className='passwordField'><label htmlFor='sql-new-email'>Новая почта</label><input id='sql-new-email' name='newEmail' type='email' autoComplete='email' value={email} onChange={event => setEmail(event.target.value)} required disabled={busy} /></div>
        <div className='passwordField'><label htmlFor='sql-email-password'>Текущий пароль для смены почты</label><input id='sql-email-password' name='currentPassword' type='password' autoComplete='current-password' required disabled={busy} /></div>
        {status('email')}
        <button className='btn btnSubmit' disabled={busy}>Запросить смену почты</button>
      </form>
      <form className='passwordForm' aria-labelledby='sql-password-title' aria-busy={busy} onSubmit={event => submitCredentials(event, 'password')}>
        <h2 id='sql-password-title'>Смена пароля</h2>
        <p className='passwordHint'>После смены пароля войдите заново.</p>
        <div className='passwordField'><label htmlFor='sql-current-password'>Текущий пароль</label><input id='sql-current-password' name='currentPassword' type='password' autoComplete='current-password' required disabled={busy} /></div>
        <div className='passwordField'><label htmlFor='sql-new-password'>Новый пароль</label><input id='sql-new-password' name='newPassword' type='password' autoComplete='new-password' minLength={12} required disabled={busy} /></div>
        <div className='passwordField'><label htmlFor='sql-confirm-password'>Повторите новый пароль</label><input id='sql-confirm-password' name='confirmPassword' type='password' autoComplete='new-password' minLength={12} required disabled={busy} /></div>
        {status('password')}
        <button className='btn btnSubmit' disabled={busy}>Сменить пароль</button>
      </form>
      <form className='passwordForm' aria-labelledby='sql-settings-title' onSubmit={event => {
        event.preventDefault();
        void run('settings', async () => { await store.timezone((timezone ?? settings.timezone).trim()); setTimezone(null); }, 'Часовой пояс сохранён.');
      }}>
        <h2 id='sql-settings-title'>Настройки</h2>
        {settings && <div className='passwordField'><label htmlFor='sql-account-timezone'>Часовой пояс</label>
          <input id='sql-account-timezone' value={timezone ?? settings.timezone} placeholder='Europe/Moscow' required disabled={busy} onChange={event => setTimezone(event.target.value)} />
        </div>}
        {status('settings')}
        <div className='modalButtons'>
          <button className='btn btnSubmit' disabled={busy || !settings || !timezone?.trim() || timezone.trim() === settings.timezone}>Сохранить часовой пояс</button>
          <button className='btn btnToggle' type='button' disabled={busy} onClick={() => void run('settings', async () => { await store.refreshSettings(); setTimezone(null); })}>Перечитать настройки</button>
        </div>
      </form>
    </main>
  </div><Footer /></>;
}

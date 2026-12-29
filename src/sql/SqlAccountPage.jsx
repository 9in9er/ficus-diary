import { useEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { useAuth } from '../hooks/useAuth';
import { PlantApi, PlantStore } from '../api/plants';
import { DocumentLinks } from './LegalDocuments';
import Header from '../components/Header';
import Footer from '../components/Footer';
import ModalDialog from '../components/ModalDialog';
import { errorText } from './SqlApp';
import '../styles/AccountPage.scss';

const messages = {
  export_busy: 'Сейчас уже готовится выгрузка. Повторите попытку чуть позже.',
  export_too_large: 'Выгрузка превышает допустимый размер. Попробуйте скачать данные без фотографий.',
  export_timeout: 'Сервер не успел подготовить выгрузку. Повторите попытку.',
  export_storage_unavailable: 'Хранилище для выгрузки временно недоступно.',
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
  const [exporting, setExporting] = useState(false);
  const [confirmDeletion, setConfirmDeletion] = useState(false);
  const lock = useRef(false);
  const alive = useRef(false);
  const exportRequest = useRef(null);
  useEffect(() => {
    alive.current = true;
    const unsubscribe = store.subscribe(state => setSettings(state.settings));
    void store.refreshSettings().catch(error => { if (alive.current) setFeedback({ error }); });
    return () => { alive.current = false; exportRequest.current?.abort(); unsubscribe(); store.dispose(); };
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

  function download(format) {
    void run('export', async () => {
      const controller = new AbortController();
      exportRequest.current = controller;
      setExporting(true);
      try {
        const expectedType = format === 'zip' ? 'application/zip' : 'application/json';
        const file = await apiClient.request('/api/v1/account/export', {
          method: 'POST', body: { format }, response: 'blob', accept: expectedType, timeoutMs: 120000, signal: controller.signal,
        });
        if (!alive.current) return;
        if (!file.size || file.type.split(';')[0] !== expectedType) throw new Error('Invalid export');
        const url = URL.createObjectURL(file);
        const link = document.createElement('a');
        try {
          link.href = url;
          link.download = `ficus-data.${format}`;
          document.body.append(link);
          link.click();
        } finally {
          link.remove();
          setTimeout(() => URL.revokeObjectURL(url), 30000);
        }
      } finally {
        exportRequest.current = null;
        if (alive.current) setExporting(false);
      }
    }, 'Файл передан браузеру для скачивания.');
  }

  const status = section => {
    if (!feedback || (feedback.section ?? 'settings') !== section) return null;
    if (section === 'deletion' && feedback.error?.code === 'invalid_credentials') return <p role='alert'>Проверьте текущий пароль и попробуйте ещё раз.</p>;
    if (feedback.error || feedback.invalid) return <p role='alert'>{feedback.message || messages[feedback.error.code] || errorText(feedback.error)}</p>;
    return <p role='status'>{feedback.message}</p>;
  };

  return <><div className='mainBlock accountPage'>
    <div className='pageHeader'><Header showCount={false} /><button className='btn btnCancel' disabled={busy}
      onClick={() => void run('account', auth.logout)}>Выйти</button></div>
    <Link className='accountBackLink' to='/plants'>← К растениям</Link>
    <main className='accountPanel'>
      <h1>Личный кабинет</h1>
      <DocumentLinks />
      {user.role === 'admin' && <Link className='accountBackLink' to='/admin'>Управление бетой</Link>}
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
      <section className='passwordForm' aria-labelledby='sql-export-title' aria-busy={exporting}>
        <h2 id='sql-export-title'>Мои данные</h2>
        <div className='passwordActions'>
          <button type='button' className='btn btnSubmit' disabled={busy} onClick={() => download('json')}>Скачать данные</button>
          <button type='button' className='btn btnToggle' disabled={busy} onClick={() => download('zip')}>Скачать данные с фотографиями</button>
        </div>
        {exporting ? <p role='status'>Готовим выгрузку…</p> : status('export')}
      </section>
      {auth.accountDeletionEnabled && <section className='passwordForm' aria-labelledby='sql-delete-title'>
        <h2 id='sql-delete-title'>Удаление аккаунта</h2>
        <button type='button' className='btn btnCancel' disabled={busy} onClick={() => {
          setFeedback(null);
          setConfirmDeletion(true);
        }}>Удалить аккаунт</button>
      </section>}
    </main>
    {confirmDeletion && <ModalDialog labelledBy='sql-delete-dialog-title' describedBy='sql-delete-description'
      isBusy={busy} onClose={() => setConfirmDeletion(false)}>
      <form className='passwordForm' aria-busy={busy} onSubmit={event => {
        event.preventDefault();
        if (lock.current) return;
        const form = event.currentTarget;
        const { password } = Object.fromEntries(new FormData(form));
        form.reset();
        void run('deletion', () => auth.deleteAccount(password));
      }}>
        <h2 id='sql-delete-dialog-title'>Удалить аккаунт?</h2>
        <p id='sql-delete-description'>Будут удалены растения, вишлист, обе корзины, продажи, заметки, история ухода, черновики, фотографии и настройки. После подтверждения отменить удаление нельзя.</p>
        <p>Перед удалением можно скачать копию в разделе «Мои данные».</p>
        <div className='passwordField'>
          <label htmlFor='sql-delete-password'>Текущий пароль для удаления аккаунта</label>
          <input id='sql-delete-password' type='password' name='password' autoComplete='current-password' required disabled={busy} />
        </div>
        {status('deletion')}
        <div className='modalButtons'>
          <button type='button' className='btn btnToggle' disabled={busy} onClick={() => setConfirmDeletion(false)}>Отмена</button>
          <button type='submit' className='btn btnCancel' disabled={busy}>Подтвердить удаление</button>
        </div>
      </form>
    </ModalDialog>}
  </div><Footer /></>;
}

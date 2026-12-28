import { useEffect, useState } from 'react';
import { Link, Navigate } from 'react-router-dom';
import { useAuth } from '../hooks/useAuth';
import Header from '../components/Header';
import '../styles/AccountPage.scss';
import '../styles/SqlAdminPage.scss';

const path = '/api/v1/admin';
const statuses = {
  pending: 'Действует', expired: 'Истекло', consumed: 'Использовано', revoked: 'Отозвано',
  active: 'Активен', blocked: 'Заблокирован', pending_activation: 'Ожидает активации', deleting: 'Удаляется',
};
const quotas = [
  ['plant-limit', 'Растений', 'plant_limit'],
  ['upload-hourly', 'Загрузок в час', 'upload_hourly'],
  ['upload-daily', 'Загрузок в сутки', 'upload_daily'],
  ['parallel-uploads', 'Одновременно', 'parallel_uploads'],
];
const date = value => new Date(value).toLocaleString('ru-RU', { dateStyle: 'short', timeStyle: 'short' });
const fields = event => Object.fromEntries(new FormData(event.currentTarget));

export default function SqlAdminPage() {
  const { user, apiClient } = useAuth();
  if (user?.role !== 'admin') return <Navigate to='/account' replace />;
  return <Dashboard key={user.id} client={apiClient} owner={user.id} />;
}

function InvitationLink({ link, close }) {
  const [feedback, setFeedback] = useState('');
  useEffect(() => {
    const hide = () => { if (document.hidden) close(); };
    document.addEventListener('visibilitychange', hide);
    window.addEventListener('pagehide', close);
    return () => {
      document.removeEventListener('visibilitychange', hide);
      window.removeEventListener('pagehide', close);
    };
  }, [close]);
  async function copy() {
    try {
      await navigator.clipboard.writeText(link);
      setFeedback('Скопировано');
    } catch { setFeedback('Выделите ссылку и скопируйте вручную.'); }
  }
  return <div className='betaLink' role='status'>
    <strong>Ссылка доступна только сейчас</strong>
    <input aria-label='Одноразовая ссылка' readOnly autoComplete='off' value={link} onFocus={e => e.target.select()} />
    <button className='btn btnSubmit' onClick={copy}>Скопировать</button>
    <button className='btn btnCancel' onClick={close}>Скрыть</button> {feedback}
  </div>;
}

function Member({ user, self, submit, usage }) {
  const [editing, setEditing] = useState(false);
  const blocked = user.status === 'blocked';
  const id = user.id;
  return <article>
    <h3>{user.email || id}</h3>
    <p>{user.role === 'admin' && 'Администратор · '}{statuses[user.status]} · {user.verified ? 'Почта подтверждена' : 'Почта не подтверждена'}</p>
    <p>Регистрация {date(user.created_at)}</p>
    <p>Растений {user.plants} · Квота {user.used} из {user.plant_limit}</p>
    <p>Загрузок за час / сутки / одновременно — {user.upload_hourly} / {user.upload_daily} / {user.parallel_uploads}</p>
    {usage && <p>Фото — {(usage.bytes / 1048576).toLocaleString('ru-RU', { maximumFractionDigits: 2 })} МБ
      {usage.missing > 0 && ' · Недоступных файлов ' + usage.missing}</p>}
    {user.status !== 'deleting' && <>
      <div className='betaRow'>
        <button type='button' onClick={() => submit({ action: 'usage', id })}>Объём фото</button>
        <button type='button' aria-expanded={editing} onClick={() => setEditing(!editing)}>Квоты</button>
        {!self && <>
          <button type='button' onClick={() => submit({ action: 'sessions', id }, 'Завершить все сеансы ' + user.email + '?')}>Завершить сеансы</button>
          <button type='button' onClick={() => submit({ action: blocked ? 'unblock' : 'block', id },
            (blocked ? 'Разблокировать ' : 'Заблокировать ') + user.email + '?')}>{blocked ? 'Разблокировать' : 'Заблокировать'}</button>
        </>}
      </div>
      {editing && <form onSubmit={async e => {
        e.preventDefault();
        if (await submit({ action: 'quotas', id, ...fields(e) })) setEditing(false);
      }}>
        {quotas.map(([name, label, key]) => <label key={name}>{label}
          <input type='number' name={name} defaultValue={user[key]} min='1' max={name === 'plant-limit' ? 1000000 : 4294967295} />
        </label>)}
        <p>Очистите поле, чтобы вернуть стандартный лимит.</p>
        <button className='btn btnSubmit'>Сохранить квоты</button>
      </form>}
    </>}
  </article>;
}

function Dashboard({ client, owner }) {
  const [data, setData] = useState(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [hours, setHours] = useState('24');
  const [link, setLink] = useState('');
  const [usage, setUsage] = useState({});
  const [section, setSection] = useState('invitations');
  const [search, setSearch] = useState('');

  useEffect(() => {
    const controller = new AbortController();
    client.request(path, { signal: controller.signal }).then(setData).catch(() => {
      if (!controller.signal.aborted) setError('Не удалось загрузить данные. Проверьте доступ и обновите страницу.');
    });
    return () => controller.abort();
  }, [client]);

  async function submit(body, confirmation) {
    if (busy || (confirmation && !window.confirm(confirmation))) return false;
    setError(''); setNotice(''); setLink(''); setBusy(true);
    try {
      const result = await client.request(path, { method: 'POST', body });
      if (body.action === 'usage') {
        setUsage(previous => ({ ...previous, [body.id]: result }));
      } else {
        if (result.link && !document.hidden) setLink(result.link);
        else setNotice('Изменения сохранены');
        try { setData(await client.request(path)); }
        catch { setError('Обновите страницу для проверки результата.'); }
      }
      return true;
    } catch (failure) {
      if ([401, 403].includes(failure.status)) setData(null);
      setError(({ 403: 'Проверьте права и войдите заново.', 409: 'Действие недоступно. Проверьте статус записи.',
        422: 'Проверьте адрес и значения лимитов.', 429: 'Слишком много запросов. Повторите позже.' })[failure.status]
        || 'Не удалось подтвердить результат. Обновите страницу.');
      return false;
    } finally { setBusy(false); }
  }

  const matches = item => item.email?.toLowerCase().includes(search.trim().toLowerCase());
  const invites = section === 'invitations';
  return <div className='mainBlock accountPage betaPage'>
    <div className='pageHeader'><Header showCount={false} /></div>
    <Link className='accountBackLink' to='/account'>← Личный кабинет</Link>
    <main className='accountPanel'>
      <h1>Управление бетой</h1>
      {error && <p role='alert'>{error}</p>}
      {!data && !error && <p>Загрузка…</p>}
      {data && <fieldset disabled={busy}>
        <p>Участников {data.size} из {data.limit} · Регистрация {data.open ? 'по приглашениям' : 'приостановлена'}</p>
        <details>
          <summary>Условия регистрации</summary>
          <form onSubmit={e => {
            e.preventDefault();
            submit({ action: 'registration', ...fields(e) }, 'Применить условия регистрации?');
          }}>
            <label>Регистрация<select name='state' defaultValue={data.open ? 'open' : 'closed'}>
              <option value='closed'>Приостановлена</option><option value='open'>Только по приглашениям</option>
            </select></label>
            <label>Лимит участников<input type='number' required name='limit' defaultValue={data.limit} min='1' max='10000' /></label>
            <button className='btn btnSubmit'>Применить</button>
          </form>
        </details>
        <div className='betaRow betaTabs'>
          {['invitations', 'users'].map(key => <button key={key} aria-pressed={section === key}
            onClick={() => { setSection(key); setLink(''); setSearch(''); setNotice(''); }}>
            {key === 'invitations' ? 'Приглашения' : 'Пользователи'}
          </button>)}
        </div>
        {invites && <form autoComplete='off' onSubmit={e => {
          e.preventDefault();
          submit({ action: 'invite', ...fields(e) });
        }}>
          <label>Email<input type='email' name='email' required maxLength='254' placeholder='name@example.com' /></label>
          <label>Срок ссылки<select name='hours' value={hours} onChange={e => setHours(e.target.value)}>
            <option value='1'>1 час</option><option value='24'>Сутки</option><option value='72'>3 дня</option><option value='168'>7 дней</option>
          </select></label>
          <button className='btn btnSubmit'>Создать ссылку</button>
        </form>}
        {link && <InvitationLink link={link} close={() => setLink('')} />}
        <div role='status'>{busy ? 'Выполняется…' : notice}</div>
        <input type='search' aria-label='Поиск по почте' placeholder='Поиск по почте' value={search} onChange={e => setSearch(e.target.value)} />
        {invites ? data.invitations.filter(matches).map(item => <article key={item.handle}>
          <h3>{item.email}</h3>
          <p>{item.reissued_at ? 'Перевыпущено' : statuses[item.status]} · Срок до {date(item.expires_at)}</p>
          <div className='betaRow'>
            {item.status === 'pending' && <button onClick={() => submit({ action: 'revoke', handle: item.handle }, 'Отозвать приглашение?')}>Отозвать</button>}
            {!item.reissued_at && item.status !== 'consumed' && <button onClick={() => submit({ action: 'reissue', handle: item.handle, hours },
              'Заменить ссылку для ' + item.email + '? Срок новой ссылки в часах — ' + hours)}>Перевыпустить</button>}
          </div>
        </article>) : data.users.filter(matches).map(user =>
          <Member key={user.id} self={owner === user.id} user={user} submit={submit} usage={usage[user.id]} />)}
        {!(invites ? data.invitations : data.users).some(matches) && <p>Список пуст</p>}
      </fieldset>}
    </main>
  </div>;
}

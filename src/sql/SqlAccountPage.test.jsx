import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { SqlApiClient } from '../api/client';
import { AuthContext } from '../contexts/AuthContext';
import SqlAccountPage from './SqlAccountPage';

jest.mock('../firebase', () => { throw Error('SQL account must not initialize Firebase'); });
jest.mock('firebase/auth', () => { throw Error('SQL account must not load Firebase auth'); });

beforeAll(() => Object.defineProperty(globalThis, 'crypto', { configurable: true, value: require('crypto').webcrypto }));

function setup(verified = true, accountDeletionEnabled = false) {
  let settings = { timezone: 'Europe/Moscow', preferences: {}, revision: 1 };
  const wire = jest.fn(async (_, options) => {
    if (options.method === 'PATCH') settings = { ...settings, ...JSON.parse(options.body), revision: settings.revision + 1 };
    return { ok: true, status: 200, json: async () => ({ data: settings }) };
  });
  const apiClient = new SqlApiClient(wire, 'https://localhost:3443');
  apiClient.setCsrf('a'.repeat(64));
  const auth = {
    user: { id: 'synthetic', email: 'account@example.invalid', emailVerified: verified }, apiClient,
    reauth: jest.fn().mockResolvedValue(undefined), changeEmail: jest.fn().mockResolvedValue(undefined),
    changePassword: jest.fn().mockResolvedValue(undefined), authAction: jest.fn().mockResolvedValue({}),
    logout: jest.fn().mockResolvedValue(undefined),
    accountDeletionEnabled, deleteAccount: jest.fn().mockResolvedValue(undefined),
  };
  render(<MemoryRouter><AuthContext.Provider value={auth}><SqlAccountPage /></AuthContext.Provider></MemoryRouter>);
  return { auth, wire };
}
test('account renders SQL identity, refreshes confirmation and never initializes Firebase', async () => {
  const { auth } = setup(false);
  expect(screen.getByText('account@example.invalid')).toBeInTheDocument();
  expect(screen.getByText('Почта не подтверждена')).toBeInTheDocument();
  fireEvent.click(screen.getByRole('button', { name: 'Отправить подтверждение ещё раз' }));
  expect(await screen.findByText('Запрос на подтверждение принят.')).toBeInTheDocument();
  expect(auth.authAction).toHaveBeenCalledWith('email/resend', { email: 'account@example.invalid' });
});

test('deletion asks for the password, explains export, and can be cancelled', async () => {
  const { auth } = setup(true, true);
  const show = jest.spyOn(HTMLDialogElement.prototype, 'showModal').mockImplementation(function () { this.setAttribute('open', ''); });
  const close = jest.spyOn(HTMLDialogElement.prototype, 'close').mockImplementation(function () { this.removeAttribute('open'); });
  try {
    const action = screen.getByRole('button', { name: 'Удалить аккаунт' });
    fireEvent.click(action);
    const dialog = screen.getByRole('dialog');
    expect(dialog).toHaveTextContent('Мои данные');
    expect(dialog).toHaveTextContent('отменить удаление нельзя');
    fireEvent.click(within(dialog).getByRole('button', { name: 'Отмена' }));
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    expect(auth.deleteAccount).not.toHaveBeenCalled();
    fireEvent.click(action);
    const password = screen.getByLabelText('Текущий пароль для удаления аккаунта');
    auth.deleteAccount.mockRejectedValueOnce({ code: 'invalid_credentials' });
    fireEvent.change(password, { target: { value: 'synthetic wrong password' } });
    fireEvent.click(screen.getByRole('button', { name: 'Подтвердить удаление' }));
    expect(password).toHaveValue('');
    expect(await screen.findByRole('alert')).toHaveTextContent('Проверьте текущий пароль');
    expect(auth.deleteAccount).toHaveBeenCalledTimes(1);
    expect(auth.deleteAccount).toHaveBeenCalledWith('synthetic wrong password');
  } finally {
    if (screen.queryByRole('dialog')) fireEvent.click(screen.getByRole('button', { name: 'Отмена' }));
    show.mockRestore();
    close.mockRestore();
  }
});

test('email request uses fresh reauth and leaves current address visible until email proof', async () => {
  const { auth } = setup();
  const form = screen.getByRole('form', { name: 'Смена почты' });
  fireEvent.change(within(form).getByLabelText('Новая почта'), { target: { value: 'new@example.invalid' } });
  const password = within(form).getByLabelText('Текущий пароль для смены почты');
  fireEvent.change(password, { target: { value: 'synthetic current' } });
  fireEvent.submit(form);
  expect(password).toHaveValue('');
  await screen.findByText(/Подтвердите новый адрес/);
  expect(auth.reauth).toHaveBeenCalledWith('synthetic current');
  expect(auth.changeEmail).toHaveBeenCalledWith('new@example.invalid');
  expect(auth.reauth.mock.invocationCallOrder[0]).toBeLessThan(auth.changeEmail.mock.invocationCallOrder[0]);
  expect(screen.getByText('account@example.invalid')).toBeInTheDocument();
});

test('password change checks confirmation and clears all secrets before awaiting requests', async () => {
  const { auth } = setup();
  const form = screen.getByRole('form', { name: 'Смена пароля' });
  for (const [label, value] of [['Текущий пароль', 'synthetic current'], ['Новый пароль', 'synthetic replacement'],
    ['Повторите новый пароль', 'mismatch']]) fireEvent.change(within(form).getByLabelText(label, { exact: true }), { target: { value } });
  fireEvent.submit(form);
  expect(await within(form).findByRole('alert')).toHaveTextContent('Новые пароли не совпадают');
  expect(auth.reauth).not.toHaveBeenCalled();
  fireEvent.change(within(form).getByLabelText('Повторите новый пароль'), { target: { value: 'synthetic replacement' } });
  fireEvent.submit(form);
  for (const input of form.querySelectorAll('input')) expect(input).toHaveValue('');
  await waitFor(() => expect(auth.changePassword).toHaveBeenCalledWith('synthetic current', 'synthetic replacement'));
});

test('timezone is persisted with the existing SQL settings revision and no collection load', async () => {
  const { wire } = setup();
  const timezone = await screen.findByLabelText('Часовой пояс');
  fireEvent.change(timezone, { target: { value: 'Europe/Paris' } });
  fireEvent.click(screen.getByRole('button', { name: 'Сохранить часовой пояс' }));
  await screen.findByText('Часовой пояс сохранён.');
  expect(wire.mock.calls.every(([url]) => url.endsWith('/api/v1/settings'))).toBe(true);
  expect(wire.mock.calls[1][1]).toMatchObject({ method: 'PATCH', headers: { 'If-Match': '1' }, body: '{"timezone":"Europe/Paris"}' });
  expect(timezone).toHaveValue('Europe/Paris');
});

test('data export sends the selected format once and downloads with a fixed filename', async () => {
  const { wire } = setup();
  await screen.findByLabelText('Часовой пояс');
  const region = screen.getByRole('region', { name: 'Мои данные' });
  let send;
  wire.mockImplementationOnce(() => new Promise(resolve => { send = resolve; }));
  const click = jest.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function () {
    expect(this.download).toBe('ficus-data.zip');
  });
  try {
    const zip = within(region).getByRole('button', { name: 'Скачать данные с фотографиями' });
    fireEvent.click(zip);
    fireEvent.click(zip);
    expect(within(region).getByRole('status')).toHaveTextContent('Готовим выгрузку');
    expect(within(region).getByRole('button', { name: 'Скачать данные', exact: true })).toBeDisabled();
    expect(wire.mock.calls.filter(([url]) => url.endsWith('/api/v1/account/export'))).toHaveLength(1);
    expect(wire.mock.calls.at(-1)[1]).toMatchObject({ method: 'POST', body: '{"format":"zip"}', headers: { Accept: 'application/zip', 'X-CSRF-Token': 'a'.repeat(64) } });
    send({ ok: true, blob: async () => new Blob(['synthetic'], { type: 'application/zip' }) });
    expect(await within(region).findByText('Файл передан браузеру для скачивания.')).toBeInTheDocument();
    expect(click).toHaveBeenCalledTimes(1);
    expect(zip).toBeEnabled();
  } finally { click.mockRestore(); }
});

test('data export shows a useful error and restores both controls', async () => {
  const { wire } = setup();
  await screen.findByLabelText('Часовой пояс');
  const region = screen.getByRole('region', { name: 'Мои данные' });
  wire.mockResolvedValueOnce({ ok: false, status: 503, headers: new Headers(), json: async () => ({ error: { code: 'export_storage_unavailable' } }) });
  const json = within(region).getByRole('button', { name: 'Скачать данные', exact: true });
  fireEvent.click(json);
  expect(await within(region).findByRole('alert')).toHaveTextContent('Хранилище для выгрузки временно недоступно.');
  expect(json).toBeEnabled();
  expect(wire.mock.calls.at(-1)[1].body).toBe('{"format":"json"}');
});

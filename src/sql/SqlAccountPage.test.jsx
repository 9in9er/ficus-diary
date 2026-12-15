import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { SqlApiClient } from '../api/client';
import { AuthContext } from '../contexts/AuthContext';
import SqlAccountPage from './SqlAccountPage';

jest.mock('../firebase', () => { throw Error('SQL account must not initialize Firebase'); });
jest.mock('firebase/auth', () => { throw Error('SQL account must not load Firebase auth'); });

beforeAll(() => Object.defineProperty(globalThis, 'crypto', { configurable: true, value: require('crypto').webcrypto }));

function setup(verified = true) {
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

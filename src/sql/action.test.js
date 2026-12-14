import { captureAction, takeAction } from './action';
test('bootstrap fragment is consumed and cleared before any resource element in HTML', () => {
  const fs = require('fs'), path = require('path');
  const html = fs.readFileSync(path.resolve('public/index.html'), 'utf8');
  expect(html.indexOf('history.replaceState')).toBeLessThan(html.indexOf('<link'));
  const fragment = '#purpose=verify_email&token=' + 'e'.repeat(64);
  const surface = { location: { pathname: '/auth/action', hash: fragment, search: '' }, history: { replaceState: jest.fn() } };
  const storage = jest.spyOn(Storage.prototype, 'setItem'), log = jest.spyOn(console, 'log');
  captureAction(surface); expect(takeAction().purpose).toBe('verify_email');
  expect(storage).not.toHaveBeenCalled(); expect(log).not.toHaveBeenCalled(); storage.mockRestore(); log.mockRestore();
});

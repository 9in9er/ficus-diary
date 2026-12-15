'use strict';
// Test-only HTTPS cookie jar. Browser application never reads the HttpOnly SID.
const fs = require('node:fs'), path = require('node:path'), https = require('node:https');
const { spawn, spawnSync } = require('node:child_process');
const { createGateway } = require('./sql-gateway.cjs');
const ts = require('typescript'), Module = require('node:module'), assert = require('node:assert/strict');
const compiled = new Map();
function loadTs(name) {
  if (compiled.has(name)) return compiled.get(name);
  const file = path.resolve('src/api/' + name + '.ts'), mod = new Module(file, module);
  mod.paths = module.paths;
  const normalRequire = mod.require.bind(mod); mod.require = value => /^\.\/(client|plants|photos|analytics)$/.test(value) ? loadTs(value.slice(2)) : normalRequire(value);
  mod._compile(ts.transpileModule(fs.readFileSync(file, 'utf8'), { compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2018 } }).outputText, file);
  compiled.set(name, mod.exports); return mod.exports;
}
const { SqlApiClient, SqlAuthApi } = loadTs('client');
const { SqlSession } = loadTs('session');
const directory = path.resolve(process.env.FICUS_LOCAL_PRIVATE_DIR || '');
const php = process.env.FICUS_LOCAL_PHP_BINARY;
if (!php || !directory.startsWith(path.resolve('.tools') + path.sep)) throw Error('Explicit local PHP and ignored private fixture directory required');
const args = ['-d', 'extension=pdo_mysql', 'php/dev/sql-local.php'];
function fixture(command) { const result = spawnSync(php, [...args, command], { env: process.env, encoding: 'utf8' }); assert.equal(result.status, 0, 'synthetic fixture CLI'); }
function proof(purpose, email) {
  fixture('outbox');
  const messages = fs.readdirSync(directory).filter(name => /^mail-.*\.json$/.test(name)).map(name => ({ name, time: fs.statSync(path.join(directory, name)).mtimeMs })).sort((a, b) => b.time - a.time);
  for (const { name } of messages) { const message = JSON.parse(fs.readFileSync(path.join(directory, name), 'utf8')); const match = message.text.match(new RegExp(`purpose=${purpose}&token=([a-f0-9]{64})`)); if (message.to === email && match) return match[1]; }
  throw Error('Synthetic outbox proof missing');
}
async function main() {
  const cert = fs.readFileSync(process.env.FICUS_LOCAL_TLS_CERT), key = fs.readFileSync(process.env.FICUS_LOCAL_TLS_KEY);
  const demoSmoke = process.env.FICUS_SQL_DEMO_SMOKE === '1';
  const photoSmoke = process.env.FICUS_SQL_PHOTO_SMOKE === '1';
  const analyticsSmoke = process.env.FICUS_SQL_ANALYTICS_SMOKE === '1';
  const phpLog = demoSmoke || photoSmoke || analyticsSmoke ? 'ignore' : fs.openSync(path.join(directory, 'http.log'), 'a');
  const runtime = JSON.parse(fs.readFileSync(path.join(directory, 'runtime.json'), 'utf8'));
  const startBackend = extra => spawn(php, ['-d', 'extension=pdo_mysql', '-S', '127.0.0.1:8086', 'php/dev/next-router.php'], { env: { ...process.env, ...runtime, FICUS_SMTP_SEND_ENABLED: '0', FICUS_PERMANENT_DELETE_ENABLED: '0', FICUS_PHOTO_STORAGE_ROOT: path.join(directory, 'photos'), ...extra }, stdio: ['ignore', phpLog, phpLog] });
  let backend = demoSmoke ? null : startBackend({});
  const gateway = demoSmoke ? null : createGateway({ key, cert, api: 'http://127.0.0.1:8086', frontend: process.env.FICUS_LOCAL_CRA, directory: process.env.FICUS_LOCAL_SQL_BUILD, port: 3443 });
  const agent = new https.Agent({ ca: cert }); let cookie = '', cookieVerified = false, checks = 0;
  async function wire(url, options = {}) {
    const body = options.body instanceof Blob ? Buffer.from(await options.body.arrayBuffer()) : options.body;
    return new Promise((resolve, reject) => {
      assert.equal(new URL(url).origin, 'https://localhost:3443');
      const request = https.request(url, { agent, method: options.method || 'GET', signal: options.signal, headers: { Origin: 'https://localhost:3443', ...(cookie ? { Cookie: cookie } : {}), ...options.headers, ...(body ? { 'Content-Length': Buffer.byteLength(body) } : {}) } }, response => {
        for (const value of response.headers['set-cookie'] || []) {
          assert.match(value, /^__Host-ficus_session=/); assert.match(value, /; Secure/i); assert.match(value, /; HttpOnly/i); assert.match(value, /; SameSite=Lax/i); assert.match(value, /; Path=\//i); assert.doesNotMatch(value, /; Domain=/i);
          cookie = value.split(';')[0]; cookieVerified = true;
        }
        const chunks = []; response.on('data', chunk => chunks.push(chunk)); response.on('end', () => { const raw = Buffer.concat(chunks), body = raw.toString(); resolve({ ok: response.statusCode < 400, status: response.statusCode, byteLength: raw.length, headers: { get: name => response.headers[name.toLowerCase()] ?? null }, json: async () => JSON.parse(body), text: async () => body, blob: async () => new Blob([raw], { type: response.headers['content-type'] }) }); });
      }); request.on('error', reject); request.end(body);
    });
  }
  async function restartBackend(extra = {}) {
    if (backend.exitCode === null && backend.signalCode === null) {
      const exited = new Promise(resolve => backend.once('exit', resolve));
      backend.kill();
      await exited;
    }
    backend = startBackend(extra);
    for (let i = 0; i < 50; i++) {
      if ((await wire('https://localhost:3443/api/v1/auth/session')).status === 200) return;
      await new Promise(resolve => setTimeout(resolve, 100));
    }
    throw Error('Synthetic statistics backend did not restart');
  }
  const check = (condition, label) => { assert.ok(condition, label); checks++; console.log('PASS ' + label); };
  try {
    if (gateway) await new Promise(resolve => gateway.listen(3443, '127.0.0.1', resolve));
    let ready = false; for (let i = 0; i < 50; i++) { const r = await wire('https://localhost:3443/api/v1/auth/session'); if (r.status === 200) { ready = true; break; } await new Promise(resolve => setTimeout(resolve, 100)); }
    check(ready, 'PHP gateway available through validated HTTPS');
    const html = await (await wire('https://localhost:3443/')).text(); check(html.includes('content="sql-local"'), 'gateway serves explicit React SQL build');
    const script = html.match(/src="([^"\s]+\/(?:main\.[^"\s]+|bundle)\.js)"/); check(!!script, 'React entry script present');
    const bundle = await (await wire(new URL(script[1], 'https://localhost:3443').href)).text(); check(!/firebaseapp\.com|firestore\.googleapis|mc\.yandex|initializeApp|identitytoolkit\.googleapis/.test(bundle), 'SQL bundle excludes Firebase and analytics');
    if (demoSmoke) {
      await require('./sql-demo-smoke.cjs')({ loadTs, wire, check, directory, php });
      console.log('PASS ' + checks + ' HTTPS demo assertions');
      return;
    }
    const client = new SqlApiClient(wire, 'https://localhost:3443'), api = new SqlAuthApi(client);
    const anonymous = await api.session(); client.setCsrf(anonymous.csrfToken); check(anonymous.user === null && cookieVerified, 'anonymous bootstrap and Secure HttpOnly cookie');
    const password = fs.readFileSync(path.join(directory, 'account.txt'), 'utf8');
    await assert.rejects(api.login('local@example.invalid', require('node:crypto').randomBytes(24).toString('hex')), error => error.status === 401 && error.code === 'invalid_credentials'); check(true, 'invalid credentials stay generic');
    const login = await api.login('local@example.invalid', password); client.setCsrf(login.csrfToken); check(login.user.email === 'local@example.invalid', 'frontend client login reaches MySQL identity');
    const coordinator = new SqlSession(api); let state; coordinator.subscribe(value => { state = value; }); await coordinator.check();
    check(state.status === 'authenticated' && state.user.id === login.user.id, 'React session coordinator accepts real SQL user DTO');
    check((await api.session()).user.id === login.user.id, 'refresh retains authenticated session');
    const csrfDenied = await wire('https://localhost:3443/api/v1/auth/logout', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: '{}' }); check(csrfDenied.status === 403, 'gateway preserves missing-CSRF rejection');
    const originDenied = await wire('https://localhost:3443/api/v1/auth/logout', { method: 'POST', headers: { Origin: 'https://foreign.invalid', 'Content-Type': 'application/json', 'X-CSRF-Token': login.csrfToken }, body: '{}' }); check(originDenied.status === 403, 'gateway preserves exact Origin rejection');
    const reauth = await api.reauth(password); client.setCsrf(reauth.csrfToken); check(reauth.reauthenticated, 'reauth rotation through HTTPS');
    if (process.env.FICUS_SQL_COLLECTION_SMOKE === '1') await require('./sql-collection-smoke.cjs')({ loadTs, client, wire, fixture, check });
    if (process.env.FICUS_SQL_LIFECYCLE_SMOKE === '1') await require('./sql-lifecycle-smoke.cjs')({ loadTs, client, wire, fixture, check });
    if (process.env.FICUS_SQL_CARE_SMOKE === '1') await require('./sql-care-smoke.cjs')({ loadTs, client, wire, fixture, check });
    if (photoSmoke) await require('./sql-photo-smoke.cjs')({ loadTs, wire, fixture, check, php });
    else if (analyticsSmoke) await require('./sql-analytics-smoke.cjs')({ loadTs, wire, check, restartBackend, fixture });
    else await coordinator.logout();
    const anon = await api.session(); client.setCsrf(anon.csrfToken); check(anon.user === null, 'logout clears protected identity');
    await api.post('password/forgot', { email: 'local@example.invalid' }); const reset = proof('reset_password', 'local@example.invalid'); const nextPassword = require('node:crypto').randomBytes(24).toString('hex');
    await api.post('password/reset', { token: reset, newPassword: nextPassword }); fs.writeFileSync(path.join(directory, 'account.txt'), nextPassword); check(true, 'password reset consumes isolated outbox proof without SMTP');
    await assert.rejects(api.post('password/reset', { token: reset, newPassword: nextPassword }), error => error.status === 422); check(true, 'used reset proof rejected');
    const fresh = await api.login('local@example.invalid', nextPassword); client.setCsrf(fresh.csrfToken); await api.logout(); const anon2 = await api.session(); client.setCsrf(anon2.csrfToken); check(fresh.user.id === login.user.id, 'new password login succeeds');
    const grant = fs.readFileSync(path.join(directory, 'activation.txt'), 'utf8').trim(); await api.post('activation/start', { grant, email: 'activated@example.invalid' });
    const emailToken = proof('activation_email', 'activated@example.invalid'), activatedPassword = require('node:crypto').randomBytes(24).toString('hex');
    await api.post('activation/finish', { grant, emailToken, newPassword: activatedPassword }); check(true, 'owner grant plus isolated email proof activates synthetic account');
    fixture('invite'); const invitationToken = proof('invitation', 'invited@example.invalid'), invitedPassword = require('node:crypto').randomBytes(24).toString('hex');
    await api.post('register', { invitationToken, email: 'invited@example.invalid', password: invitedPassword }); const verify = proof('verify_email', 'invited@example.invalid'); await api.post('email/verify', { token: verify });
    const registered = await api.login('invited@example.invalid', invitedPassword); client.setCsrf(registered.csrfToken); check(registered.user.emailVerified, 'invitation registration and verification through existing endpoints'); await api.logout();
    console.log(`PASS ${checks} HTTPS frontend-client smoke assertions`);
  } finally { agent.destroy(); gateway?.closeAllConnections(); gateway?.close(); backend?.kill(); if (phpLog !== 'ignore') fs.closeSync(phpLog); }
}
main().catch(error => { console.error('HTTPS synthetic smoke failed; HTTP status: ' + (Number.isInteger(error.status) ? error.status : 'unavailable') + '; sensitive details suppressed.'); process.exitCode = 1; });

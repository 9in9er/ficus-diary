'use strict';
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const https = require('node:https');
const net = require('node:net');
const { spawn, spawnSync } = require('node:child_process');
const { setTimeout: delay } = require('node:timers/promises');
const { createGateway } = require('./sql-gateway.cjs');

const root = path.resolve(__dirname, '..');
const [command, label = 'owner'] = process.argv.slice(2);
if (process.platform !== 'win32' || !/^[a-z0-9][a-z0-9-]{0,40}$/.test(label) || process.argv.length > 4) {
  throw Error('Use Windows and a fixture name made of lowercase letters, digits and hyphens.');
}
const preview = ['migration-preview', 'migration-preview-recheck'].includes(label);
const directory = preview
  ? path.join(process.env.LOCALAPPDATA || '', 'FicusDiary', 'PrivateSnapshots', label)
  : path.join(root, '.tools', 'demo', label);
const dataDirectory = path.join(directory, 'mysql');
const buildDirectory = path.join(root, '.tools', preview ? `frontend-${label}-sql` : 'frontend7z-sql');
const port = 3443;
const databasePort = 33347;
const phpPort = 8089;
const url = 'https://localhost:' + port;
const manifestPath = path.join(directory, 'launcher.json');
const readyFile = path.join(directory, 'created');
const failureFile = path.join(directory, 'start-failed');
const controlPipe = '\\\\.\\pipe\\ficus-demo-' + crypto.createHash('sha256').update(directory.toLowerCase()).digest('hex').slice(0, 24);

function run(file, args, options = {}) {
  const result = spawnSync(file, args, { cwd: root, windowsHide: true, encoding: 'utf8', ...options });
  if (result.status !== 0) throw Error('Local helper failed: ' + path.basename(file));
  return result.stdout;
}

function tool(name, ...paths) {
  const found = paths.find(candidate => candidate && fs.existsSync(candidate));
  if (!found) throw Error('Local tool not found: ' + name);
  return path.resolve(found);
}

function localTools() {
  const shared = path.resolve(root, '..');
  const mysql = path.join(shared, 'mysql-test', 'mysql-8.0.46-winx64', 'bin');
  return {
    php: tool('PHP', process.env.FICUS_LOCAL_PHP_BINARY, path.join(shared, 'php', 'php.exe')),
    mysql: tool('MySQL', process.env.FICUS_DEMO_MYSQLD, path.join(mysql, 'mysqld.exe')),
    openssl: tool('OpenSSL', process.env.FICUS_DEMO_OPENSSL, 'C:/Program Files/Git/usr/bin/openssl.exe'),
  };
}

function fixtureManifest() {
  if (preview) checkPrivate(directory);
  if (fs.realpathSync(directory).toLowerCase() !== directory.toLowerCase() || !fs.existsSync(readyFile)) {
    throw Error('Choose a previously created demo fixture.');
  }
  const manifest = JSON.parse(fs.readFileSync(manifestPath, 'utf8'));
  if (manifest.version !== 1 || manifest.directory !== directory || !/^[a-f0-9]{48}$/.test(manifest.control)
      || !/^[a-f0-9]{48}$/.test(manifest.password)) throw Error('Invalid local demo manifest.');
  return manifest;
}

async function ensureFree(...ports) {
  for (const target of ports) {
    const probe = net.createServer();
    try {
      await new Promise((resolve, reject) => {
        probe.once('error', reject);
        probe.listen(target, '127.0.0.1', resolve);
      });
    } catch { throw Error('Loopback port is already in use: ' + target); }
    finally { if (probe.listening) await new Promise(resolve => probe.close(resolve)); }
  }
}

function mysqlQuery(manifest) {
  const sql = path.join(path.dirname(manifest.tools.mysql), 'mysql.exe');
  return run(sql, ['--protocol=tcp', '--host=127.0.0.1', '--port=' + databasePort, '--user=root', '-N', '-B', '-e', 'SELECT @@datadir'], {
    env: { ...process.env, MYSQL_PWD: manifest.password }, timeout: 5000,
  });
}
function verifyDatabase(manifest) {
  if (path.resolve(mysqlQuery(manifest).trim()).toLowerCase() !== fs.realpathSync(dataDirectory).toLowerCase()) {
    throw Error('Refusing to use a MySQL instance outside this demo fixture.');
  }
}

async function startDatabase(manifest, provisioning = false) {
  const args = ['--datadir=' + dataDirectory, '--bind-address=127.0.0.1', '--port=' + databasePort, '--mysqlx=OFF',
    '--log-error=' + path.join(directory, 'mysql.log')];
  if (provisioning) args.push('--init-file=' + path.join(directory, 'bootstrap.sql'));
  const child = spawn(manifest.tools.mysql, args, { cwd: root, windowsHide: true, stdio: 'ignore' });
  let spawnError;
  child.once('error', error => { spawnError = error; });
  try {
    for (let i = 0; i < 80; i++) {
      if (spawnError || child.exitCode !== null) throw Error('Local MySQL exited during startup.');
      try { verifyDatabase(manifest); return child; }
      catch (error) {
        if (error.message.startsWith('Refusing')) throw error;
      }
      await delay(250);
    }
    throw Error('Local MySQL did not become ready.');
  } catch (error) { child.kill(); throw error; }
}

function shutdownDatabase(manifest, child) {
  if (!child || child.exitCode !== null || child.signalCode !== null) return;
  try {
    verifyDatabase(manifest);
    const admin = path.join(path.dirname(manifest.tools.mysql), 'mysqladmin.exe');
    run(admin, ['--protocol=tcp', '--host=127.0.0.1', '--port=' + databasePort, '--user=root', 'shutdown'],
      { env: { ...process.env, MYSQL_PWD: manifest.password }, timeout: 15000 });
  } catch { child.kill(); }
}

function fixtureEnv(manifest) {
  return { ...process.env, FICUS_SQL_TESTS: 'isolated', FICUS_LOCAL_PRIVATE_DIR: directory,
    FICUS_TEST_HOST: '127.0.0.1', FICUS_TEST_PORT: String(databasePort), FICUS_TEST_USER: 'root',
    FICUS_TEST_PASSWORD: manifest.password, FICUS_SMTP_SEND_ENABLED: '0', FICUS_PERMANENT_DELETE_ENABLED: '0', FICUS_ACCOUNT_DELETION: 'disabled' };
}

function checkPrivate(target) {
  run(process.execPath, [path.join(root, 'scripts', 'capture-firebase-snapshot.cjs'), '--check-private-workspace', target]);
}

function createPrivateDirectory() {
  if (preview) {
    checkPrivate(path.dirname(directory));
    fs.mkdirSync(directory);
    checkPrivate(directory);
    return;
  }
  fs.mkdirSync(path.dirname(directory), { recursive: true });
  if (fs.realpathSync(path.dirname(directory)).toLowerCase() !== path.dirname(directory).toLowerCase()) {
    throw Error('Use a regular ignored fixture directory.');
  }
  fs.mkdirSync(directory);
  const owners = run('powershell.exe', ['-NoProfile', '-Command',
    '[Security.Principal.WindowsIdentity]::GetCurrent().User.Value; (Get-Acl -LiteralPath .).GetOwner([Security.Principal.SecurityIdentifier]).Value'
  ]).trim().split(/\s+/);
  if (!owners.length || owners.some(sid => !/^S-1-[\d-]+$/.test(sid))) throw Error('Cannot identify the Windows fixture owners.');
  run('icacls.exe', [directory, '/inheritance:r', '/grant:r', ...[...new Set(owners)].map(sid => '*' + sid + ':(OI)(CI)F')]);
}

async function create() {
  if (fs.existsSync(directory)) throw Error('Fixture already exists. Use start or choose a new name.');
  await ensureFree(databasePort);
  const tools = localTools();
  if (!fs.existsSync(path.join(buildDirectory, 'index.html'))) {
    run(process.execPath, [path.join(root, 'scripts', 'sql-local.cjs'), 'build'], {
      env: { ...process.env, FICUS_LOCAL_SQL_BUILD: buildDirectory }, stdio: 'inherit',
    });
  }
  createPrivateDirectory();
  const manifest = { version: 1, directory, tools, password: crypto.randomBytes(24).toString('hex'), control: crypto.randomBytes(24).toString('hex') };
  fs.writeFileSync(manifestPath, JSON.stringify(manifest), { flag: 'wx' });
  fs.mkdirSync(dataDirectory);
  run(tools.mysql, ['--initialize-insecure', '--datadir=' + dataDirectory]);
  const bootstrap = path.join(directory, 'bootstrap.sql');
  fs.writeFileSync(bootstrap, "ALTER USER 'root'@'localhost' IDENTIFIED BY '" + manifest.password + "';\n", { flag: 'wx' });
  const mysql = await startDatabase(manifest, true);
  try {
    fs.unlinkSync(bootstrap);
    const tlsConfig = path.join(directory, 'localhost-openssl.cnf');
    fs.writeFileSync(tlsConfig, [
      '[req]', 'distinguished_name=subject', 'x509_extensions=server', 'prompt=no',
      '[subject]', 'CN=localhost',
      '[server]', 'subjectAltName=DNS:localhost', 'basicConstraints=critical,CA:FALSE',
      'extendedKeyUsage=serverAuth', 'keyUsage=critical,digitalSignature,keyEncipherment', '',
    ].join('\n'), { flag: 'wx' });
    run(tools.openssl, ['req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '90',
      '-config', tlsConfig, '-keyout', path.join(directory, 'localhost-key.pem'), '-out', path.join(directory, 'localhost-cert.pem')]);
    run(tools.php, ['-d', 'extension=pdo_mysql', preview ? 'php/dev/migration-preview.php' : 'php/dev/sql-local.php', preview ? 'import' : 'init-demo'], { env: fixtureEnv(manifest) });
    fs.writeFileSync(readyFile, '1\n', { flag: 'wx' });
  } finally { shutdownDatabase(manifest, mysql); }
}

function proof(manifest, payload) {
  return crypto.createHmac('sha256', manifest.control).update(payload).digest('hex');
}

function askSupervisor(manifest, verb) {
  const challenge = crypto.randomBytes(16).toString('hex');
  const payload = verb + ' ' + challenge;
  return new Promise((resolve, reject) => {
    const socket = net.createConnection(controlPipe);
    let response = '';
    socket.setTimeout(3000, () => socket.destroy(Error('Demo supervisor timed out.')));
    socket.once('error', reject);
    socket.once('connect', () => socket.write(payload + ' ' + proof(manifest, 'request ' + payload) + '\n'));
    socket.on('data', chunk => {
      response += chunk;
      if (response.length > 80) socket.destroy(Error('Invalid supervisor response.'));
    });
    socket.once('end', () => {
      if (response === 'ready ' + proof(manifest, 'reply ready ' + payload) + '\n') resolve(true);
      else if (response === 'starting ' + proof(manifest, 'reply starting ' + payload) + '\n') resolve(false);
      else reject(Error('Unexpected demo supervisor response.'));
    });
  });
}

function probeGateway(cert) {
  return new Promise((resolve, reject) => {
    const request = https.get(url, { ca: cert, family: 4, timeout: 2000 }, response => {
      response.resume();
      response.once('end', () => response.statusCode === 200 ? resolve() : reject(Error('Demo gateway did not become ready.')));
    });
    request.once('timeout', () => request.destroy(Error('Demo gateway timed out.')));
    request.once('error', reject);
  });
}

async function serve(manifest) {
  let ready = false, closing = false, mysql, php, gateway;
  let phase = 'loopback ports';
  const supervisor = net.createServer(socket => {
    let line = '';
    socket.setTimeout(3000, () => socket.destroy());
    socket.on('error', () => {});
    socket.on('data', chunk => {
      line += chunk;
      if (line.length > 115) return socket.destroy();
      if (!line.endsWith('\n')) return;
      const match = /^(status|stop) ([a-f0-9]{32}) ([a-f0-9]{64})\n$/.exec(line);
      if (!match) return socket.destroy();
      const [, verb, challenge, signature] = match;
      const payload = verb + ' ' + challenge;
      if (!crypto.timingSafeEqual(Buffer.from(signature), Buffer.from(proof(manifest, 'request ' + payload)))) return socket.destroy();
      const state = verb === 'stop' || (ready && !closing) ? 'ready' : 'starting';
      socket.end(state + ' ' + proof(manifest, 'reply ' + state + ' ' + payload) + '\n');
      if (verb === 'stop') void stop();
    });
  });
  async function stop() {
    if (closing) return;
    closing = true;
    gateway?.closeAllConnections();
    if (gateway?.listening) await new Promise(resolve => gateway.close(resolve));
    const exited = child => child?.pid && child.exitCode === null && child.signalCode === null
      ? new Promise(resolve => child.once('close', resolve)) : Promise.resolve();
    const processes = Promise.all([exited(php), exited(mysql)]);
    php?.kill();
    shutdownDatabase(manifest, mysql);
    await processes;
    supervisor.close();
  }
  // Acquire the named pipe first. Only the owner of the pipe starts child processes.
  try {
    await new Promise((resolve, reject) => {
      supervisor.once('error', reject);
      supervisor.listen(controlPipe, resolve);
    });
  } catch (error) {
    if (error.code === 'EADDRINUSE') return;
    throw error;
  }
  process.once('SIGINT', () => void stop());
  process.once('SIGTERM', () => void stop());
  try {
    await ensureFree(databasePort, phpPort, port);
    if (closing) return;
    phase = 'MySQL';
    mysql = await startDatabase(manifest);
    if (closing) { shutdownDatabase(manifest, mysql); return; }
    mysql.once('exit', () => { if (!closing) void stop(); });
    phase = 'private runtime';
    const runtime = JSON.parse(fs.readFileSync(path.join(directory, 'runtime.json'), 'utf8'));
    if (runtime.FICUS_DB_HOST !== '127.0.0.1' || Number(runtime.FICUS_DB_PORT) !== databasePort
      || runtime.FICUS_DB_USER !== 'root' || runtime.FICUS_DB_PASSWORD !== manifest.password
      || !(preview ? /^ficus_migration_[a-f0-9]{12}$/ : /^ficus_frontend_[a-f0-9]{12}$/).test(runtime.FICUS_DB_NAME) || runtime.FICUS_API_ORIGIN !== url) {
      throw Error('Invalid demo runtime configuration.');
    }
    phase = 'PHP and HTTPS gateway';
    php = spawn(manifest.tools.php, ['-d', 'extension=pdo_mysql', '-S', '127.0.0.1:' + phpPort, 'php/dev/next-router.php'], {
      cwd: root, windowsHide: true, stdio: 'ignore',
      env: { ...process.env, ...runtime, FICUS_SMTP_SEND_ENABLED: '0', FICUS_PERMANENT_DELETE_ENABLED: '0', FICUS_ACCOUNT_DELETION: preview ? 'disabled' : (process.env.FICUS_ACCOUNT_DELETION || 'disabled'),
        FICUS_PHOTO_STORAGE_ROOT: path.join(directory, 'photos') },
    });
    php.once('error', () => void stop());
    php.once('exit', () => void stop());
    const cert = fs.readFileSync(path.join(directory, 'localhost-cert.pem'));
    gateway = createGateway({ cert, key: fs.readFileSync(path.join(directory, 'localhost-key.pem')),
      api: 'http://127.0.0.1:' + phpPort, directory: buildDirectory, port });
    await new Promise((resolve, reject) => {
      gateway.once('error', reject);
      gateway.listen(port, '127.0.0.1', resolve);
    });
    for (let i = 0; i < 40 && !closing; i++) {
      try {
        await new Promise((resolve, reject) => {
          const request = https.get(url + '/api/v1/auth/session', { ca: cert, family: 4, timeout: 1000 }, response => {
            response.resume();
            response.once('end', () => response.statusCode === 200 ? resolve() : reject(Error('PHP not ready')));
          });
          request.once('error', reject);
          request.once('timeout', () => request.destroy(Error('PHP not ready')));
        });
        ready = true;
        return;
      } catch { await delay(200); }
    }
    throw Error('PHP is not ready.');
  } catch {
    fs.writeFileSync(failureFile, 'Local service startup failed at ' + phase + '.\n');
    await stop();
  }
}

async function main() {
  if (command === 'create') {
    await create();
    console.log('Demo created. Run node scripts/sql-demo.cjs start ' + label);
    return;
  }
  if (!['start','stop','status','outbox','certificate','serve'].includes(command)) throw Error('Use create, start, stop, status, outbox or certificate.');
  const manifest = fixtureManifest();
  if (command === 'serve') return serve(manifest);
  if (command === 'certificate') {
    const cert = path.join(directory, 'localhost-cert.pem');
    console.log(cert);
    console.log(run(manifest.tools.openssl, ['x509', '-in', cert, '-noout', '-fingerprint', '-sha256']).trim());
    return;
  }
  if (command === 'start') {
    let existing;
    try { existing = await askSupervisor(manifest, 'status'); }
    catch (error) { if (error.code !== 'ENOENT') throw error; }
    if (existing === undefined) {
      if (fs.existsSync(failureFile)) fs.unlinkSync(failureFile);
      const child = spawn(process.execPath, [__filename, 'serve', label], { cwd: root, detached: true, windowsHide: true, stdio: 'ignore' });
      child.unref();
    }
    for (let i = 0; i < 100; i++) {
      if (fs.existsSync(failureFile)) throw Error(fs.readFileSync(failureFile, 'utf8').trim());
      const ready = await askSupervisor(manifest, 'status').catch(error => {
        if (error.code === 'ENOENT') return false;
        throw error;
      });
      if (ready) {
        await probeGateway(fs.readFileSync(path.join(directory, 'localhost-cert.pem')));
        console.log(url);
        return;
      }
      await delay(300);
    }
    throw Error('Local demo startup timed out.');
  }
  if (command === 'outbox') {
    if (preview) throw Error('Use the private migration-preview activation workflow.');
    if (!await askSupervisor(manifest, 'status')) throw Error('Start the demo before opening its outbox.');
    verifyDatabase(manifest);
    run(manifest.tools.php, ['-d', 'extension=pdo_mysql', 'php/dev/sql-local.php', 'outbox'], { env: fixtureEnv(manifest) });
    console.log('Synthetic test mail is available in the private demo directory.');
    return;
  }
  try {
    const ready = await askSupervisor(manifest, command);
    if (command === 'status') { console.log(ready ? url : 'Demo is starting or stopping.'); return; }
  } catch (error) {
    if (error.code !== 'ENOENT') throw error;
    console.log('Demo is stopped.');
    return;
  }
  for (let i = 0; i < 80; i++) {
    await delay(250);
    try { await askSupervisor(manifest, 'status'); }
    catch (error) {
      if (error.code !== 'ENOENT') throw error;
      console.log('Demo stopped. Its data is preserved.');
      return;
    }
  }
  throw Error('Demo shutdown is still in progress.');
}

main().catch(error => {
  console.error(error instanceof SyntaxError ? 'Invalid private demo configuration.' : error.message);
  process.exitCode = 1;
});

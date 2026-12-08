const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const path = require('node:path');
const os = require('node:os');
const { EventEmitter } = require('node:events');
const { PassThrough, Writable } = require('node:stream');
const { createHash } = require('node:crypto');
const { connection, sshArguments, verifiedHostLine, exchange, transportFailure } = require('../../scripts/transfer-regru-photos.cjs');
const config = () => ({ host: 'ssh.example.com', user: 'example', port: 22, base: '/home/example/diary.example.com',
  identityFile: path.resolve('private-identity'), knownHostsFile: path.resolve('private-known-hosts'), restricted: true });
test('direct transfer pins SSH host and keeps forced commands limited to protocol modes', () => {
  const args = sshArguments(config(), 'copy');
  assert.ok(args.includes('StrictHostKeyChecking=yes')); assert.ok(args.includes('BatchMode=yes')); assert.equal(args.at(-1), 'copy');
  assert.ok(args.includes('ConnectTimeout=15')); assert.ok(args.includes('ConnectionAttempts=1'));
  for (const patch of [{ host: '-oProxyCommand=bad' }, { base: '/home/../private' }, { user: 'user;command' }, { port: 0 }]) assert.throws(() => connection({ ...config(), ...patch }));
  assert.throws(() => sshArguments(config(), 'bash'));
});
test('transport diagnostics distinguish a missing banner from a key mismatch and never echo SSH output', () => {
  const sensitive = 'private-test-detail-not-for-output';
  const banner = transportFailure(`Connection timed out during banner exchange ${sensitive}`);
  const changed = transportFailure(`REMOTE HOST IDENTIFICATION HAS CHANGED ${sensitive}`);
  assert.match(banner, /before the server banner/); assert.match(changed, /identity verification failed/);
  assert.notEqual(banner, changed);
  for (const result of [banner, changed, transportFailure(`Permission denied (publickey). ${sensitive}`)]) assert.ok(!result.includes(sensitive));
  assert.equal(transportFailure(sensitive), null);
});
test('host key scan is accepted only with the independently trusted fingerprint', () => {
  const bytes = Buffer.from('public-test-key-blob');
  const fp = 'SHA256:' + createHash('sha256').update(bytes).digest('base64').replace(/=+$/, '');
  const line = 'ssh.example.com ssh-ed25519 ' + bytes.toString('base64');
  assert.equal(verifiedHostLine(line, { ...config(), hostKeySha256: fp }), line + '\n');
  assert.throws(() => verifiedHostLine(line, { ...config(), hostKeySha256: 'SHA256:' + 'A'.repeat(43) }));
  assert.throws(() => verifiedHostLine(line, config()));
});
test('one SSH stream sends only requested manifest files as unmodified bytes', async (t) => {
  const root = await fs.mkdtemp(path.join(os.tmpdir(), 'ficus-direct-copy-'));
  t.after(async () => { assert.equal(path.dirname(root), path.resolve(os.tmpdir())); assert.ok(path.basename(root).startsWith('ficus-direct-copy-')); await fs.rm(root, { recursive: true, force: true }); });
  const key = `plants/${'a'.repeat(64)}/plant-1/photos/12345678-1234-1234-1234-123456789abc.webp`;
  const bytes = Buffer.from([0, 10, 13, 255, 0, 70]);
  await fs.mkdir(path.dirname(path.join(root, ...key.split('/'))), { recursive: true });
  await fs.writeFile(path.join(root, ...key.split('/')), bytes);
  const child = new EventEmitter(); child.stdout = new PassThrough(); child.stderr = new PassThrough(); child.exitCode = null;
  child.kill = () => { child.exitCode = 1; child.stdout.end(); child.emit('close', 1); };
  let header, received = Buffer.alloc(0);
  child.stdin = new Writable({ write(chunk, encoding, done) {
    if (!header) { header = JSON.parse(chunk.toString('utf8')); child.stdout.write(JSON.stringify({ ready: true, missingKeys: [key] }) + '\n'); }
    else received = Buffer.concat([received, chunk]); done();
  }, final(done) { child.stdout.end(JSON.stringify({ ok: true, objects: 1, bytes: bytes.length, references: 1 }) + '\n'); child.exitCode = 0; child.emit('close', 0); done(); } });
  const result = await exchange({ config: config(), mode: 'copy', directory: root, header: { manifest: { objects: [{ key }] } }, spawnImpl: () => child });
  assert.deepEqual(received, bytes); assert.equal(result.ok, true);
});

#!/usr/bin/env node
'use strict';
// Operator-local source access and direct SSH transport. No GitHub/Yandex credential exchange.
const fs = require('node:fs/promises');
const { createReadStream } = require('node:fs');
const path = require('node:path');
const { spawn } = require('node:child_process');
const { createInterface } = require('node:readline');
const { createHash } = require('node:crypto');
const { promisify } = require('node:util');
const execFile = promisify(require('node:child_process').execFile);
const { S3Client } = require('@aws-sdk/client-s3');
const { exportPhotos, validKey } = require('./export-regru-photos.cjs');
const { validateReceipt } = require('./regru-migration-state.cjs');

const transportFailures = {
  scan: 'SSH host-key scan failed before verification. Use an independently verified existing host key; never disable host checking.',
  banner: 'SSH connection timed out before the server banner. Server identity and authentication were not checked.',
  timeout: 'SSH connection timed out. Migration was not confirmed.',
  host: 'SSH server identity verification failed. Do not replace the trusted key without independent verification.',
  auth: 'SSH public-key authentication failed. Migration was not confirmed.',
};
function transportFailure(stderr) {
  if (/REMOTE HOST IDENTIFICATION HAS CHANGED|Host key verification failed/i.test(stderr)) return transportFailures.host;
  if (/timed out during banner exchange/i.test(stderr)) return transportFailures.banner;
  if (/Connection timed out|Operation timed out/i.test(stderr)) return transportFailures.timeout;
  if (/Permission denied.*publickey/i.test(stderr)) return transportFailures.auth;
  return null;
}

function connection(value) {
  if (!value || !/^[a-zA-Z0-9][a-zA-Z0-9.-]+$/.test(value.host) || !/^[a-zA-Z0-9_-]+$/.test(value.user)
    || !Number.isInteger(value.port) || value.port < 1 || value.port > 65535
    || !/^(\/[a-zA-Z0-9_-][a-zA-Z0-9_.-]*)+$/.test(value.base)
    || !path.isAbsolute(value.identityFile || '') || !path.isAbsolute(value.knownHostsFile || '')
    || /[\r\n\0"]/.test(value.identityFile + value.knownHostsFile)
    || typeof value.restricted !== 'boolean') throw new Error('Invalid private SSH profile');
  return value;
}
function sshArguments(config, mode) {
  connection(config);
  if (!['preflight', 'copy', 'verify'].includes(mode)) throw new Error('Invalid SSH operation');
  const command = config.restricted ? mode : `bash '${config.base}/private/app/bin/regru-ssh-migration.sh' ${mode}`;
  return ['-i', config.identityFile, '-p', String(config.port), '-o', 'BatchMode=yes', '-o', 'IdentitiesOnly=yes', '-o', 'StrictHostKeyChecking=yes',
    '-o', 'ConnectTimeout=15', '-o', 'ConnectionAttempts=1', '-o', 'ServerAliveInterval=15', '-o', 'ServerAliveCountMax=3',
    '-o', 'UserKnownHostsFile="' + config.knownHostsFile.replaceAll('\\', '/') + '"', '-T', config.user + '@' + config.host, command];
}
function verifiedHostLine(text, config) {
  if (!/^SHA256:[A-Za-z0-9+/]{43}$/.test(config.hostKeySha256 || '')) throw new Error('Trusted server fingerprint required');
  const expectedHost = config.port === 22 ? config.host : `[${config.host}]:${config.port}`;
  for (const line of text.split(/\r?\n/)) {
    const fields = line.trim().split(/\s+/);
    if (fields.length < 3 || fields[0] !== expectedHost || fields[1] !== 'ssh-ed25519' || !/^[A-Za-z0-9+/=]+$/.test(fields[2])) continue;
    const fingerprint = 'SHA256:' + createHash('sha256').update(Buffer.from(fields[2], 'base64')).digest('base64').replace(/=+$/, '');
    if (fingerprint === config.hostKeySha256) return `${expectedHost} ssh-ed25519 ${fields[2]}\n`;
  }
  throw new Error('SSH host fingerprint mismatch');
}
async function pinKnownHost(config) {
  try {
    const existing = await fs.lstat(config.knownHostsFile);
    if (!existing.isFile() || existing.isSymbolicLink() || existing.size === 0) throw new Error('Trusted host file required');
    if (config.hostKeySha256) verifiedHostLine(await fs.readFile(config.knownHostsFile, 'utf8'), config);
    return;
  } catch (error) { if (error.code !== 'ENOENT') throw error; }
  if (!/^SHA256:[A-Za-z0-9+/]{43}$/.test(config.hostKeySha256 || '')) throw new Error('Trusted server fingerprint required before any connection');
  // A scan is never trusted by itself. Compare to the fingerprint entered from ISPmanager.
  let result;
  try { result = await execFile('ssh-keyscan', ['-T', '10', '-t', 'ed25519', '-p', String(config.port), config.host], { timeout: 20000, maxBuffer: 1024 * 1024 }); }
  catch { throw new Error(transportFailures.scan); }
  const line = verifiedHostLine(result.stdout, config);
  await fs.writeFile(config.knownHostsFile, line, { flag: 'wx', mode: 0o600 });
}
async function privateProfile(file) {
  const stat = await fs.lstat(file);
  if (!stat.isFile() || stat.isSymbolicLink() || (process.platform !== 'win32' && (stat.mode & 0o077))) throw new Error('Private profile required');
  const config = connection(JSON.parse(await fs.readFile(file, 'utf8')));
  await pinKnownHost(config);
  for (const [filePath, privateKey] of [[config.identityFile, true], [config.knownHostsFile, false]]) {
    const info = await fs.lstat(filePath);
    if (!info.isFile() || info.isSymbolicLink() || info.size === 0 || (privateKey && process.platform !== 'win32' && (info.mode & 0o077))) throw new Error('SSH files unavailable');
  }
  return config;
}
async function exchange({ config, mode, header, directory, spawnImpl = spawn }) {
  const child = spawnImpl('ssh', sshArguments(config, mode), { stdio: ['pipe', 'pipe', 'pipe'] });
  child.stdin.on('error', () => {}); // write callbacks propagate failures without unhandled EPIPE.
  let outputBytes = 0;
  child.stdout.on('data', chunk => { outputBytes += chunk.length; if (outputBytes > 20 * 1024 * 1024) child.kill(); });
  let stderr = '';
  child.stderr.on('data', chunk => { if (stderr.length < 65536) stderr += chunk; }); // Inspect fixed categories only; never print raw output.
  const timer = setTimeout(() => child.kill(), 15 * 60 * 1000);
  const exited = new Promise((resolve) => { child.once('error', () => resolve(-1)); child.once('close', resolve); });
  const lines = createInterface({ input: child.stdout, crlfDelay: Infinity });
  const iterator = lines[Symbol.asyncIterator]();
  const write = (bytes) => new Promise((resolve, reject) => child.stdin.write(bytes, error => error ? reject(new Error('SSH stream failed')) : resolve()));
  const response = async () => {
    const item = await iterator.next(); if (item.done) throw new Error('SSH protocol response missing');
    return JSON.parse(item.value);
  };
  try {
    await write(Buffer.from(JSON.stringify(header) + '\n'));
    if (mode === 'copy') {
      const ready = await response();
      if (ready.ready !== true || !Array.isArray(ready.missingKeys) || new Set(ready.missingKeys).size !== ready.missingKeys.length) throw new Error('Invalid receiver response');
      const allowed = new Set(header.manifest.objects.map(x => x.key));
      for (const key of ready.missingKeys) {
        if (!validKey(key) || !allowed.has(key)) throw new Error('Unexpected receiver key');
        const file = path.join(directory, ...key.split('/'));
        const stat = await fs.lstat(file);
        if (!stat.isFile() || stat.isSymbolicLink()) throw new Error('Unsafe local source');
        for await (const chunk of createReadStream(file)) await write(chunk);
      }
    }
    child.stdin.end();
    const result = await response();
    if (await exited !== 0 || result.ok !== true) throw new Error('SSH verification failed');
    return result;
  } catch (error) { throw new Error(transportFailure(stderr) || error.message); }
  finally { clearTimeout(timer); lines.close(); if (child.exitCode === null) child.kill(); }
}
async function main() {
  const args = process.argv.slice(2);
  if (![5, 7].includes(args.length) || !['--check', '--copy', '--verify'].includes(args[0]) || args[1] !== '--connection' || args[3] !== '--receipt'
    || (args[0] !== '--check' && (args.length !== 7 || args[5] !== '--export-dir'))) throw new Error('Explicit operation, private SSH profile and receipt required');
  const mode = args[0] === '--check' ? 'preflight' : args[0].slice(2);
  const config = await privateProfile(path.resolve(args[2]));
  const receipt = validateReceipt(JSON.parse(await fs.readFile(args[4], 'utf8')), { copying: mode === 'copy' });
  if (receipt.projectId !== process.env.FIREBASE_PROJECT_ID) throw new Error('Project mismatch');
  const common = { protocol: 'ficus-regru-photo-copy/v1', mode, projectId: receipt.projectId };
  if (mode === 'preflight') {
    const result = await exchange({ config, mode, header: { ...common, requiredBytes: receipt.sourceBytes, preparedReceipt: receipt } });
    console.log(JSON.stringify({ connectionVerified: result.ok, php84: result.php84, projectMatches: result.projectMatches, capacityOk: result.capacityOk, firestoreSnapshotMatches: result.firestoreSnapshotMatches, photographsCopied: 0 }));
    return;
  }
  const directory = path.resolve(args[6]);
  if (mode === 'copy') {
    await require('./regru-freeze.cjs').checkOldOrigins(receipt.oldOrigins);
    if (!process.env.YANDEX_ACCESS_KEY_ID || !process.env.YANDEX_SECRET_ACCESS_KEY || !process.env.YANDEX_BUCKET_NAME) throw new Error('Local source configuration required');
    const client = new S3Client({ endpoint: 'https://storage.yandexcloud.net', region: 'ru-central1', forcePathStyle: true,
      credentials: { accessKeyId: process.env.YANDEX_ACCESS_KEY_ID, secretAccessKey: process.env.YANDEX_SECRET_ACCESS_KEY },
      requestChecksumCalculation: 'WHEN_REQUIRED', responseChecksumValidation: 'WHEN_REQUIRED' });
    await exportPhotos({ client, bucket: process.env.YANDEX_BUCKET_NAME, destination: directory });
  }
  const manifest = JSON.parse(await fs.readFile(path.join(directory, 'manifest.json'), 'utf8'));
  if (manifest.complete !== true || manifest.count !== receipt.sourceObjects || manifest.totalBytes !== receipt.sourceBytes) throw new Error('Source inventory changed');
  const result = await exchange({ config, mode, directory, header: { ...common, receipt, manifest } });
  if (result.objects !== manifest.count || result.bytes !== manifest.totalBytes || result.references !== receipt.originalReferences + receipt.thumbnailReferences) throw new Error('Verification counts differ');
  if (mode === 'copy') await require('./regru-freeze.cjs').checkOldOrigins(receipt.oldOrigins);
  console.log(JSON.stringify({ verified: result.ok, objects: result.objects, bytes: result.bytes, references: result.references, sourceObjectsRetained: true }));
}
if (require.main === module) main().catch(error => { console.error(Object.values(transportFailures).includes(error.message) ? error.message : 'Direct migration not confirmed. Check the private SSH profile, frozen snapshot and source configuration. No raw errors, keys, filenames or user records printed.'); process.exitCode = 1; });
module.exports = { connection, sshArguments, verifiedHostLine, exchange, transportFailure };

#!/usr/bin/env node
'use strict';

const fs = require('node:fs/promises');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const { createHash } = require('node:crypto');
const { stringify } = require('./firestore-backup-format.cjs');
const { assertLocalProject, readTimestamp, createReader, exportPlants, exportHistory } = require('./backup-firestore.cjs');

const sha256 = value => createHash('sha256').update(value).digest('hex');
const authFields = ['localId', 'email', 'emailVerified', 'disabled', 'createdAt'];
const privateFile = { flag: 'wx', mode: 0o600 };

async function privateRoot(input) {
  const absolute = path.resolve(input);
  const root = await fs.realpath(absolute);
  const stat = await fs.lstat(absolute);
  if (root !== absolute || !stat.isDirectory()) throw new Error('private_root_required');
  if (process.platform !== 'win32') {
    if (stat.uid !== process.getuid() || (stat.mode & 0o077) !== 0) throw new Error('private_root_required');
    let parent = root;
    for (;;) {
      try {
        await fs.lstat(path.join(parent, '.git'));
        throw new Error('private_root_required');
      } catch (error) {
        if (error.code !== 'ENOENT') throw error;
      }
      if (parent === path.dirname(parent)) break;
      parent = path.dirname(parent);
    }
    return root;
  }
  const local = process.env.LOCALAPPDATA;
  if (!local) throw new Error('private_root_required');
  const allowed = path.join(local, 'FicusDiary', 'PrivateSnapshots');
  if (root !== allowed && !root.startsWith(allowed + path.sep)) throw new Error('private_root_required');
  const check = spawnSync('powershell.exe', ['-NoProfile', '-NonInteractive', '-Command', `
    $ErrorActionPreference = 'Stop'
    $owner = [Security.Principal.WindowsIdentity]::GetCurrent().User.Value
    $base = Join-Path ([Environment]::GetFolderPath('LocalApplicationData')) 'FicusDiary/PrivateSnapshots'
    $dir = $env:FICUS_SNAPSHOT_ACL_PATH
    if ($dir -ne $base -and !$dir.StartsWith($base + '\\', [StringComparison]::OrdinalIgnoreCase)) { exit 1 }
    do {
      if ((Get-Item -LiteralPath $dir).Attributes -band [IO.FileAttributes]::ReparsePoint) { exit 1 }
      $acl = Get-Acl -LiteralPath $dir
      if ($acl.GetOwner([Security.Principal.SecurityIdentifier]).Value -ne $owner) { exit 1 }
      $rules = @($acl.GetAccessRules($true, $true, [Security.Principal.SecurityIdentifier]))
      if (!$rules.Count -or @($rules | Where-Object {
        $_.IdentityReference.Value -notin @($owner, 'S-1-5-18') -or $_.AccessControlType -ne 'Allow'
      }).Count) { exit 1 }
      if ($dir -eq $base) { if (!$acl.AreAccessRulesProtected) { exit 1 }; break }
      $dir = Split-Path -Parent $dir
    } while ($true)
  `], { env: { ...process.env, FICUS_SNAPSHOT_ACL_PATH: root }, stdio: 'ignore', windowsHide: true });
  if (check.status !== 0) throw new Error('private_root_acl_required');
  return root;
}

function googleReader(credential) {
  return async (url, body) => {
    const { access_token } = await credential.getAccessToken();
    const response = await fetch(url, {
      method: body === undefined ? 'GET' : 'POST',
      headers: { Authorization: 'Bearer ' + access_token, 'Content-Type': 'application/json' },
      body: body === undefined ? undefined : JSON.stringify(body),
      redirect: 'error',
      signal: AbortSignal.timeout(60000),
    });
    if (!response.ok) throw new Error('google_read_' + response.status);
    return response.json();
  };
}

async function* pages(readPage, field) {
  const tokens = new Set();
  let token;
  do {
    const page = await readPage(token);
    if (page[field] !== undefined && !Array.isArray(page[field])) throw new Error('invalid_page');
    yield* page[field] || [];
    token = page.nextPageToken;
    if (token !== undefined && token !== '') {
      if (typeof token !== 'string' || tokens.has(token)) throw new Error('invalid_pagination');
      tokens.add(token);
    }
  } while (token);
}

async function captureAccounts(project, read, directory) {
  const usersGet = 'firebaseauth.users.get';
  const forbidden = ['firebaseauth.configs.getHashConfig', 'firebaseauth.users.create',
    'firebaseauth.users.update', 'firebaseauth.users.delete'];
  const iam = await read('https://cloudresourcemanager.googleapis.com/v1/projects/' + project + ':testIamPermissions',
    { permissions: [usersGet, ...forbidden] });
  if (!Array.isArray(iam.permissions) || !iam.permissions.includes(usersGet)
    || forbidden.some(permission => iam.permissions.includes(permission))) {
    throw new Error('auth_read_permission_required');
  }
  const capture = async () => {
    const rows = new Map();
    const url = new URL('https://identitytoolkit.googleapis.com/v1/projects/' + project + '/accounts:batchGet');
    url.searchParams.set('fields', 'nextPageToken,users(' + authFields.join(',') + ')');
    url.searchParams.set('maxResults', '1000');
    const users = pages(async token => {
      if (token) url.searchParams.set('nextPageToken', token);
      const page = await read(url);
      if (Object.keys(page).some(key => !['users', 'nextPageToken'].includes(key))) throw new Error('auth_projection_mismatch');
      return page;
    }, 'users');
    for await (const user of users) {
      if (!user || Object.keys(user).some(key => !authFields.includes(key))) throw new Error('auth_projection_mismatch');
      if (typeof user.localId !== 'string' || !user.localId || rows.has(user.localId)
        || (user.email !== undefined && typeof user.email !== 'string')
        || (user.emailVerified !== undefined && typeof user.emailVerified !== 'boolean')
        || (user.disabled !== undefined && typeof user.disabled !== 'boolean')) throw new Error('auth_invalid_account');
      const row = { uid: user.localId, email: user.email ?? null, emailVerified: user.emailVerified ?? false, disabled: user.disabled ?? false };
      if (user.createdAt !== undefined) {
        if (typeof user.createdAt !== 'string' || !/^\d{1,15}$/.test(user.createdAt)) throw new Error('auth_invalid_created_at');
        row.createdAt = new Date(Number(user.createdAt)).toISOString();
      }
      rows.set(row.uid, stringify(row) + '\n');
    }
    return [...rows.keys()].sort().map(uid => rows.get(uid)).join('');
  };
  const authStartedAt = new Date().toISOString();
  const records = await capture();
  if (await capture() !== records) throw new Error('auth_changed_between_reads');
  const authCapturedAt = new Date().toISOString();
  await fs.writeFile(path.join(directory, 'accounts.ndjson'), records, privateFile);
  await fs.writeFile(path.join(directory, 'identity.json'), stringify({ authCapturedAt, profiles: 'unavailable' }), privateFile);
  return { authStartedAt, authCapturedAt, records: records.split('\n').length - 1, bytes: Buffer.byteLength(records), sha256: sha256(records) };
}

async function captureSavedAccounts(root, project, read) {
  const source = JSON.parse(await fs.readFile(path.join(root, 'collection-integrity.json'), 'utf8'));
  if (source.format !== 'ficus-firestore-tree/v1' || source.project !== project) throw new Error('firestore_project_mismatch');
  const accounts = await captureAccounts(project, read, root);
  await fs.writeFile(path.join(root, 'auth-integrity.json'), stringify(accounts), privateFile);
  console.log(JSON.stringify({ authCapturedAt: accounts.authCapturedAt, accounts: accounts.records }));
}

async function readStdinToken() {
  if (process.stdin.isTTY) throw new Error('auth_token_pipe_required');
  let token = '';
  process.stdin.setEncoding('utf8');
  for await (const chunk of process.stdin) {
    token += chunk;
    if (token.length > 8192) throw new Error('auth_token_pipe_required');
  }
  token = token.trim();
  if (!/^[A-Za-z0-9._~+\/-]{20,8192}={0,2}$/.test(token)) throw new Error('auth_token_pipe_required');
  return token;
}

async function inventory(project, readTime, read, directory, plantCount) {
  const resource = `projects/${project}/databases/(default)/documents`;
  const base = 'https://firestore.googleapis.com/v1/';
  const urlFor = name => base + name.split('/').map(encodeURIComponent).join('/');
  const collections = [];
  let nextFile = 0;
  const visit = async parent => {
    const seen = new Set();
    const children = pages(token => read(urlFor(parent) + ':listCollectionIds',
      { readTime, pageSize: 100, ...(token ? { pageToken: token } : {}) }), 'collectionIds');
    for await (const collection of children) {
      if (typeof collection !== 'string' || !collection || collection.includes('/') || seen.has(collection)) {
        throw new Error('invalid_collection_inventory');
      }
      seen.add(collection);
      const plants = parent === resource && collection === 'plants';
      const collectionPath = parent + '/' + collection;
      const url = new URL(urlFor(collectionPath));
      url.searchParams.set('readTime', readTime);
      url.searchParams.set('showMissing', 'true');
      url.searchParams.set('pageSize', '100');
      if (plants) url.searchParams.set('mask.fieldPaths', 'userId');
      const docs = [];
      const missing = [];
      const ids = new Set();
      for await (const doc of pages(token => {
        if (token) url.searchParams.set('pageToken', token);
        return read(url);
      }, 'documents')) {
        const prefix = collectionPath + '/';
        const id = doc.name?.startsWith(prefix) ? doc.name.slice(prefix.length) : '';
        if (!id || id.includes('/') || ids.has(id)) throw new Error('invalid_document_inventory');
        ids.add(id);
        if (doc.createTime && doc.updateTime) docs.push(doc);
        else if (!doc.createTime && !doc.updateTime && !doc.fields) missing.push(doc.name);
        else throw new Error('invalid_document_inventory');
      }
      const count = await read(urlFor(parent) + ':runAggregationQuery', {
        readTime, structuredAggregationQuery: {
          structuredQuery: { from: [{ collectionId: collection }] },
          aggregations: [{ alias: 'documentCount', count: {} }],
        },
      });
      const totals = count.filter(row => row.result?.aggregateFields?.documentCount);
      if (totals.length !== 1 || totals[0].result.aggregateFields.documentCount.integerValue !== String(docs.length)) {
        throw new Error('firestore_count_mismatch');
      }
      const file = plants ? 'plants.json' : `collection-${nextFile++}.json`;
      if (plants && docs.length !== plantCount) throw new Error('firestore_plant_count_mismatch');
      const bytes = plants ? await fs.readFile(path.join(directory, file)) : Buffer.from(stringify({
        readTime, collectionPath, documents: docs,
      }));
      if (!plants) await fs.writeFile(path.join(directory, file), bytes, privateFile);
      collections.push({ collectionPath, file, count: docs.length, missingParents: missing.length, size: bytes.length, sha256: sha256(bytes) });
      const parents = [...docs.map(doc => doc.name), ...missing];
      let next = 0;
      await Promise.all(Array.from({ length: parent === resource ? Math.min(8, parents.length) : Math.min(1, parents.length) }, async () => {
        while (next < parents.length) await visit(parents[next++]);
      }));
    }
  };
  await visit(resource);
  if (!collections.some(item => item.file === 'plants.json') && plantCount !== 0) throw new Error('firestore_plants_missing');
  return collections;
}

async function main() {
  if (process.argv.length === 4 && process.argv[2] === '--check-private-workspace') {
    await privateRoot(process.argv[3]);
    return;
  }
  const accountsOnly = process.argv[2] === '--approved-accounts-only';
  const firestoreOnly = process.argv[2] === '--approved-firestore-only';
  if (process.argv.length === 5 && process.argv[2] === '--approved-accounts-token-stdin') {
    const root = await privateRoot(process.argv[3]);
    const project = process.argv[4];
    if (!/^[a-z][a-z0-9-]{4,28}[a-z0-9]$/.test(project) || project.startsWith('demo-ficus-')
      || ['VERCEL', 'CI', 'GITHUB_ACTIONS', 'FIRESTORE_EMULATOR_HOST', 'FIREBASE_AUTH_EMULATOR_HOST']
        .some(key => process.env[key])) throw new Error('private_project_required');
    const token = await readStdinToken();
    try {
      await captureSavedAccounts(root, project, googleReader({ getAccessToken: async () => ({ access_token: token }) }));
    } catch (error) {
      const code = /^(?:auth_[a-z_]+|google_read_\d+|firestore_project_mismatch)$/.test(error.message)
        ? error.message : 'read_or_integrity_failed';
      console.error(JSON.stringify({ stage: 'accounts', error: code }));
      process.exitCode = 1;
    }
    return;
  }
  if (process.argv.length !== 4 || (!accountsOnly && !firestoreOnly && process.argv[2] !== '--approved-workspace')) {
    throw new Error('explicit_snapshot_approval_required');
  }
  const root = await privateRoot(process.argv[3]);
  const project = process.env.FIREBASE_PROJECT_ID;
  if (!/^[a-z][a-z0-9-]{4,28}[a-z0-9]$/.test(project || '') || project.startsWith('demo-ficus-')) throw new Error('private_project_required');
  assertLocalProject(project, process.env);
  const { getFirebase } = require('../server/firebase.cjs');
  const { auth, db } = getFirebase();
  if (auth.app.options.projectId !== project || db.projectId !== project || db.databaseId !== '(default)') throw new Error('firestore_project_mismatch');
  let stage = accountsOnly ? 'accounts' : 'plants';
  try {
    const credential = auth.app.options.credential;
    const read = googleReader(credential);
    if (accountsOnly) {
      await captureSavedAccounts(root, project, read);
      return;
    }
    const snapshot = await db.collection('plants').select().limit(1).get();
    const readTime = readTimestamp(snapshot.readTime);
    const source = await exportPlants({ projectId: project, readTime, read: createReader({ credential, projectId: project }), backupRoot: root });
    stage = 'collections';
    const collections = await inventory(project, readTime, read, source.directory, source.documentCount);
    await fs.writeFile(path.join(source.directory, 'collection-integrity.json'), stringify({
      format: 'ficus-firestore-tree/v1', project, readTime, collections,
    }), privateFile);
    console.log(JSON.stringify({ readTime, collections: collections.length, documents: collections.reduce((sum, item) => sum + item.count, 0) }));
    stage = 'care_archive';
    const history = await exportHistory({ directory: source.directory, projectId: project, readTime, read: createReader({ credential, projectId: project }) });
    console.log(JSON.stringify({ archiveDocuments: history.documentCount }));
    if (firestoreOnly) return; // Owner identity is attested separately; never enumerate Auth in this mode.
    stage = 'accounts';
    const accounts = await captureAccounts(project, read, source.directory);
    await fs.writeFile(path.join(source.directory, 'auth-integrity.json'), stringify(accounts), privateFile);
    console.log(JSON.stringify({ authCapturedAt: accounts.authCapturedAt, accounts: accounts.records }));
  } catch (error) {
    const publicCode = /^(?:auth_[a-z_]+|google_read_\d+)$/.test(error.message) ? error.message : 'read_or_integrity_failed';
    console.error(JSON.stringify({ stage, error: publicCode }));
    process.exitCode = 1;
  } finally {
    await db.terminate();
  }
}

if (require.main === module) main().catch(() => {
  console.error('Snapshot setup or local access failed.');
  process.exitCode = 1;
});
module.exports = { privateRoot, captureAccounts, inventory };

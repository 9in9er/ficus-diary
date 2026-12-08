#!/usr/bin/env node
'use strict';
// No default cloud mutation. --prepare reads rules; --freeze/--restore are explicit future operator actions.
const fs = require('node:fs/promises');
const path = require('node:path');
const { hash } = require('./regru-migration-state.cjs');
const freezeFile = path.resolve(__dirname, '../firestore.migration-freeze.rules');

async function checkOldOrigins(origins, fetchImpl = fetch) {
  if (!Array.isArray(origins) || !origins.includes('https://ficus-diary.ru') || new Set(origins).size !== origins.length
    || !origins.some(x => typeof x === 'string' && x.endsWith('.vercel.app'))) throw new Error('Production and Vercel origins required');
  for (const origin of origins) {
    const url = new URL(origin);
    if (url.protocol !== 'https:' || url.origin !== origin || url.username || url.password
      || !(url.hostname === 'ficus-diary.ru' || url.hostname === 'www.ficus-diary.ru' || url.hostname.endsWith('.vercel.app'))) throw new Error('Invalid old origin');
    for (const method of ['GET', 'POST']) {
      const response = await fetchImpl(origin + '/api/photos', { method, redirect: 'error', signal: AbortSignal.timeout(20000) });
      if (![403, 503].includes(response.status)) throw new Error('Old backend is not blocked');
      await response.body?.cancel();
    }
  }
}
async function runFreeze({ mode, stateFile, rules, projectId, origins, fetchImpl = fetch, now = () => new Date().toISOString() }) {
  const source = await fs.readFile(freezeFile, 'utf8');
  if (mode === '--prepare') {
    const original = await rules.getFirestoreRuleset();
    if (!original.name || !Array.isArray(original.source) || original.source.length < 1) throw new Error('Rules backup incomplete');
    const state = { version: 1, projectId, status: 'prepared', preparedAt: now(), originalRuleset: original.name,
      originalSource: original.source, originalSourceHash: hash(JSON.stringify(original.source)), freezeSourceHash: hash(source) };
    await fs.writeFile(stateFile, JSON.stringify(state, null, 2), { flag: 'wx', mode: 0o600 });
    return { status: 'prepared', productionChanged: false };
  }
  const stat = await fs.lstat(stateFile);
  if (stat.isSymbolicLink() || !stat.isFile() || (process.platform !== 'win32' && (stat.mode & 0o077))) throw new Error('Private state required');
  const state = JSON.parse(await fs.readFile(stateFile, 'utf8'));
  if (state.version !== 1 || state.projectId !== projectId || hash(JSON.stringify(state.originalSource)) !== state.originalSourceHash
    || state.freezeSourceHash !== hash(source)) throw new Error('Invalid freeze state');
  const current = await rules.getFirestoreRuleset();
  if (mode === '--freeze') {
    await checkOldOrigins(origins, fetchImpl); // Before any change to live rules.
    if (state.status !== 'prepared' || current.name !== state.originalRuleset) throw new Error('Rules changed since preparation');
    // Keep the original file untouched; append a separate durable mutation-intent record.
    const intent = stateFile + '.freeze-intent';
    await fs.writeFile(intent, JSON.stringify({ projectId, originalRuleset: state.originalRuleset, startedAt: now() }), { flag: 'wx', mode: 0o600 });
    const frozen = await rules.releaseFirestoreRulesetFromSource(source);
    const verified = await rules.getFirestoreRuleset();
    if (verified.name !== frozen.name || verified.source.length !== 1 || hash(verified.source[0].content) !== hash(source)) throw new Error('Freeze verification failed');
    const result = { ...state, status: 'frozen', frozenRuleset: frozen.name, frozenAt: now(), oldOrigins: origins };
    await fs.writeFile(stateFile + '.frozen.json', JSON.stringify(result, null, 2), { flag: 'wx', mode: 0o600 });
    return { status: 'frozen', waitSeconds: 360 };
  }
  if (mode === '--restore') {
    await checkOldOrigins(state.oldOrigins, fetchImpl); // Old Admin backend must stay blocked after cutover.
    if (state.status !== 'frozen' || current.name !== state.frozenRuleset) throw new Error('Unexpected current rules');
    await rules.releaseFirestoreRuleset(state.originalRuleset);
    if ((await rules.getFirestoreRuleset()).name !== state.originalRuleset) throw new Error('Restore verification failed');
    return { status: 'restored' };
  }
  throw new Error('Explicit operation required');
}
async function main() {
  const [mode, stateFile] = process.argv.slice(2);
  if (process.argv.length !== 4 || !['--prepare', '--freeze', '--restore'].includes(mode)) throw new Error('Use an explicit operation and a private state file');
  const { getFirebase } = require('../server/firebase.cjs');
  const { assertLocalProject } = require('./backup-firestore.cjs');
  const projectId = process.env.FIREBASE_PROJECT_ID; assertLocalProject(projectId, process.env);
  const { db } = getFirebase();
  try {
    const { getSecurityRules } = require('firebase-admin/security-rules');
    const result = await runFreeze({ mode, stateFile: path.resolve(stateFile), projectId, rules: getSecurityRules(),
      origins: process.env.REGRU_OLD_ORIGINS ? JSON.parse(process.env.REGRU_OLD_ORIGINS) : undefined });
    console.log(JSON.stringify(result));
  } finally { await db.terminate(); }
}
if (require.main === module) main().catch(() => { console.error('Freeze operation not confirmed. Inspect private state; original rules are retained. No credentials or raw responses printed.'); process.exitCode = 1; });
module.exports = { runFreeze, checkOldOrigins };

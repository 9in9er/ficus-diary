const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

const bash = process.platform === 'win32' ? path.join(process.env.ProgramFiles || 'C:/Program Files', 'Git/bin/bash.exe') : 'bash';
const shellPath = (value) => value.replaceAll('\\', '/');
const resolver = shellPath(path.resolve(__dirname, '../../php/bin/php84-cli.sh'));
async function fixture(t) {
  const root = await fs.mkdtemp(path.join(os.tmpdir(), 'ficus-php-cli-'));
  t.after(async () => {
    assert.equal(path.dirname(root), path.resolve(os.tmpdir()));
    assert.ok(path.basename(root).startsWith('ficus-php-cli-'));
    await fs.rm(root, { recursive: true, force: true });
  });
  return root;
}
async function binary(root, name, accepted) {
  const file = path.join(root, name);
  // Stand-in validates that both version bounds and CLI SAPI are probed, without PHP installs.
  await fs.writeFile(file, '#!/usr/bin/env bash\nset -eu\n[[ "$*" == *\'PHP_SAPI === "cli"\'* && "$*" == *\'PHP_VERSION_ID >= 80400\'* && "$*" == *\'PHP_VERSION_ID < 80500\'* ]] || exit 99\nexit '+(accepted ? '0' : '1')+'\n', { mode: 0o700 });
  return shellPath(file);
}
function select(candidates, expected) {
  return spawnSync(bash, ['-c', 'source "$1"; shift; expected=$1; shift; ficus_select_php_cli "$@" || exit 1; [[ "$ficus_php_cli" == "$expected" ]]', 'resolver-test', resolver, expected, ...candidates], { encoding: 'utf8' });
}
test('deployment skips default PHP 8.2 and selects a verified PHP 8.4 executable', async (t) => {
  const root = await fixture(t);
  const old = await binary(root, 'php82', false);
  const current = await binary(root, 'php84', true);
  const result = select([old, current], current);
  assert.equal(result.status, 0, result.stderr);
  assert.equal(result.stdout, '');
});
test('deployment rejects unavailable, old and non-CLI candidates without exposing paths', async (t) => {
  const root = await fixture(t);
  const old = await binary(root, 'php82', false);
  const cgi = await binary(root, 'php-cgi', false);
  const result = select([shellPath(path.join(root, 'missing')), old, cgi], '');
  assert.equal(result.status, 1);
  assert.match(result.stderr, /No executable PHP 8\.4 CLI found/);
  assert.ok(!result.stderr.includes(root) && !result.stdout.includes(root));
});
test('deployment invokes executable paths containing spaces without evaluating shell text', async (t) => {
  const root = await fixture(t);
  const current = await binary(root, 'php 84', true);
  const result = select([current], current);
  assert.equal(result.status, 0, result.stderr);
});

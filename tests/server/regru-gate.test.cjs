const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs/promises'), path = require('node:path'), os = require('node:os');
const { spawnSync } = require('node:child_process');
const bash = process.platform === 'win32' ? path.join(process.env.ProgramFiles || 'C:/Program Files', 'Git/bin/bash.exe') : 'bash';
const shellPath = value => value.replaceAll('\\', '/');
const posixPath = value => shellPath(value).replace(/^([A-Za-z]):\//, (_, drive) => `/${drive.toLowerCase()}/`);
test('frontend-only deployment delivers the corrected gate CLI and actual public root before index.html', async t => {
  const root = await fs.mkdtemp(path.join(os.tmpdir(), 'ficus-gate-deploy-'));
  t.after(async () => {
    assert.equal(path.dirname(root), path.resolve(os.tmpdir())); assert.ok(path.basename(root).startsWith('ficus-gate-deploy-'));
    await fs.rm(root, { recursive: true, force: true });
  });
  for (const dir of ['bin', 'build', 'php/src', 'php/vendor', 'php/bin', 'scripts', 'deploy/regru/public']) await fs.mkdir(path.join(root, dir), { recursive: true });
  for (const file of ['build/index.html', 'php/vendor/autoload.php', 'php/bootstrap.php', 'php/composer.json', 'php/composer.lock', 'deploy/regru/public/.htaccess', 'deploy/regru/public/.user.ini', 'deploy/regru/public/api.php']) await fs.writeFile(path.join(root, file), 'synthetic');
  for (const file of ['scripts/deploy-regru.sh', 'scripts/check-regru-runtime.sh', 'php/bin/php84-cli.sh', 'php/bin/enable-care-history.php']) {
    await fs.writeFile(path.join(root, file), (await fs.readFile(path.resolve(__dirname, '../..', file), 'utf8')).replaceAll('\r\n', '\n'));
  }
  const wrappers = {
    ssh: '#!/usr/bin/env bash\nset -eu\npayload=$(cat)\nif [[ "$payload" == *enable-care-history.php* ]]; then bash -s -- /deploy/example example-project <<< "$payload"; fi\n',
    rsync: '#!/usr/bin/env bash\nset -eu\nprintf "transfer:%s\\n" "${!#}" >> "$GATE_LOG"\n',
    php84: '#!/usr/bin/env bash\nset -eu\nfor arg in "$@"; do if [[ "$arg" == -r ]]; then exit 0; fi; done\nprintf "gate\\n" >> "$GATE_LOG"\nprintf "%s\\n" "$@" > "$GATE_ARGS"\n',
  };
  for (const [name, content] of Object.entries(wrappers)) await fs.writeFile(path.join(root, 'bin', name), content, { mode: 0o700 });
  const log = path.join(root, 'gate.log'), args = path.join(root, 'gate.args');
  const result = spawnSync(bash, ['-c', 'export PATH="$GATE_BIN:/usr/bin:/bin"; [[ "$(type -P ssh)" == "$GATE_BIN/ssh" ]] || exit 98; exec bash scripts/deploy-regru.sh'], { cwd: root, encoding: 'utf8', env: { ...process.env,
    GATE_BIN: posixPath(path.join(root, 'bin')),
    GATE_LOG: shellPath(log), GATE_ARGS: shellPath(args), REGRU_HOST: 'ssh.example.invalid', REGRU_USER: 'example', REGRU_BASE: '/deploy/example',
    REGRU_SSH_KEY_FILE: 'synthetic-key', REGRU_KNOWN_HOSTS_FILE: 'synthetic-hosts', REGRU_DEPLOY_PHASE: 'frontend', REGRU_CARE_HISTORY_GATE: 'true', REGRU_FIREBASE_PROJECT_ID: 'example-project' } });
  assert.equal(result.status, 0, 'Isolated deployment fixture must succeed');
  const passed = (await fs.readFile(args, 'utf8')).trim().split('\n');
  assert.deepEqual(passed.slice(-3), ['/deploy/example/private/config.php', 'example-project', '/deploy/example/public']);
  const steps = (await fs.readFile(log, 'utf8')).trim().split('\n');
  const helper = steps.findIndex(s => s.endsWith('/private/app/bin/enable-care-history.php'));
  const gate = steps.indexOf('gate'), index = steps.findIndex(s => s.endsWith('/public/index.html'));
  assert.ok(helper >= 0 && helper < gate && gate < index);
  assert.ok(!steps.some(s => s.endsWith('/private/app/')), 'Full backend must not be transferred');
});

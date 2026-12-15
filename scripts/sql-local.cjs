'use strict';
const { spawn } = require('node:child_process');
const path = require('node:path');
const action = process.argv[2];
if (!['start', 'build'].includes(action)) throw new Error('Expected start or build');
const directory = path.resolve(process.env.FICUS_LOCAL_SQL_BUILD || '.tools/sql-build');
if (!directory.startsWith(path.resolve('.tools') + path.sep)) throw new Error('Use an ignored SQL build directory under .tools');
const child = spawn(process.execPath, [require.resolve(`react-scripts/scripts/${action}.js`)], {
  stdio: 'inherit', env: { ...process.env, REACT_APP_BACKEND: 'sql-local', HOST: '127.0.0.1',
    BROWSER: 'none', PORT: '3001', PUBLIC_URL: '', BUILD_PATH: directory, GENERATE_SOURCEMAP: 'false',
    WDS_SOCKET_HOST: 'localhost', WDS_SOCKET_PORT: '3443', WDS_SOCKET_PATH: '/ws' },
});
child.on('exit', code => { process.exitCode = code || 0; });
process.once('SIGINT', () => child.kill('SIGINT'));
process.once('SIGTERM', () => child.kill('SIGTERM'));

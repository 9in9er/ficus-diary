const path = require('path');
const { execFileSync } = require('child_process');

// Feed original modules to webpack without changing either worktree.
module.exports = function (source) {
  const { ref, paths } = this.getOptions();
  const file = path.relative(process.cwd(), this.resourcePath).split(path.sep).join('/');
  if (!paths.includes(file)) return source;
  const original = execFileSync('git', ['show', ref + ':' + file], { encoding: 'utf8' });
  return original.replace(/@import url\('https:\/\/fonts.googleapis.com[^;]+;[^\n]+/, '');
};

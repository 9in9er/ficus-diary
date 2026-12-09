// Transpile repository client modules for Node/emulator tests without creating a build artifact.
const fs = require('node:fs');
const path = require('node:path');
const ts = require('typescript');
function loadClient(entry, overrides = {}) {
  const cache = new Map();
  function load(filename) {
    if (Object.hasOwn(overrides, filename)) return overrides[filename];
    if (cache.has(filename)) return cache.get(filename).exports;
    const module = { exports: {} }; cache.set(filename, module);
    const code = ts.transpileModule(fs.readFileSync(filename, 'utf8'), { compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 } }).outputText;
    const clientRequire = name => {
      if (!name.startsWith('.')) return require(name);
      const base = path.resolve(path.dirname(filename), name);
      const target = [base, `${base}.js`, `${base}.ts`].find(file => fs.existsSync(file) && fs.statSync(file).isFile());
      if (!target) throw new Error('Missing client test module');
      return load(target);
    };
    new Function('require', 'module', 'exports', code)(clientRequire, module, module.exports);
    return module.exports;
  }
  return load(path.resolve(entry));
}
module.exports = { loadClient };

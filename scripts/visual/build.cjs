const path = require('path');
const webpack = require('webpack');
const { execFileSync } = require('child_process');
const variant = process.argv[2];
const ref = { reference: '82df200', before: '45bbcf8', sql: null, firebase: null }[variant];
if (ref === undefined) throw Error('Expected reference, before, firebase or sql');
Object.assign(process.env, { FAST_REFRESH: 'false', NODE_ENV: 'development', BABEL_ENV: 'development',
  REACT_APP_BACKEND: ['sql','before'].includes(variant) ? 'sql-local' : 'firebase' });
const config = require('react-scripts/config/webpack.config')('development');
config.entry = path.join(__dirname, 'entry.jsx');
config.output.path = path.resolve('.tools/visual7z', variant);
config.output.publicPath = '/';
config.cache = config.devtool = false;
config.resolve.plugins = [];
config.plugins = config.plugins.filter(p => !['ReactRefreshPlugin','ForkTsCheckerWebpackPlugin','ESLintWebpackPlugin','InterpolateHtmlPlugin'].includes(p.constructor.name));
const rules = config.module.rules.find(r => r.oneOf).oneOf;
const babel = rules.find(r => r.include && r.loader?.includes('babel-loader'));
babel.include = [babel.include, __dirname];
babel.options.cacheDirectory = false;
if (variant === 'reference') config.plugins.push(new webpack.NormalModuleReplacementPlugin(/sql\/Sql|contexts\/AuthContext/, path.join(__dirname, 'mock.js')));
if (ref) {
  const paths = execFileSync('git', ['diff','--name-only','--diff-filter=M',ref,'--','src'], { encoding: 'utf8' })
    .split(/\r?\n/).filter(f => f !== 'src/styles/Fonts.scss');
  config.module.rules.unshift({ test: /\.(jsx?|ts|scss|svg)$/, enforce: 'pre', loader: path.join(__dirname, 'source.cjs'), options: { ref, paths } });
}
config.plugins.push(new webpack.NormalModuleReplacementPlugin(/\/(useAuth|usePlants|usePlantPhoto|bulkCare|careHistoryService|firebase|useAuthForm)$|services\/careHistory$|^firebase\//, path.join(__dirname,'mock.js')));
webpack(config, (error, stats) => {
  if (error || stats.hasErrors()) { console.error(error || stats.toString({ all:false, errors:true })); process.exitCode = 1; }
  else console.log('Built', variant);
});

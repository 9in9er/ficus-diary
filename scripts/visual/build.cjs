const path = require('path');
const webpack = require('webpack');
const { execFileSync } = require('child_process');
const variant = process.argv[2];
if (!['reference','sql'].includes(variant)) throw Error('Expected reference or sql');
const ref = variant === 'reference' ? '1437b7ce77e84b7a1f30ff0a0d51b4674eff36ed' : null;
Object.assign(process.env, { FAST_REFRESH: 'false', NODE_ENV: 'development', BABEL_ENV: 'development' });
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
if (ref) {
  const paths = execFileSync('git', ['diff','--name-only','--diff-filter=M',ref,'--','src'], { encoding: 'utf8' })
    .split(/\r?\n/).filter(f => !['src/styles/Fonts.scss', 'src/components/PlantPhoto.jsx', 'src/contexts/AuthContext.jsx'].includes(f));
  config.module.rules.unshift({ test: /\.(jsx?|ts|scss|svg)$/, enforce: 'pre', loader: path.join(__dirname, 'source.cjs'), options: { ref, paths } });
}
config.plugins.push(new webpack.NormalModuleReplacementPlugin(/\/useAuth$/, path.join(__dirname, 'mock.js')));
webpack(config, (error, stats) => {
  if (error || stats.hasErrors()) { console.error(error || stats.toString({ all:false, errors:true })); process.exitCode = 1; }
  else console.log('Built', variant);
});

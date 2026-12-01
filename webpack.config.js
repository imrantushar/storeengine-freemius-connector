/**
 * Admin bundle, injected into StoreEngine's admin app like StoreEngine Pro's.
 *
 * Shared UI (TopBar, the `ui/` kit, hooks, helpers) is imported from the
 * StoreEngine checkout next to this plugin, and react-redux /
 * react-router-dom / formik are externalized to the globals StoreEngine's
 * bundle exposes so this bundle uses the same instances (React context is
 * module-scoped).
 */
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );
const path = require( 'path' );

const core = ( p ) => path.resolve( __dirname, '../storeengine/dev_storeengine/', p );

module.exports = {
	...defaultConfig,
	entry: {
		admin: path.resolve( __dirname, 'admin/index.js' ),
	},
	output: {
		filename: '[name].js',
		path: path.resolve( __dirname, 'assets/build' ),
	},
	externals: {
		jquery: 'jQuery',
		$: 'jQuery',
		StoreEngineGlobal: 'StoreEngineGlobal',
		'react-redux': 'StoreEngineReactRedux',
		'react-router-dom': 'StoreEngineReactRouterDOM',
		formik: 'StoreEngineFormik',
	},
	resolve: {
		...defaultConfig.resolve,
		alias: {
			...defaultConfig.resolve.alias,
			'@Containers': core( 'containers/' ),
			'@Components': core( 'components/' ),
			'@Global': core( 'global/' ),
			'@Utils': core( 'utils/' ),
			'@Redux': core( 'redux/' ),
			'@Hooks': core( 'hooks/' ),
			'@Images': path.resolve( __dirname, '../storeengine/assets/images' ),
		},
	},
};

const getWebpackConfig = require( 'newspack-scripts/config/getWebpackConfig' );
const path = require( 'path' );
const { getWebpackEntryPoints } = require( '@wordpress/scripts/utils' );

const config = getWebpackConfig( {
	entry: {
		admin: path.resolve( __dirname, 'src/admin/index.tsx' ),
		'entry-editor': path.resolve( __dirname, 'src/entry-editor/index.tsx' ),
		'breakout-editor': path.resolve( __dirname, 'src/breakout-editor/index.tsx' ),
		...getWebpackEntryPoints( 'script' )(),
	},
} );

// The shared list component imports the package's root entry, which would put a
// second copy of DataViews in the bundle, one that expects a newer
// wp.components than the site may run.
config.resolve.alias = {
	...config.resolve.alias,
	'@wordpress/dataviews$': '@wordpress/dataviews/wp',
};

// newspack-icons publishes untranspiled JSX.
config.module.rules.push( {
	test: /\.js$/,
	include: /node_modules[\\/]newspack-icons[\\/]/,
	use: {
		loader: 'babel-loader',
		options: {
			presets: [ '@babel/preset-react' ],
		},
	},
} );

module.exports = config;

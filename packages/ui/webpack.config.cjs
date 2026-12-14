/**
 * Orbit UI library build (architecture §2.1, R62d): @wordpress/scripts with WordPress's
 * React and every @wordpress/* import as externals.
 *
 * Entries index, wp/index, views/Chart/index, views/dnd/index, views/Calendar/index and
 * views/Board/index (the `calendar` and `board` chunks, which take dnd kit from `dnd`),
 * views/Timeline/index (`timeline`, also on `dnd`) and views/EditorToolbar/index
 * (`editor`), R102, views/DataTable/index
 * (the `table` chunk, R81), components/DatePicker/index (`date`) and
 * components/CommandPalette/index (`palette`), each with its .asset.php. They assign their exports to the
 * same globals the plugin uses (window.editorialOrbit.ui, .ui.wp, .uiChart, .uiDnd,
 * .uiTable), and `wp`, `chart`, `dnd` and `table` take the core from `editorialorbit-ui`
 * instead of bundling a second copy.
 * The core's CSS becomes dist/orbit-ui.css; the unlayered shield is copied on its own to
 * dist/orbit-shield.css; dist/tokens.css (from `npm run tokens`) is kept.
 *
 * The plugins compile the source themselves (config/webpack-plugin-config.cjs).
 */
const path = require( 'node:path' );
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );
const {
	COPY_PATTERNS,
	EXTERNALS,
	withOrbitUi,
} = require( './config/webpack-plugin-config.cjs' );

const CopyWebpackPlugin = require(
	require.resolve( 'copy-webpack-plugin', {
		paths: [
			path.dirname(
				require.resolve( '@wordpress/scripts/package.json' )
			),
		],
	} )
);

const SRC = path.resolve( __dirname, 'src' );

const entry = ( file, request ) => ( {
	import: path.join( SRC, file ),
	library: { name: EXTERNALS[ request ], type: 'assign-properties' },
} );

const config = withOrbitUi( {
	...defaultConfig,
	entry: {
		index: entry( 'index.ts', '@editorialorbit/ui' ),
		'wp/index': entry( 'wp/index.ts', '@editorialorbit/ui/wp' ),
		'views/Chart/index': entry(
			'views/Chart/index.ts',
			'@editorialorbit/ui/chart'
		),
		'views/dnd/index': entry(
			'views/dnd/index.ts',
			'@editorialorbit/ui/dnd'
		),
		'views/Calendar/index': entry(
			'views/Calendar/index.ts',
			'@editorialorbit/ui/calendar'
		),
		'views/Board/index': entry(
			'views/Board/index.ts',
			'@editorialorbit/ui/board'
		),
		'views/Timeline/index': entry(
			'views/Timeline/index.ts',
			'@editorialorbit/ui/timeline'
		),
		'views/EditorToolbar/index': entry(
			'views/EditorToolbar/index.ts',
			'@editorialorbit/ui/editor'
		),
		'views/DataTable/index': entry(
			'views/DataTable/index.ts',
			'@editorialorbit/ui/table'
		),
		'components/DatePicker/index': entry(
			'components/DatePicker/index.ts',
			'@editorialorbit/ui/date'
		),
		'components/CommandPalette/index': entry(
			'components/CommandPalette/index.ts',
			'@editorialorbit/ui/palette'
		),
		'components/FilterBar/index': entry(
			'components/FilterBar/index.ts',
			'@editorialorbit/ui/filters'
		),
		'components/CommentThread/index': entry(
			'components/CommentThread/index.ts',
			'@editorialorbit/ui/comments'
		),
	},
	output: {
		...defaultConfig.output,
		path: path.resolve( __dirname, 'dist' ),
		// tokens.css is written by `npm run tokens` before webpack runs.
		clean: { keep: /^tokens\.css$/ },
	},
} );

module.exports = {
	...config,
	plugins: [
		...config.plugins.map( ( plugin ) => {
			if (
				plugin &&
				plugin.constructor.name === 'MiniCssExtractPlugin'
			) {
				const Plugin = plugin.constructor;
				return new Plugin( {
					filename: ( { chunk } ) =>
						chunk.name === 'index' ? 'orbit-ui.css' : '[name].css',
				} );
			}
			return plugin;
		} ),
		new CopyWebpackPlugin( { patterns: [ COPY_PATTERNS[ 0 ] ] } ),
	],
};

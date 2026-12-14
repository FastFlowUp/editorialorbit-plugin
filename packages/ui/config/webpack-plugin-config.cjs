/**
 * Orbit UI in the plugins' wp-scripts builds (architecture §2.2, EO-DS-014).
 *
 * Free compiles Orbit UI once into the shared script handle `editorialorbit-ui`
 * (entry `assets/src/orbit-ui/`). Every other entry treats
 * `@editorialorbit/ui` (and `/wp`, `/chart`, `/dnd`, `/calendar`, `/board`, `/timeline`, `/editor`, `/table`,
 * `/date`, `/palette`, `/filters`, `/comments`) as an external, so a page never
 * loads two copies and each `<entry>.asset.php` lists the Orbit UI handle it needs.
 *
 *   // editorialorbit/webpack.config.js: the plugin also compiles the library itself
 *   module.exports = withOrbitUi( { ...defaultConfig, entry }, { compileFrom: SOURCE + '/orbit-ui' } );
 */
const fs = require( 'node:fs' );
const path = require( 'node:path' );

const PACKAGE_ROOT = path.resolve( __dirname, '..' );
const SRC = path.join( PACKAGE_ROOT, 'src' );

/** Request → global, for the Dependency Extraction Webpack Plugin. */
const EXTERNALS = {
	'@editorialorbit/ui': [ 'editorialOrbit', 'ui' ],
	'@editorialorbit/ui/wp': [ 'editorialOrbit', 'ui', 'wp' ],
	'@editorialorbit/ui/chart': [ 'editorialOrbit', 'uiChart' ],
	'@editorialorbit/ui/dnd': [ 'editorialOrbit', 'uiDnd' ],
	'@editorialorbit/ui/calendar': [ 'editorialOrbit', 'uiCalendar' ],
	'@editorialorbit/ui/board': [ 'editorialOrbit', 'uiBoard' ],
	'@editorialorbit/ui/timeline': [ 'editorialOrbit', 'uiTimeline' ],
	'@editorialorbit/ui/editor': [ 'editorialOrbit', 'uiEditor' ],
	'@editorialorbit/ui/table': [ 'editorialOrbit', 'uiTable' ],
	'@editorialorbit/ui/date': [ 'editorialOrbit', 'uiDate' ],
	'@editorialorbit/ui/palette': [ 'editorialOrbit', 'uiPalette' ],
	'@editorialorbit/ui/filters': [ 'editorialOrbit', 'uiFilters' ],
	'@editorialorbit/ui/comments': [ 'editorialOrbit', 'uiComments' ],
};

/** Request → WordPress script handle (registered by Free's AssetLoader). */
const HANDLES = {
	'@editorialorbit/ui': 'editorialorbit-ui',
	'@editorialorbit/ui/wp': 'editorialorbit-ui',
	'@editorialorbit/ui/chart': 'editorialorbit-ui-chart',
	'@editorialorbit/ui/dnd': 'editorialorbit-ui-dnd',
	'@editorialorbit/ui/calendar': 'editorialorbit-ui-calendar',
	'@editorialorbit/ui/board': 'editorialorbit-ui-board',
	'@editorialorbit/ui/timeline': 'editorialorbit-ui-timeline',
	'@editorialorbit/ui/editor': 'editorialorbit-ui-editor',
	'@editorialorbit/ui/table': 'editorialorbit-ui-table',
	'@editorialorbit/ui/date': 'editorialorbit-ui-date',
	'@editorialorbit/ui/palette': 'editorialorbit-ui-palette',
	'@editorialorbit/ui/filters': 'editorialorbit-ui-filters',
	'@editorialorbit/ui/comments': 'editorialorbit-ui-comments',
};

/** Request → package source, for the one build that compiles Orbit UI (Free). */
const SOURCES = {
	'@editorialorbit/ui': path.join( SRC, 'index.ts' ),
	'@editorialorbit/ui/wp': path.join( SRC, 'wp/index.ts' ),
	'@editorialorbit/ui/chart': path.join( SRC, 'views/Chart/index.ts' ),
	'@editorialorbit/ui/dnd': path.join( SRC, 'views/dnd/index.ts' ),
	'@editorialorbit/ui/calendar': path.join( SRC, 'views/Calendar/index.ts' ),
	'@editorialorbit/ui/board': path.join( SRC, 'views/Board/index.ts' ),
	'@editorialorbit/ui/timeline': path.join( SRC, 'views/Timeline/index.ts' ),
	'@editorialorbit/ui/editor': path.join(
		SRC,
		'views/EditorToolbar/index.ts'
	),
	'@editorialorbit/ui/table': path.join( SRC, 'views/DataTable/index.ts' ),
	'@editorialorbit/ui/date': path.join(
		SRC,
		'components/DatePicker/index.ts'
	),
	'@editorialorbit/ui/palette': path.join(
		SRC,
		'components/CommandPalette/index.ts'
	),
	'@editorialorbit/ui/filters': path.join(
		SRC,
		'components/FilterBar/index.ts'
	),
	'@editorialorbit/ui/comments': path.join(
		SRC,
		'components/CommentThread/index.ts'
	),
};

function requestToExternal( request ) {
	return EXTERNALS[ request ];
}

function requestToHandle( request ) {
	return HANDLES[ request ];
}

/** Files the Free build copies next to its bundles. */
const COPY_PATTERNS = [
	// The unlayered shield, its own stylesheet (handle editorialorbit-ui-shield).
	{
		from: path.join( SRC, 'styles/shield.css' ),
		to: 'orbit-shield.css',
		transform: ( content ) => minifyCss( content.toString() ),
	},
	// Tokens for server-rendered surfaces without React (architecture §7).
	{
		from: path.join( PACKAGE_ROOT, 'dist/tokens.css' ),
		to: 'orbit-tokens.css',
	},
	// Token values for PHP (email colours, admin colour scheme).
	{
		from: path.join( PACKAGE_ROOT, 'php/tokens.php' ),
		to: 'orbit-tokens.php',
	},
];

/**
 * Strips comments and collapses whitespace; enough for the one-rule shield.
 */
function minifyCss( css ) {
	return (
		css
			.replace( /\/\*[\s\S]*?\*\//g, '' )
			.replace( /\s+/g, ' ' )
			.replace( /\s*([{};,])\s*/g, '$1' )
			.replace( /;}/g, '}' )
			.trim() + '\n'
	);
}

const isInside = ( dir, parent ) =>
	Boolean( dir ) && ( dir === parent || dir.startsWith( parent + path.sep ) );

/**
 * Wraps a wp-scripts webpack config so Orbit UI is an external everywhere except where
 * the library itself is compiled.
 *
 * With `compileFrom` (Free only), requests made from that folder (the `orbit-ui`
 * entries) and from the package's `src/wp/` (bundled into the same `orbit-ui.js`) are
 * compiled from the package source instead, and the build gains the `orbit-ui-chart`,
 * `orbit-ui-dnd`, `orbit-ui-calendar`, `orbit-ui-board`, `orbit-ui-timeline`, `orbit-ui-editor`,
 * `orbit-ui-table`, `orbit-ui-date`, `orbit-ui-palette`, `orbit-ui-filters` and `orbit-ui-comments` entries and copies `orbit-shield.css`, `orbit-tokens.css` and
 * `orbit-tokens.php` into the output folder.
 *
 * @param {import('webpack').Configuration} config  A wp-scripts webpack config.
 * @param {{ compileFrom?: string }}        options Folder of Free's `orbit-ui` entries.
 * @return {import('webpack').Configuration} The wrapped config.
 */
function withOrbitUi( config, { compileFrom } = {} ) {
	const compileContexts = compileFrom
		? [ path.resolve( compileFrom ), path.join( SRC, 'wp' ) ]
		: [];

	const plugins = ( config.plugins || [] ).map( ( plugin ) => {
		if (
			! plugin ||
			plugin.constructor.name !== 'DependencyExtractionWebpackPlugin'
		) {
			return plugin;
		}
		// Same class as wp-scripts' copy; only the externals decision changes.
		const Base = plugin.constructor;
		class DependencyExtractionWebpackPlugin extends Base {
			externalizeWpDeps( data, callback ) {
				if (
					EXTERNALS[ data.request ] &&
					compileContexts.some( ( dir ) =>
						isInside( data.context, dir )
					)
				) {
					return callback();
				}
				return super.externalizeWpDeps( data, callback );
			}
		}
		return new DependencyExtractionWebpackPlugin( {
			...( plugin.options || {} ),
			requestToExternal,
			requestToHandle,
		} );
	} );

	if ( ! compileFrom ) {
		return { ...config, plugins };
	}

	const CopyWebpackPlugin = require(
		require.resolve( 'copy-webpack-plugin', {
			paths: [
				path.dirname(
					require.resolve( '@wordpress/scripts/package.json' )
				),
			],
		} )
	);

	const extraEntries = {};
	for ( const name of [
		'chart',
		'dnd',
		'calendar',
		'board',
		'timeline',
		'editor',
		'table',
		'date',
		'palette',
		'filters',
		'comments',
	] ) {
		const file = path.join( compileFrom, `${ name }.js` );
		if ( fs.existsSync( file ) ) {
			extraEntries[ `orbit-ui-${ name }` ] = file;
		}
	}

	const alias = Object.fromEntries(
		Object.entries( SOURCES ).map( ( [ request, file ] ) => [
			`${ request }$`,
			file,
		] )
	);

	return {
		...config,
		entry: { ...config.entry, ...extraEntries },
		resolve: {
			...config.resolve,
			alias: { ...( config.resolve && config.resolve.alias ), ...alias },
		},
		plugins: [
			...plugins,
			new CopyWebpackPlugin( { patterns: COPY_PATTERNS } ),
		],
	};
}

module.exports = {
	EXTERNALS,
	HANDLES,
	SOURCES,
	COPY_PATTERNS,
	requestToExternal,
	requestToHandle,
	withOrbitUi,
	minifyCss,
};

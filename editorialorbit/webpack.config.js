/**
 * One bundle per screen.
 *
 * Every folder in assets/src with an index.js becomes its own entry, so a
 * screen loads only its own code (EO-CORE-006). `common` is shared code,
 * imported by the others, never an entry of its own.
 *
 * @see docs/03-architecture/codebase.md §5
 */
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );

const SOURCE = path.resolve( __dirname, 'assets/src' );

const entry = Object.fromEntries(
	fs
		.readdirSync( SOURCE, { withFileTypes: true } )
		.filter(
			( dirent ) => dirent.isDirectory() && dirent.name !== 'common'
		)
		.filter( ( dirent ) =>
			fs.existsSync( path.join( SOURCE, dirent.name, 'index.js' ) )
		)
		.map( ( dirent ) => [
			dirent.name,
			path.join( SOURCE, dirent.name, 'index.js' ),
		] )
);

/*
 * Orbit UI (architecture §2.2, EO-DS-014): `@editorialorbit/ui` (and `/wp`, `/chart`,
 * `/dnd`) is an external for every entry (`requestToExternal` → window.editorialOrbit.ui,
 * handle `editorialorbit-ui`), except the `orbit-ui` entries, which compile the library
 * once into build/orbit-ui.js, orbit-ui-chart.js and orbit-ui-dnd.js and copy
 * orbit-shield.css, orbit-tokens.css and orbit-tokens.php next to them.
 */
const { withOrbitUi } = require( '@editorialorbit/ui/webpack' );

// Each entry's lazy chunks, listed in its .asset.php for their translations (R253).
const ChunkMapPlugin = require( './webpack.chunk-map.js' );

/*
 * The EditorialOrbit editor (M1-T79): our editor code is the lazy `editor` chunk
 * (build/editor.js) and Tiptap, ProseMirror and their helpers sit beside it in
 * build/editor-vendor.js instead of a numbered vendor chunk. Both load only when the task
 * page's Write tab opens, and `npm run size` checks the vendor chunk under its own budget.
 */
const EDITOR_VENDORS =
	/[\\/]node_modules[\\/](@tiptap|prosemirror-[a-z-]+|linkifyjs|orderedmap|rope-sequence|w3c-keyname)[\\/]/;

/*
 * The pdf.js worker for the campaign brief viewer (R219), found through
 * `new URL( …, import.meta.url )` in campaign-brief/pdfjs.js. It ships as `.mjs`;
 * we emit it as `.js` so every server sends it with a JavaScript MIME type
 * (a module worker is refused otherwise). Not in the size budgets: it runs off the
 * main thread and loads only when someone opens a PDF brief.
 */
const pdfWorker = {
	test: /pdfjs-dist[\\/]build[\\/]pdf\.worker(\.min)?\.mjs$/,
	type: 'asset/resource',
	generator: { filename: 'campaign-brief-pdf.worker.[contenthash:8].js' },
};

/*
 * The SEO and readability analysis worker (EO-WF-033, M3-T37, R475): `yoastseo` runs in a
 * Web Worker built by its own config, without the WordPress externals (a worker has no
 * `window.wp`), into build/seo-analysis/. Each language's Researcher is a chunk of its own.
 * The main build keeps that folder when it cleans build/.
 */
const SEO_WORKER_DIR = 'seo-analysis';
const seoWorker = {
	name: 'seo-analysis-worker',
	mode: defaultConfig.mode,
	devtool: defaultConfig.mode === 'production' ? false : 'source-map',
	target: 'webworker',
	entry: {
		worker: path.join( SOURCE, 'task/write/seo-analysis/worker.js' ),
	},
	output: {
		path: path.join( defaultConfig.output.path, SEO_WORKER_DIR ),
		filename: '[name].js',
		chunkFilename: '[name].[contenthash:8].js',
		publicPath: 'auto',
		clean: true,
	},
	module: {
		rules: defaultConfig.module.rules.filter( ( rule ) =>
			String( rule.test ).includes( 'sx?$' )
		),
	},
	// WordPress ships lodash: core-lodash.js loads that copy into the worker (R1003).
	externals: { lodash: 'self._' },
	resolve: {
		...defaultConfig.resolve,
		// htmlparser2 3 (used by yoastseo) needs Node's `events` and `buffer`.
		fallback: {
			events: require.resolve( 'events/' ),
			buffer: require.resolve( 'buffer/' ),
			stream: false,
		},
	},
	plugins: [
		{
			apply: ( compiler ) =>
				new compiler.webpack.ProvidePlugin( {
					Buffer: [ 'buffer', 'Buffer' ],
				} ).apply( compiler ),
		},
	],
	optimization: {
		minimize: defaultConfig.mode === 'production',
		minimizer: defaultConfig.optimization.minimizer,
	},
	performance: { hints: false },
};

const mainConfig = withOrbitUi(
	{
		...defaultConfig,
		entry,
		output: {
			...defaultConfig.output,
			clean: {
				keep: new RegExp( `^(fonts|images|${ SEO_WORKER_DIR })\\/` ),
			},
		},
		plugins: [ ...defaultConfig.plugins, new ChunkMapPlugin() ],
		module: {
			...defaultConfig.module,
			rules: [ ...defaultConfig.module.rules, pdfWorker ],
		},
		optimization: {
			...defaultConfig.optimization,
			// Several entries run on one screen (Settings loads its section, the
			// templates host and others) and share one chunk-loading global, so a
			// shared module pushed by one entry's lazy chunk replaces another
			// entry's copy. Per-entry tree shaking and export mangling gave the
			// copies different export names ("(0, s.xP) is not a function" on
			// Settings › Import & export); one global view keeps them identical.
			usedExports: 'global',
			splitChunks: {
				...defaultConfig.optimization.splitChunks,
				cacheGroups: {
					...defaultConfig.optimization.splitChunks.cacheGroups,
					editor: {
						test: EDITOR_VENDORS,
						name: 'editor-vendor',
						chunks: 'async',
						enforce: true,
						priority: 20,
					},
				},
			},
		},
	},
	{ compileFrom: path.join( SOURCE, 'orbit-ui' ) }
);

module.exports = [ mainConfig, seoWorker ];

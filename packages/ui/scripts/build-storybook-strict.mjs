/**
 * `npm run build-storybook:strict`: builds the static Storybook and fails when the build
 * printed any warning (TC-DS-011c: "Build has no warnings"). CI's ui-a11y job builds
 * with it, so the axe run and the uploaded `storybook-static` artifact come from a
 * warning-free build. Deploying that artifact stays an owner step (R265).
 */
import { spawn } from 'node:child_process';
import { resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

/** Lines Storybook, webpack and loaders print for a warning. */
const WARNING_LINE = [
	// Storybook's logger: "WARN …".
	/^\s*WARN\b/,
	// webpack stats: "WARNING in ./src/…", "WARNING in asset size limit …".
	/^\s*WARNING\b/,
	// webpack's summary: "compiled with 2 warnings".
	/compiled with \d+ warnings?/i,
	// Node deprecations and experimental warnings.
	/\(node:\d+\) \w*Warning:/,
];

/**
 * The warning lines in a build log.
 *
 * @param {string} log Everything the build printed (stdout and stderr).
 * @return {string[]} The lines that are warnings, trimmed.
 */
export function warningsIn( log ) {
	return log
		.split( /\r?\n/ )
		.map( ( line ) =>
			// eslint-disable-next-line no-control-regex -- strips ANSI colours.
			line.replace( /\u001b\[[0-9;]*m/g, '' ).trimEnd()
		)
		.filter( ( line ) =>
			WARNING_LINE.some( ( pattern ) => pattern.test( line ) )
		)
		.map( ( line ) => line.trim() );
}

async function main() {
	const packageRoot = resolve(
		fileURLToPath( new URL( '..', import.meta.url ) )
	);
	let log = '';
	// No colours in the log. FORCE_COLOR (set in CI) goes too: with both set, Node prints
	// a warning of its own about NO_COLOR being ignored.
	const { FORCE_COLOR, ...env } = process.env;
	const child = spawn( 'npm', [ 'run', 'build-storybook' ], {
		cwd: packageRoot,
		env: { ...env, NO_COLOR: '1' },
	} );
	for ( const stream of [ child.stdout, child.stderr ] ) {
		stream.on( 'data', ( chunk ) => {
			log += chunk;
			process.stdout.write( chunk );
		} );
	}
	const status = await new Promise( ( done ) => child.on( 'close', done ) );
	if ( status !== 0 ) {
		process.exit( status ?? 1 );
	}
	const warnings = warningsIn( log );
	if ( warnings.length > 0 ) {
		console.error(
			`\nThe Storybook build printed ${ warnings.length } warning(s) (TC-DS-011c):\n` +
				warnings.map( ( line ) => `  ${ line }` ).join( '\n' )
		);
		process.exit( 1 );
	}
	console.log( '\nStorybook built with no warnings.' );
}

if ( process.argv[ 1 ] === fileURLToPath( import.meta.url ) ) {
	await main();
}

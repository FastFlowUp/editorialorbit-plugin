/**
 * Serves the static Storybook (storybook-static/) for the Playwright a11y and visual
 * runs: `node scripts/serve-storybook.mjs [port]` (default 6006). No dependencies, so it
 * runs the same on a laptop, in CI and in the Playwright Docker image.
 */
import { createReadStream, existsSync, statSync } from 'node:fs';
import { createServer } from 'node:http';
import { extname, join, normalize, resolve, sep } from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = resolve(
	fileURLToPath( new URL( '..', import.meta.url ) ),
	'storybook-static'
);
const PORT = Number( process.argv[ 2 ] ?? process.env.STORYBOOK_PORT ?? 6006 );

const TYPES = {
	'.html': 'text/html; charset=utf-8',
	'.js': 'text/javascript; charset=utf-8',
	'.mjs': 'text/javascript; charset=utf-8',
	'.css': 'text/css; charset=utf-8',
	'.json': 'application/json; charset=utf-8',
	'.svg': 'image/svg+xml',
	'.png': 'image/png',
	'.ico': 'image/x-icon',
	'.woff2': 'font/woff2',
	'.woff': 'font/woff',
	'.map': 'application/json; charset=utf-8',
};

if ( ! existsSync( join( ROOT, 'index.json' ) ) ) {
	console.error(
		'storybook-static/index.json is missing: run `npm run build-storybook -w @editorialorbit/ui` first.'
	);
	process.exit( 1 );
}

createServer( ( request, response ) => {
	const url = new URL( request.url ?? '/', 'http://localhost' );
	let path = normalize( join( ROOT, decodeURIComponent( url.pathname ) ) );
	if ( path !== ROOT && ! path.startsWith( ROOT + sep ) ) {
		response.writeHead( 403 ).end();
		return;
	}
	if ( existsSync( path ) && statSync( path ).isDirectory() ) {
		path = join( path, 'index.html' );
	}
	if ( ! existsSync( path ) ) {
		response.writeHead( 404 ).end( 'Not found' );
		return;
	}
	response.writeHead( 200, {
		'Content-Type': TYPES[ extname( path ) ] ?? 'application/octet-stream',
		'Cache-Control': 'no-store',
	} );
	createReadStream( path ).pipe( response );
} ).listen( PORT, () => {
	console.log( `Orbit UI Storybook on http://localhost:${ PORT }` );
} );

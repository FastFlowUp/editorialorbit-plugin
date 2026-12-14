/**
 * Runs the visual tests inside the official Playwright Docker image, whose tag matches
 * the installed @playwright/test, so baselines are identical on every machine and in CI
 * (EO-DS-012). `npm run visual` compares; `npm run visual:update` rewrites the baselines.
 * Extra arguments go to `playwright test` (e.g. `-- --grep button`).
 *
 * The repository is mounted at /work; node_modules come from the host (Linux x64).
 */
import { spawnSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire( import.meta.url );
const { version } = require( '@playwright/test/package.json' );
const PACKAGE_ROOT = resolve(
	fileURLToPath( new URL( '..', import.meta.url ) )
);
const REPO_ROOT = resolve( PACKAGE_ROOT, '../..' );
const image = `mcr.microsoft.com/playwright:v${ version }-noble`;

const build = spawnSync( 'npm', [ 'run', 'build-storybook' ], {
	cwd: PACKAGE_ROOT,
	stdio: 'inherit',
} );
if ( build.status !== 0 ) {
	process.exit( build.status ?? 1 );
}

const args = [
	'run',
	'--rm',
	'--ipc=host',
	'--user',
	`${ process.getuid?.() ?? 1000 }:${ process.getgid?.() ?? 1000 }`,
	'-e',
	'CI',
	'-e',
	'VISUAL_SNAPSHOT_DIR',
	'-e',
	'HOME=/tmp',
	'-v',
	`${ REPO_ROOT }:/work`,
	'-w',
	'/work/packages/ui',
	image,
	'npx',
	'playwright',
	'test',
	'-c',
	'tests/visual/playwright.config.ts',
	...process.argv.slice( 2 ),
];

console.log( `docker ${ args.join( ' ' ) }` );
const run = spawnSync( 'docker', args, { stdio: 'inherit' } );
process.exit( run.status ?? 1 );

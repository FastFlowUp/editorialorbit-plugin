/**
 * @jest-environment node
 *
 * Bundle budgets catch a heavy dependency (EO-DS-014, `.size-limit.cjs`).
 *
 * Needs the plugin build (`npm run build` at the repository root). Without it the test is
 * skipped, unless `EORB_REQUIRE_BUILD=1` (CI's ui-size job, which builds first).
 *
 * @covers TC-DS-014b A 30 KB dependency added to orbit-ui.js makes `size-limit` fail,
 *                    naming the bundle, its size and the budget
 */
import { spawnSync } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import {
	copyFileSync,
	existsSync,
	mkdtempSync,
	readFileSync,
	rmSync,
	writeFileSync,
	appendFileSync,
} from 'node:fs';
import { dirname, join, resolve } from 'node:path';

const PACKAGE_ROOT = resolve( __dirname, '../..' );
const ORBIT_UI = resolve(
	PACKAGE_ROOT,
	'../../editorialorbit/build/orbit-ui.js'
);
const BUILT = existsSync( ORBIT_UI );
// The package's exports hide bin.js; it sits next to package.json.
const SIZE_LIMIT = join(
	dirname( require.resolve( 'size-limit/package.json' ) ),
	'bin.js'
);

if ( ! BUILT && process.env.EORB_REQUIRE_BUILD ) {
	throw new Error( `No build at ${ ORBIT_UI }: run npm run build first.` );
}

interface Budget {
	name: string;
	path: string;
	limit: string;
	gzip: boolean;
}

// eslint-disable-next-line @typescript-eslint/no-var-requires
const budgets: Budget[] = require( '../../.size-limit.cjs' );

/**
 * Runs size-limit on budgets from `.size-limit.cjs` (several, so it names each bundle as
 * in CI) in a scratch project inside the package, so `@size-limit/file` resolves.
 *
 * @param checks Budgets as `.size-limit.cjs` has them, paths possibly swapped.
 */
function sizeLimit( checks: Budget[] ) {
	const dir = mkdtempSync( join( PACKAGE_ROOT, '.size-budget-' ) );
	try {
		writeFileSync(
			join( dir, 'package.json' ),
			JSON.stringify( {
				name: 'size-budget-check',
				private: true,
				devDependencies: { '@size-limit/file': '*', 'size-limit': '*' },
			} )
		);
		writeFileSync(
			join( dir, '.size-limit.json' ),
			JSON.stringify( checks )
		);
		const run = spawnSync( process.execPath, [ SIZE_LIMIT ], {
			cwd: dir,
			encoding: 'utf8',
			env: { ...process.env, NO_COLOR: '1', FORCE_COLOR: '0' },
		} );
		return {
			status: run.status,
			output: `${ run.stdout }\n${ run.stderr }`,
		};
	} finally {
		rmSync( dir, { recursive: true, force: true } );
	}
}

( BUILT ? describe : describe.skip )( 'Bundle budgets', () => {
	const budget = budgets.find( ( entry ) => entry.name === 'orbit-ui.js' );
	const css = budgets.find( ( entry ) => entry.name === 'orbit-ui.css' );

	it( 'has a gzip budget for orbit-ui.js', () => {
		expect( budget ).toMatchObject( { gzip: true } );
		expect( budget?.path ).toBe( ORBIT_UI );
	} );

	it( 'fails with the bundle, its size and the budget when a 30 KB dependency lands (TC-DS-014b)', () => {
		const scratch = mkdtempSync( join( PACKAGE_ROOT, '.size-bundle-' ) );
		try {
			const bloated = join( scratch, 'orbit-ui.js' );
			copyFileSync( ORBIT_UI, bloated );
			// 30 KB of random bytes: gzip can't shrink them, so the gzipped bundle
			// grows by at least 30 KB, like a real dependency would.
			appendFileSync(
				bloated,
				`\nwindow.__eorbHeavyDependency = "${ randomBytes(
					30 * 1024
				).toString( 'base64' ) }";\n`
			);
			const shipped = sizeLimit( [ budget!, css! ] );
			expect( shipped.status ).toBe( 0 );

			const result = sizeLimit( [ { ...budget!, path: bloated }, css! ] );
			expect( result.status ).not.toBe( 0 );
			// The failing block names orbit-ui.js with its size and its budget.
			expect( result.output ).toMatch(
				/orbit-ui\.js\s+Package size limit has exceeded by [\d.]+ kB\s+Size limit:\s+125 kB\s+Size:\s+[\d.]+ kB gzipped/
			);
			// The shipped file is untouched.
			expect( readFileSync( ORBIT_UI ).length ).toBeLessThan(
				readFileSync( bloated ).length
			);
		} finally {
			rmSync( scratch, { recursive: true, force: true } );
		}
	}, 60_000 );
} );

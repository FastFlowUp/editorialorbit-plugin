/**
 * @jest-environment node
 *
 * The `ver` of the `editorialorbit-ui` handles (EO-DS-014): AssetLoader passes the
 * `version` of `build/<entry>.asset.php` (PHP: tests/php/Integration/Core/Admin/
 * AssetVersionTest.php). This checks where that version comes from: a hash of exactly
 * the files the entry ships, so two builds of the same commit (same bytes) get the same
 * `ver`, and a release whose bundle changed by one byte gets a new one.
 *
 * Needs the plugin build (`npm run build` at the repository root). Without it the test is
 * skipped, unless `EORB_REQUIRE_BUILD=1` (CI's ui-size job, which builds first).
 *
 * @covers TC-DS-014e `ver` is the hash of the shipped files: stable between builds of the
 *                    same commit, new whenever a release changes the bundle
 */
import { execFileSync } from 'node:child_process';
import { existsSync, readFileSync, readdirSync } from 'node:fs';
import { resolve } from 'node:path';

// webpack comes with @wordpress/scripts; its md4 is the hash the build uses.
// eslint-disable-next-line @typescript-eslint/no-var-requires, import/no-extraneous-dependencies
const { createHash } = require( 'webpack' ).util;

const BUILD = resolve( __dirname, '../../../../editorialorbit/build' );
const BUILT = existsSync( resolve( BUILD, 'orbit-ui.asset.php' ) );

if ( ! BUILT && process.env.EORB_REQUIRE_BUILD ) {
	throw new Error( `No build in ${ BUILD }: run npm run build first.` );
}

/** The Orbit UI entries AssetLoader registers as `editorialorbit-ui*` handles. */
const ENTRIES = [ 'orbit-ui', 'orbit-ui-chart', 'orbit-ui-dnd' ];

/** `version` of `<entry>.asset.php`, read with PHP when it's there, else parsed. */
function assetVersion( entry: string ): string {
	const file = resolve( BUILD, `${ entry }.asset.php` );
	try {
		return execFileSync(
			'php',
			[ '-r', `echo ( include $argv[1] )['version'];`, file ],
			{ encoding: 'utf8' }
		);
	} catch {
		const match = readFileSync( file, 'utf8' ).match(
			/'version'\s*=>\s*'([^']+)'/
		);
		return match ? match[ 1 ] : '';
	}
}

/**
 * The files an entry ships: its script and the stylesheets extracted next to it.
 *
 * @param entry Entry name.
 */
function shippedFiles( entry: string ): string[] {
	return readdirSync( BUILD )
		.filter( ( file ) =>
			[
				`${ entry }.js`,
				`${ entry }.css`,
				`${ entry }-rtl.css`,
			].includes( file )
		)
		.sort();
}

/**
 * What the dependency extraction plugin computes: webpack's hash function (md4 under
 * wp-scripts), over the sorted files, hex, 20 characters.
 *
 * @param files File names in the build folder.
 * @param extra Bytes appended to the last file (a changed release).
 */
function hashOf( files: string[], extra = '' ): string {
	const hash = createHash( 'md4' );
	files.forEach( ( file, index ) => {
		hash.update( readFileSync( resolve( BUILD, file ) ) );
		if ( extra && index === files.length - 1 ) {
			hash.update( extra );
		}
	} );
	return hash.digest( 'hex' ).slice( 0, 20 );
}

( BUILT ? describe : describe.skip )( 'Orbit UI handle versions', () => {
	it.each( ENTRIES )(
		'%s: ver is the hash of the files it ships (TC-DS-014e)',
		( entry ) => {
			const files = shippedFiles( entry );
			expect( files ).toContain( `${ entry }.js` );
			const version = assetVersion( entry );
			expect( version ).toMatch( /^[0-9a-f]{20}$/ );
			// Same bytes (a second build of the same commit): the same ver.
			expect( hashOf( files ) ).toBe( version );
			// A release that changes the bundle: a new ver, so browsers fetch it again.
			expect( hashOf( files, '/* next release */' ) ).not.toBe( version );
		}
	);

	it( 'keeps the build free of per-build values that would change ver on every build', () => {
		const script = readFileSync( resolve( BUILD, 'orbit-ui.js' ), 'utf8' );
		// No build time or absolute build path baked into the bundle.
		expect( script ).not.toMatch( /\b20\d\d-\d\d-\d\dT\d\d:\d\d/ );
		expect( script ).not.toContain( resolve( BUILD, '../..' ) );
	} );
} );

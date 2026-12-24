/**
 * @jest-environment node
 *
 * build-storybook:strict (scripts/build-storybook-strict.mjs).
 *
 * @covers TC-DS-011c (unit part) A Storybook build that prints a warning fails, listing it;
 *                    CI's ui-a11y job builds with it (the publish step is the owner's, R265)
 */
import { spawnSync } from 'node:child_process';
import { join, resolve } from 'node:path';

const PACKAGE_ROOT = resolve( __dirname, '../..' );
const SCRIPT = join( PACKAGE_ROOT, 'scripts/build-storybook-strict.mjs' );

function warningsIn( log: string ): string[] {
	const result = spawnSync(
		process.execPath,
		[
			'--input-type=module',
			'-e',
			`import { warningsIn } from ${ JSON.stringify(
				SCRIPT
			) }; process.stdout.write( JSON.stringify( warningsIn( ${ JSON.stringify(
				log
			) } ) ) );`,
		],
		{ cwd: PACKAGE_ROOT, encoding: 'utf8' }
	);
	if ( result.status !== 0 ) {
		throw new Error( result.stderr );
	}
	return JSON.parse( result.stdout );
}

describe( 'build-storybook:strict', () => {
	it( 'finds Storybook, webpack and Node warnings', () => {
		expect(
			warningsIn(
				[
					'info => Building preview..',
					'\u001b[33mWARN\u001b[39m No story files found for the specified pattern: src/**/*.mdx',
					'WARNING in ./src/views/Chart/Chart.tsx 12:0-20',
					'webpack compiled with 2 warnings',
					'(node:4242) DeprecationWarning: fs.Stats constructor is deprecated.',
					'info => Output directory: storybook-static',
				].join( '\n' )
			)
		).toEqual( [
			'WARN No story files found for the specified pattern: src/**/*.mdx',
			'WARNING in ./src/views/Chart/Chart.tsx 12:0-20',
			'webpack compiled with 2 warnings',
			'(node:4242) DeprecationWarning: fs.Stats constructor is deprecated.',
		] );
	} );

	it( 'passes a clean build log', () => {
		expect(
			warningsIn(
				[
					'@storybook/core v8',
					'info => Cleaning outputDir: storybook-static',
					'info => Building preview..',
					'info Addon-docs: using MDX3',
					'info => Preview built (42 s)',
					'info => Output directory: storybook-static',
					// Words that only contain "warn" are not warnings.
					'info Found 12 stories in Warning/Warning.stories.tsx',
				].join( '\n' )
			)
		).toEqual( [] );
	} );
} );

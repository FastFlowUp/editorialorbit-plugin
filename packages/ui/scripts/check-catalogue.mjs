/**
 * check:catalogue (EO-DS-011, TC-DS-011, TC-DS-011b, TC-DS-011d; CI ui-catalogue).
 *
 * For every component page in docs/02-design/design-system/components/:
 *   1. the wiki catalogue (docs/02-design/mockups.html) has a `#ds-<file>` section that
 *      links back to the page;
 *   2. once the component is built (src/{primitives,components,views}/<Name>/<Name>.tsx):
 *      - it has <Name>.stories.tsx with one story per state on the page that applies
 *        (a "States" row whose look isn't "Not applicable"), named after the state;
 *      - one story per variant (`Primary`, `DangerSecondary` …; `default` is covered by
 *        `Default`) and per size (`SizeSm`, `SizeMd` …);
 *      - every prop declared on `<Name>Props` is on the page's Props table (TC-DS-011d).
 * And every built component folder has a page (no code without a spec).
 *
 * Components whose page exists but whose code doesn't yet are reported as pending with
 * the task that builds them (README §3) and don't fail the check, unless `--strict`
 * (use it once M1-T131 lands and every page is built).
 *
 *   node scripts/check-catalogue.mjs [--strict] [--json]
 */
import { existsSync, readFileSync, readdirSync } from 'node:fs';
import { basename, join, relative, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import ts from 'typescript';

const PACKAGE_ROOT = resolve(
	fileURLToPath( new URL( '..', import.meta.url ) )
);
const REPO_ROOT = resolve( PACKAGE_ROOT, '../..' );
const DESIGN = join( REPO_ROOT, 'docs/02-design' );
const PAGES = join( DESIGN, 'design-system/components' );
const MOCKUPS = join( DESIGN, 'mockups.html' );
const README = join( DESIGN, 'design-system/README.md' );
const LAYERS = [ 'primitives', 'components', 'views' ];
const STATES = [
	'Default',
	'Hover',
	'Focus',
	'Active',
	'Disabled',
	'Loading',
	'Error',
	'Empty',
];

const args = new Set( process.argv.slice( 2 ) );
const strict = args.has( '--strict' );

export const pascal = ( value ) =>
	value
		.split( /[^a-zA-Z0-9]+/ )
		.filter( Boolean )
		.map( ( part ) => part[ 0 ].toUpperCase() + part.slice( 1 ) )
		.join( '' );

const kebab = ( name ) =>
	name.replace( /([a-z0-9])([A-Z])/g, '$1-$2' ).toLowerCase();

/** Lines of a `## Heading` section, up to the next `## `. */
function section( markdown, heading ) {
	const lines = markdown.split( '\n' );
	const start = lines.findIndex( ( line ) =>
		line.trim().toLowerCase().startsWith( `## ${ heading.toLowerCase() }` )
	);
	if ( start < 0 ) {
		return [];
	}
	const end = lines.findIndex(
		( line, index ) => index > start && /^##\s/.test( line )
	);
	return lines.slice( start + 1, end < 0 ? undefined : end );
}

/** Markdown tables in a section: [{ header: string[], rows: string[][] }]. */
function tables( lines ) {
	const found = [];
	let current = null;
	for ( const line of lines ) {
		if ( ! line.trim().startsWith( '|' ) ) {
			current = null;
			continue;
		}
		const cells = line
			.trim()
			.replace( /^\||\|$/g, '' )
			.split( /(?<!\\)\|/ )
			.map( ( cell ) => cell.trim() );
		if ( ! current ) {
			current = { header: cells, rows: [] };
			found.push( current );
		} else if ( ! cells.every( ( cell ) => /^:?-+:?$/.test( cell ) ) ) {
			current.rows.push( cells );
		}
	}
	return found;
}

const backticked = ( text ) =>
	[ ...text.matchAll( /`([^`]+)`/g ) ].map( ( match ) => match[ 1 ] );

const identifiers = ( text ) =>
	backticked( text ).flatMap( ( code ) =>
		code.match( /^[A-Za-z_$][\w$]*$/ ) ? [ code ] : []
	);

/** What a page asks for. */
export function readPage( file ) {
	const markdown = readFileSync( file, 'utf8' );
	const slug = basename( file, '.md' );
	const importLine =
		markdown
			.split( '\n' )
			.find( ( line ) => line.startsWith( '| Import' ) ) ?? '';
	const names = ( importLine.match( /import \{([^}]+)\}/ )?.[ 1 ] ?? '' )
		.split( ',' )
		.map( ( name ) => name.trim() )
		.filter( Boolean );

	const states = [];
	for ( const table of tables( section( markdown, 'States' ) ) ) {
		for ( const [ state, look = '' ] of table.rows ) {
			if (
				STATES.includes( state ) &&
				! /^not applicable/i.test( look )
			) {
				states.push( state );
			}
		}
	}

	const variants = [];
	const sizes = [];
	for ( const table of tables( section( markdown, 'Variants' ) ) ) {
		const kind = table.header[ 0 ].toLowerCase();
		for ( const row of table.rows ) {
			const values = backticked( row[ 0 ] ?? '' );
			if ( kind.startsWith( 'variant' ) ) {
				variants.push( ...values );
			} else if ( kind.startsWith( 'size' ) ) {
				sizes.push( ...values );
			}
		}
	}

	// Props: the first column of the Props tables, the fields of object shapes in the
	// type column (`{ value; label; disabled? }[]`), and props named in the prose under
	// the table (e.g. CheckboxGroup).
	const props = new Set();
	const propLines = section( markdown, 'Props' );
	for ( const table of tables( propLines ) ) {
		for ( const row of table.rows ) {
			identifiers( row[ 0 ] ?? '' ).forEach( ( prop ) =>
				props.add( prop )
			);
			for ( const shape of ( row[ 1 ] ?? '' ).matchAll(
				/\{([^}]*)\}/g
			) ) {
				shape[ 1 ]
					.split( /[;,]/ )
					.map(
						( part ) =>
							part.trim().match( /^([A-Za-z_$][\w$]*)/ )?.[ 1 ]
					)
					.filter( Boolean )
					.forEach( ( prop ) => props.add( prop ) );
			}
		}
	}
	propLines
		.filter( ( line ) => ! line.trim().startsWith( '|' ) )
		.forEach( ( line ) =>
			backticked( line ).forEach( ( code ) =>
				[ ...code.matchAll( /([A-Za-z_$][\w$]*)\s*:/g ) ].forEach(
					( match ) => props.add( match[ 1 ] )
				)
			)
		);
	propLines
		.filter( ( line ) => ! line.trim().startsWith( '|' ) )
		.forEach( ( line ) =>
			identifiers( line ).forEach( ( prop ) => props.add( prop ) )
		);

	return { slug, file, names, states, variants, sizes, props };
}

/** `export interface <Name>Props` own members in the component's source files. */
export function declaredProps( folder, name ) {
	const members = new Set();
	let found = false;
	for ( const file of readdirSync( folder ) ) {
		if (
			! /\.tsx?$/.test( file ) ||
			/\.(test|stories)\.tsx?$/.test( file )
		) {
			continue;
		}
		const source = ts.createSourceFile(
			file,
			readFileSync( join( folder, file ), 'utf8' ),
			ts.ScriptTarget.Latest,
			true
		);
		source.forEachChild( ( node ) => {
			if (
				ts.isInterfaceDeclaration( node ) &&
				node.name.text === `${ name }Props`
			) {
				found = true;
				for ( const member of node.members ) {
					if ( member.name && ts.isIdentifier( member.name ) ) {
						members.add( member.name.text );
					}
				}
			}
		} );
	}
	return found ? members : null;
}

/** Story export names of a CSF file. */
export function storyNames( file ) {
	return [
		...readFileSync( file, 'utf8' ).matchAll(
			/^export const ([A-Z]\w*)\s*[:=]/gm
		),
	].map( ( match ) => match[ 1 ] );
}

function componentFolders() {
	const folders = new Map();
	for ( const layer of LAYERS ) {
		const dir = join( PACKAGE_ROOT, 'src', layer );
		if ( ! existsSync( dir ) ) {
			continue;
		}
		for ( const name of readdirSync( dir ) ) {
			if ( existsSync( join( dir, name, `${ name }.tsx` ) ) ) {
				folders.set( kebab( name ), { name, dir: join( dir, name ) } );
			}
		}
	}
	return folders;
}

function taskOf( readme ) {
	const tasks = new Map();
	for ( const line of readme.split( '\n' ) ) {
		const task = line.match( /\|\s*(M\d+-T\d+)\s*\|\s*$/ )?.[ 1 ];
		if ( ! task ) {
			continue;
		}
		for ( const match of line.matchAll(
			/\(components\/([a-z0-9-]+)\.md\)/g
		) ) {
			tasks.set( match[ 1 ], task );
		}
	}
	return tasks;
}

function catalogueProblems( mockups, slug ) {
	const start = mockups.indexOf( `id="ds-${ slug }"` );
	if ( start < 0 ) {
		return [ `no #ds-${ slug } section in mockups.html` ];
	}
	const end = mockups.indexOf( '</section>', start );
	const body = mockups.slice( start, end < 0 ? undefined : end );
	return body.includes( `design-system/components/${ slug }.md` )
		? []
		: [ `#ds-${ slug } does not link back to components/${ slug }.md` ];
}

export function check() {
	const mockups = readFileSync( MOCKUPS, 'utf8' );
	const tasks = taskOf( readFileSync( README, 'utf8' ) );
	const folders = componentFolders();
	const results = [];

	const pages = readdirSync( PAGES )
		.filter( ( file ) => file.endsWith( '.md' ) )
		.sort()
		.map( ( file ) => readPage( join( PAGES, file ) ) );

	for ( const page of pages ) {
		const problems = catalogueProblems( mockups, page.slug );
		const folder = folders.get( page.slug );
		const result = {
			component: page.names[ 0 ] ?? pascal( page.slug ),
			page: relative( REPO_ROOT, page.file ),
			task: tasks.get( page.slug ) ?? '',
			status: 'pending',
			problems,
			counts: {},
		};
		folders.delete( page.slug );
		if ( folder ) {
			result.status = 'built';
			result.component = folder.name;
			const storiesFile = join(
				folder.dir,
				`${ folder.name }.stories.tsx`
			);
			if ( ! existsSync( storiesFile ) ) {
				problems.push( `no ${ folder.name }.stories.tsx` );
			} else {
				const stories = new Set( storyNames( storiesFile ) );
				const missingStates = page.states.filter(
					( state ) => ! stories.has( state )
				);
				const missingVariants = page.variants.filter( ( variant ) => {
					const name = pascal( variant );
					return ! (
						stories.has( name ) ||
						stories.has( `Variant${ name }` ) ||
						( variant === 'default' && stories.has( 'Default' ) )
					);
				} );
				const missingSizes = page.sizes.filter(
					( size ) => ! stories.has( `Size${ pascal( size ) }` )
				);
				missingStates.forEach( ( state ) =>
					problems.push( `no story for state "${ state }"` )
				);
				missingVariants.forEach( ( variant ) =>
					problems.push(
						`no story for variant \`${ variant }\` (export ${ pascal(
							variant
						) })`
					)
				);
				missingSizes.forEach( ( size ) =>
					problems.push(
						`no story for size \`${ size }\` (export Size${ pascal(
							size
						) })`
					)
				);
				result.counts = {
					stories: stories.size,
					states: `${ page.states.length - missingStates.length }/${
						page.states.length
					}`,
					variants: `${
						page.variants.length - missingVariants.length
					}/${ page.variants.length }`,
					sizes: `${ page.sizes.length - missingSizes.length }/${
						page.sizes.length
					}`,
				};
			}
			const declared = declaredProps(
				folder.dir,
				page.names[ 0 ] ?? folder.name
			);
			if ( ! declared ) {
				problems.push(
					`no \`${
						page.names[ 0 ] ?? folder.name
					}Props\` interface found`
				);
			} else {
				const undocumented = [ ...declared ].filter(
					( prop ) => prop !== 'children' && ! page.props.has( prop )
				);
				undocumented.forEach( ( prop ) =>
					problems.push(
						`prop \`${ prop }\` of ${
							page.names[ 0 ] ?? folder.name
						}Props is not on ${ page.slug }.md`
					)
				);
				result.counts.props = `${
					declared.size - undocumented.length
				}/${ declared.size }`;
			}
		}
		results.push( result );
	}

	for ( const [ slug, folder ] of folders ) {
		results.push( {
			component: folder.name,
			page: `docs/02-design/design-system/components/${ slug }.md`,
			task: '',
			status: 'built',
			problems: [
				`no wiki page components/${ slug }.md (spec first, README §9)`,
			],
			counts: {},
		} );
	}
	return results;
}

function main() {
	const results = check();
	if ( args.has( '--json' ) ) {
		console.log( JSON.stringify( results, null, 2 ) );
	}
	let failed = 0;
	let pending = 0;
	for ( const result of results ) {
		const failing =
			result.problems.length > 0 ||
			( strict && result.status === 'pending' );
		if ( failing ) {
			failed++;
		}
		if ( result.status === 'pending' ) {
			pending++;
		}
		let mark = '✓';
		if ( failing ) {
			mark = '✗';
		} else if ( result.status === 'pending' ) {
			mark = '·';
		}
		const detail =
			result.status === 'pending'
				? `pending: not built yet${
						result.task ? ` (${ result.task })` : ''
				  }`
				: Object.entries( result.counts )
						.map( ( [ key, value ] ) => `${ key } ${ value }` )
						.join( ' · ' );
		if ( ! args.has( '--json' ) ) {
			console.log(
				`${ mark } ${ result.component.padEnd( 18 ) } ${ detail }`
			);
			result.problems.forEach( ( problem ) =>
				console.log( `    - ${ problem }` )
			);
		}
	}
	const built = results.length - pending;
	console.log(
		`\nOrbit UI catalogue: ${
			results.length
		} components · ${ built } built · ${ pending } pending · ${ failed } failing${
			strict ? ' (strict)' : ''
		}`
	);
	process.exitCode = failed > 0 ? 1 : 0;
}

if ( process.argv[ 1 ] === fileURLToPath( import.meta.url ) ) {
	main();
}

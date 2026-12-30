/**
 * @jest-environment node
 *
 * Isolation rules for Orbit UI stylesheets (EO-DS-002, design-system README §7).
 *
 * @covers TC-DS-002b Every selector is scoped to .eo-root or .eo-portal; no bare element or * selectors;
 *                    !important only in the shield; every orbit-ui.css rule inside @layer eo.*
 * @covers TC-DS-002c The shield's specificity is (1,0,1), above forms.css and .wp-core-ui .button;
 *                    its box-sizing rule is (1,0,0) or more (R267)
 */
import { existsSync, readdirSync, readFileSync, statSync } from 'node:fs';
import { join, relative, resolve } from 'node:path';
import postcss from 'postcss';
import type { Root, Rule } from 'postcss';
import selectorParser from 'postcss-selector-parser';

const PACKAGE_ROOT = resolve( __dirname, '../..' );
const SRC = join( PACKAGE_ROOT, 'src' );
const SHIELD = join( SRC, 'styles/shield.css' );
const TOKENS_CSS = join( PACKAGE_ROOT, 'dist/tokens.css' );

function cssFiles( dir: string ): string[] {
	return readdirSync( dir ).flatMap( ( name ) => {
		const path = join( dir, name );
		if ( statSync( path ).isDirectory() ) {
			return cssFiles( path );
		}
		return name.endsWith( '.css' ) ? [ path ] : [];
	} );
}

type Specificity = [ number, number, number ];

const compare = ( a: Specificity, b: Specificity ) =>
	a[ 0 ] - b[ 0 ] || a[ 1 ] - b[ 1 ] || a[ 2 ] - b[ 2 ];

/**
 * Selector specificity; :is()/:not()/:has() count as their most specific argument, :where() as zero.
 */
function specificity( selector: string ): Specificity {
	const total: Specificity = [ 0, 0, 0 ];
	const add = ( s: Specificity ) =>
		s.forEach( ( v, i ) => ( total[ i ] += v ) );
	const max = ( list: Specificity[] ) =>
		list.reduce( ( a, b ) => ( compare( a, b ) >= 0 ? a : b ), [
			0, 0, 0,
		] as Specificity );
	selectorParser( ( root ) => {
		root.first.each( ( node ) => {
			if ( node.type === 'id' ) {
				add( [ 1, 0, 0 ] );
			} else if ( node.type === 'class' || node.type === 'attribute' ) {
				add( [ 0, 1, 0 ] );
			} else if ( node.type === 'tag' ) {
				add( [ 0, 0, 1 ] );
			} else if ( node.type === 'pseudo' ) {
				if (
					[ ':is', ':not', ':has', ':matches' ].includes( node.value )
				) {
					add(
						max(
							node.nodes.map( ( inner ) =>
								specificity( inner.toString() )
							)
						)
					);
				} else if ( node.value === ':where' ) {
					// zero
				} else if ( node.value.startsWith( '::' ) ) {
					add( [ 0, 0, 1 ] );
				} else {
					add( [ 0, 1, 0 ] );
				}
			}
		} );
	} ).processSync( selector );
	return total;
}

const SCOPED = /^(\.eo-root|\.eo-portal|:is\(\.eo-root\b)/;

function rulesOf( root: Root ): Rule[] {
	const rules: Rule[] = [];
	root.walkRules( ( rule ) => {
		if (
			rule.parent?.type === 'atrule' &&
			/keyframes$/i.test( ( rule.parent as any ).name )
		) {
			return;
		}
		rules.push( rule );
	} );
	return rules;
}

function layerOf( rule: Rule ): string | null {
	let node: any = rule.parent;
	while ( node ) {
		if ( node.type === 'atrule' && node.name === 'layer' ) {
			return node.params;
		}
		node = node.parent;
	}
	return null;
}

describe( 'Orbit UI stylesheets', () => {
	const files = [
		...cssFiles( SRC ),
		...( existsSync( TOKENS_CSS ) ? [ TOKENS_CSS ] : [] ),
	];

	it( 'finds the stylesheets, including the generated tokens.css', () => {
		expect( existsSync( TOKENS_CSS ) ).toBe( true );
		expect( files.length ).toBeGreaterThanOrEqual( 6 );
	} );

	it.each( files.map( ( f ) => [ relative( PACKAGE_ROOT, f ), f ] ) )(
		'%s is scoped to the roots and layered (TC-DS-002b)',
		( _, file ) => {
			const root = postcss.parse( readFileSync( file, 'utf8' ) );
			for ( const rule of rulesOf( root ) ) {
				for ( const selector of rule.selectors ) {
					expect( selector.trim() ).toMatch( SCOPED );
					expect( selector ).not.toMatch( /^(\*|html|body)\b/ );
				}
				expect( {
					selector: rule.selector,
					layer: file === SHIELD ? 'eo.shield' : layerOf( rule ),
				} ).toEqual( {
					selector: rule.selector,
					layer: expect.stringMatching(
						/^eo\.(reset|tokens|base|components|patterns|utilities|shield)$/
					),
				} );
			}
			const important: string[] = [];
			root.walkDecls( ( decl ) => {
				if ( decl.important ) {
					important.push( decl.toString() );
				}
			} );
			// The shield needs no !important either (README §7); nothing else may use it.
			expect( important ).toEqual( [] );
		}
	);

	it( 'declares the layer order first', () => {
		const layers = readFileSync( join( SRC, 'styles/layers.css' ), 'utf8' );
		expect( layers ).toContain(
			'@layer eo.reset, eo.tokens, eo.base, eo.components, eo.patterns, eo.utilities;'
		);
		const index = readFileSync( join( SRC, 'index.ts' ), 'utf8' );
		const firstCss = index.match( /import '([^']+\.css)'/ );
		expect( firstCss?.[ 1 ] ).toBe( './styles/layers.css' );
		expect( index ).not.toMatch( /import '[^']*shield\.css'/ );
	} );

	it( 'keeps the shield unlayered with (1,0,1) specificity (TC-DS-002c)', () => {
		const root = postcss.parse( readFileSync( SHIELD, 'utf8' ) );
		const rules = rulesOf( root );
		expect( rules ).toHaveLength( 3 );
		const [ rule, boxSizing, drawn ] = rules;
		expect( layerOf( rule ) ).toBeNull();
		// The box-sizing rule (R267): unlayered, only box-sizing, at least (1,0,0) so a
		// plugin's `* { box-sizing: content-box }` (0,0,0) can't reach our wrappers.
		expect( layerOf( boxSizing ) ).toBeNull();
		boxSizing.walkDecls( ( decl ) => {
			expect( `${ decl.prop }: ${ decl.value }` ).toBe(
				'box-sizing: revert-layer'
			);
		} );
		for ( const selector of boxSizing.selectors ) {
			expect(
				compare( specificity( selector ), [ 1, 0, 0 ] )
			).toBeGreaterThanOrEqual( 0 );
		}
		// What WordPress draws inside a checked input: its own tick and dot (TC-DS-012d).
		expect( layerOf( drawn ) ).toBeNull();
		expect( drawn.toString() ).toContain( 'all: revert-layer' );
		expect( drawn.selector ).toMatch( / input::before$/ );
		expect(
			compare(
				specificity( drawn.selector ),
				specificity( 'input[type="radio"]:checked::before' )
			)
		).toBeGreaterThan( 0 );
		expect( rule.toString() ).toContain( 'all: revert-layer' );
		const shield = specificity( rule.selector );
		expect( shield ).toEqual( [ 1, 0, 1 ] );
		expect(
			compare( shield, specificity( 'input[type="text"]' ) )
		).toBeGreaterThan( 0 );
		expect(
			compare( shield, specificity( '.wp-core-ui .button' ) )
		).toBeGreaterThan( 0 );
		expect(
			compare( shield, specificity( '.wp-core-ui select' ) )
		).toBeGreaterThan( 0 );
	} );

	it( 'checks the built bundles when they exist', () => {
		const built = [
			join( PACKAGE_ROOT, 'dist/orbit-ui.css' ),
			join( PACKAGE_ROOT, '../../editorialorbit/build/orbit-ui.css' ),
		].filter( existsSync );
		for ( const file of built ) {
			const root = postcss.parse( readFileSync( file, 'utf8' ) );
			for ( const rule of rulesOf( root ) ) {
				for ( const selector of rule.selectors ) {
					expect( selector.trim() ).toMatch( SCOPED );
				}
				expect( layerOf( rule ) ).toMatch( /^eo\./ );
			}
			const important: string[] = [];
			root.walkDecls( ( decl ) => {
				if ( decl.important ) {
					important.push( decl.toString() );
				}
			} );
			expect( important ).toEqual( [] );
		}
	} );
} );

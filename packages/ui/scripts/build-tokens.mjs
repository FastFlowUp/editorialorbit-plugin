#!/usr/bin/env node
/**
 * Orbit UI token build (M1-T118, EO-DS-001, tokens.md §11).
 *
 * tokens/tokens.json → dist/tokens.css, src/tokens.ts, scss/_admin-scheme.scss, php/tokens.php,
 * plus the contrast gate on every `eo.contrast` pair and the colour-vision report.
 * No dependencies: plain Node ≥ 20.
 *
 * Usage:
 *   node scripts/build-tokens.mjs                 write every output
 *   node scripts/build-tokens.mjs --check         write nothing; exit 1 if an output is out of date
 *   node scripts/build-tokens.mjs --src <file> --out <dir>   (tests use a copy of tokens.json)
 *
 * Nothing is written unless every reference resolves and every contrast pair passes.
 *
 * Author: Rhythm Shahriar · me@rhy.io · rhy.io
 */
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join, relative, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const PACKAGE_ROOT = resolve(
	dirname( fileURLToPath( import.meta.url ) ),
	'..'
);
const PREFIX = 'eo';

/* ------------------------------------------------------------------ */
/* Arguments                                                            */
/* ------------------------------------------------------------------ */

function parseArgs( argv ) {
	const args = {
		src: join( PACKAGE_ROOT, 'tokens/tokens.json' ),
		out: PACKAGE_ROOT,
		check: false,
		quiet: false,
	};
	for ( let i = 0; i < argv.length; i++ ) {
		const arg = argv[ i ];
		if ( arg === '--check' ) {
			args.check = true;
		} else if ( arg === '--quiet' ) {
			args.quiet = true;
		} else if ( arg === '--src' ) {
			args.src = resolve( argv[ ++i ] );
		} else if ( arg === '--out' ) {
			args.out = resolve( argv[ ++i ] );
		} else {
			throw new TokenError( `Unknown argument "${ arg }".` );
		}
	}
	return args;
}

class TokenError extends Error {}

/* ------------------------------------------------------------------ */
/* Reading and resolving                                                */
/* ------------------------------------------------------------------ */

const REF = /\{([^{}]+)\}/g;

/**
 * Flattens the W3C design-token tree into an ordered map of path → token.
 */
function flatten( tree ) {
	const tokens = new Map();
	const walk = ( node, path, inheritedType ) => {
		const type = node.$type ?? inheritedType;
		if ( Object.prototype.hasOwnProperty.call( node, '$value' ) ) {
			tokens.set( path.join( '.' ), {
				path: path.join( '.' ),
				type,
				value: node.$value,
				description: node.$description,
				contrast: node.$extensions?.[ 'eo.contrast' ],
			} );
			return;
		}
		for ( const key of Object.keys( node ) ) {
			if (
				! key.startsWith( '$' ) &&
				node[ key ] &&
				typeof node[ key ] === 'object'
			) {
				walk( node[ key ], [ ...path, key ], type );
			}
		}
	};
	walk( tree, [], undefined );
	return tokens;
}

/**
 * Every reference in a raw value, with the path of the field that holds it.
 */
function referencesIn( value, where ) {
	const found = [];
	if ( typeof value === 'string' ) {
		for ( const match of value.matchAll( REF ) ) {
			found.push( { where, ref: match[ 1 ] } );
		}
	} else if (
		value &&
		typeof value === 'object' &&
		! Array.isArray( value )
	) {
		for ( const [ key, inner ] of Object.entries( value ) ) {
			found.push( ...referencesIn( inner, `${ where }.${ key }` ) );
		}
	}
	return found;
}

function checkReferences( tokens ) {
	const broken = [];
	for ( const token of tokens.values() ) {
		for ( const { where, ref } of referencesIn(
			token.value,
			token.path
		) ) {
			if ( ! tokens.has( ref ) ) {
				broken.push( `${ where } → ${ ref }` );
			}
		}
		if (
			token.contrast?.on &&
			! isColorLiteral( token.contrast.on ) &&
			! tokens.has( token.contrast.on )
		) {
			broken.push(
				`${ token.path }.$extensions.eo.contrast.on → ${ token.contrast.on }`
			);
		}
	}
	if ( broken.length ) {
		throw new TokenError(
			`Broken token reference${ broken.length > 1 ? 's' : '' }:\n${ broken
				.map( ( b ) => `  ${ b }` )
				.join( '\n' ) }`
		);
	}
}

/**
 * Resolves a token to its literal value (references followed, cycles refused).
 */
function makeResolver( tokens ) {
	const cache = new Map();
	const resolveToken = ( path, stack = [] ) => {
		if ( cache.has( path ) ) {
			return cache.get( path );
		}
		if ( stack.includes( path ) ) {
			throw new TokenError(
				`Circular token reference: ${ [ ...stack, path ].join(
					' → '
				) }`
			);
		}
		const token = tokens.get( path );
		const resolved = resolveValue( token.value, [ ...stack, path ] );
		cache.set( path, resolved );
		return resolved;
	};
	const resolveValue = ( value, stack ) => {
		if ( typeof value === 'string' ) {
			const whole = value.match( /^\{([^{}]+)\}$/ );
			if ( whole ) {
				return resolveToken( whole[ 1 ], stack );
			}
			return value.replace( REF, ( _, ref ) =>
				String( resolveToken( ref, stack ) )
			);
		}
		if ( Array.isArray( value ) ) {
			return value;
		}
		if ( value && typeof value === 'object' ) {
			return Object.fromEntries(
				Object.entries( value ).map( ( [ k, v ] ) => [
					k,
					resolveValue( v, stack ),
				] )
			);
		}
		return value;
	};
	return resolveToken;
}

/* ------------------------------------------------------------------ */
/* Names                                                                */
/* ------------------------------------------------------------------ */

const kebab = ( segment ) =>
	segment.replace( /([a-z0-9])([A-Z])/g, '$1-$2' ).toLowerCase();

/**
 * `color.status.in-review.text` → `--eo-color-status-in-review-text`; `font.lineHeight.normal` → `--eo-font-line-height-normal`.
 */
export function cssVarName( path ) {
	return `--${ PREFIX }-${ path.split( '.' ).map( kebab ).join( '-' ) }`;
}

/**
 * Short aliases from tokens.md (the names used on that page and in older specs).
 * Every top-level colour role (`color.<name>`) gets `--eo-<name>`; the rest are listed by hand.
 */
function aliasesFor( tokens ) {
	const aliases = [];
	for ( const token of tokens.values() ) {
		const parts = token.path.split( '.' );
		if (
			token.type === 'color' &&
			parts[ 0 ] === 'color' &&
			parts.length === 2
		) {
			aliases.push( [ `--${ PREFIX }-${ parts[ 1 ] }`, token.path ] );
		}
		if (
			parts[ 0 ] === 'color' &&
			parts[ 1 ] === 'illustration' &&
			parts.length === 3
		) {
			aliases.push( [
				`--${ PREFIX }-illustration-${ parts[ 2 ] }`,
				token.path,
			] );
		}
	}
	aliases.push(
		[ `--${ PREFIX }-font`, 'font.family.sans' ],
		[ `--${ PREFIX }-font-sans`, 'font.family.sans' ],
		[ `--${ PREFIX }-font-mono`, 'font.family.mono' ]
	);
	return aliases.filter( ( [ , path ] ) => tokens.has( path ) );
}

/* ------------------------------------------------------------------ */
/* Colour maths                                                         */
/* ------------------------------------------------------------------ */

function isColorLiteral( value ) {
	return (
		typeof value === 'string' &&
		( /^#[0-9a-f]{3,8}$/i.test( value ) || /^rgba?\(/i.test( value ) )
	);
}

/**
 * Parses #RGB, #RRGGBB, #RRGGBBAA and rgb()/rgba() into 0–255 channels and 0–1 alpha.
 */
export function parseColor( value ) {
	const hex = value.match( /^#([0-9a-f]{3,8})$/i );
	if ( hex ) {
		let h = hex[ 1 ];
		if ( h.length === 3 || h.length === 4 ) {
			h = [ ...h ].map( ( c ) => c + c ).join( '' );
		}
		const n = ( i ) => parseInt( h.slice( i, i + 2 ), 16 );
		return {
			r: n( 0 ),
			g: n( 2 ),
			b: n( 4 ),
			a: h.length === 8 ? n( 6 ) / 255 : 1,
		};
	}
	const fn = value.match( /^rgba?\(([^)]+)\)$/i );
	if ( fn ) {
		const [ r, g, b, a = '1' ] = fn[ 1 ]
			.split( /[\s,/]+/ )
			.filter( Boolean );
		return { r: +r, g: +g, b: +b, a: +a };
	}
	throw new TokenError( `Not a colour: "${ value }"` );
}

const toLinear = ( c ) => {
	const s = c / 255;
	return s <= 0.04045 ? s / 12.92 : ( ( s + 0.055 ) / 1.055 ) ** 2.4;
};

const luminance = ( { r, g, b } ) =>
	0.2126 * toLinear( r ) + 0.7152 * toLinear( g ) + 0.0722 * toLinear( b );

/**
 * WCAG 2.2 contrast ratio. A translucent foreground is composited over the background first.
 */
export function contrastRatio( foreground, background ) {
	const bg = parseColor( background );
	const fgRaw = parseColor( foreground );
	const fg = {
		r: fgRaw.r * fgRaw.a + bg.r * ( 1 - fgRaw.a ),
		g: fgRaw.g * fgRaw.a + bg.g * ( 1 - fgRaw.a ),
		b: fgRaw.b * fgRaw.a + bg.b * ( 1 - fgRaw.a ),
	};
	const [ hi, lo ] = [ luminance( fg ), luminance( bg ) ].sort(
		( x, y ) => y - x
	);
	return ( hi + 0.05 ) / ( lo + 0.05 );
}

function contrastGate( tokens, resolveToken ) {
	const results = [];
	for ( const token of tokens.values() ) {
		if ( ! token.contrast ) {
			continue;
		}
		const { on, min, ratio: declared } = token.contrast;
		const fg = resolveToken( token.path );
		const bg = isColorLiteral( on ) ? on : resolveToken( on );
		const ratio = contrastRatio( fg, bg );
		results.push( {
			path: token.path,
			fg,
			on,
			bg,
			ratio,
			min,
			declared,
			pass: ratio + 1e-9 >= min,
		} );
	}
	return results;
}

/* Colour-vision check (tokens.md §2.2, §2.5): Machado 2009 at full severity, CIEDE2000. Report only. */
const MACHADO = {
	protanopia: [
		[ 0.152286, 1.052583, -0.204868 ],
		[ 0.114503, 0.786281, 0.099216 ],
		[ -0.003882, -0.048116, 1.051998 ],
	],
	deuteranopia: [
		[ 0.367322, 0.860646, -0.227968 ],
		[ 0.280085, 0.672501, 0.047413 ],
		[ -0.01182, 0.04294, 0.968881 ],
	],
	tritanopia: [
		[ 1.255528, -0.076749, -0.178779 ],
		[ -0.078411, 0.930809, 0.147602 ],
		[ 0.004733, 0.691367, 0.3039 ],
	],
};

function toLab( hex, matrix ) {
	const c = parseColor( hex );
	let rgb = [ toLinear( c.r ), toLinear( c.g ), toLinear( c.b ) ];
	if ( matrix ) {
		rgb = matrix.map( ( row ) =>
			Math.min(
				1,
				Math.max(
					0,
					row[ 0 ] * rgb[ 0 ] +
						row[ 1 ] * rgb[ 1 ] +
						row[ 2 ] * rgb[ 2 ]
				)
			)
		);
	}
	const [ r, g, b ] = rgb;
	const x = ( 0.4124564 * r + 0.3575761 * g + 0.1804375 * b ) / 0.95047;
	const y = 0.2126729 * r + 0.7151522 * g + 0.072175 * b;
	const z = ( 0.0193339 * r + 0.119192 * g + 0.9503041 * b ) / 1.08883;
	const f = ( t ) =>
		t > 216 / 24389 ? Math.cbrt( t ) : ( ( 24389 / 27 ) * t + 16 ) / 116;
	return [
		116 * f( y ) - 16,
		500 * ( f( x ) - f( y ) ),
		200 * ( f( y ) - f( z ) ),
	];
}

function deltaE2000( [ L1, a1, b1 ], [ L2, a2, b2 ] ) {
	const rad = Math.PI / 180;
	const C1 = Math.hypot( a1, b1 );
	const C2 = Math.hypot( a2, b2 );
	const Cm = ( C1 + C2 ) / 2;
	const G = 0.5 * ( 1 - Math.sqrt( Cm ** 7 / ( Cm ** 7 + 25 ** 7 ) ) );
	const a1p = ( 1 + G ) * a1;
	const a2p = ( 1 + G ) * a2;
	const C1p = Math.hypot( a1p, b1 );
	const C2p = Math.hypot( a2p, b2 );
	const h = ( a, b ) =>
		a === 0 && b === 0 ? 0 : ( Math.atan2( b, a ) / rad + 360 ) % 360;
	const h1p = h( a1p, b1 );
	const h2p = h( a2p, b2 );
	const dL = L2 - L1;
	const dC = C2p - C1p;
	let dh = 0;
	if ( C1p * C2p !== 0 ) {
		dh = h2p - h1p;
		if ( dh > 180 ) {
			dh -= 360;
		} else if ( dh < -180 ) {
			dh += 360;
		}
	}
	const dH = 2 * Math.sqrt( C1p * C2p ) * Math.sin( ( dh * rad ) / 2 );
	const Lm = ( L1 + L2 ) / 2;
	const Cmp = ( C1p + C2p ) / 2;
	let hm = h1p + h2p;
	if ( C1p * C2p !== 0 ) {
		if ( Math.abs( h1p - h2p ) > 180 ) {
			hm =
				h1p + h2p < 360
					? ( h1p + h2p + 360 ) / 2
					: ( h1p + h2p - 360 ) / 2;
		} else {
			hm = ( h1p + h2p ) / 2;
		}
	}
	const T =
		1 -
		0.17 * Math.cos( ( hm - 30 ) * rad ) +
		0.24 * Math.cos( 2 * hm * rad ) +
		0.32 * Math.cos( ( 3 * hm + 6 ) * rad ) -
		0.2 * Math.cos( ( 4 * hm - 63 ) * rad );
	const dTheta = 30 * Math.exp( -( ( ( hm - 275 ) / 25 ) ** 2 ) );
	const RC = 2 * Math.sqrt( Cmp ** 7 / ( Cmp ** 7 + 25 ** 7 ) );
	const SL =
		1 + ( 0.015 * ( Lm - 50 ) ** 2 ) / Math.sqrt( 20 + ( Lm - 50 ) ** 2 );
	const SC = 1 + 0.045 * Cmp;
	const SH = 1 + 0.015 * Cmp * T;
	const RT = -Math.sin( 2 * dTheta * rad ) * RC;
	return Math.sqrt(
		( dL / SL ) ** 2 +
			( dC / SC ) ** 2 +
			( dH / SH ) ** 2 +
			RT * ( dC / SC ) * ( dH / SH )
	);
}

function colourVisionReport( tokens, resolveToken ) {
	const pick = ( paths ) =>
		paths
			.filter( ( p ) => tokens.has( p ) )
			.map( ( p ) => [ p, resolveToken( p ) ] );
	const groups = {
		'status dots + accent': pick( [
			...[
				'draft',
				'in-review',
				'needs-changes',
				'approved',
				'scheduled',
				'published',
			].map( ( s ) => `color.status.${ s }.dot` ),
			'color.accent',
		] ),
		'chart series': pick(
			[ 1, 2, 3, 4, 5, 6 ].map( ( n ) => `color.chart.series.${ n }` )
		),
	};
	const lines = [];
	for ( const [ name, colours ] of Object.entries( groups ) ) {
		const parts = [];
		for ( const vision of [
			'normal',
			'deuteranopia',
			'protanopia',
			'tritanopia',
		] ) {
			let closest = { d: Infinity };
			for ( let i = 0; i < colours.length; i++ ) {
				for ( let j = i + 1; j < colours.length; j++ ) {
					const d = deltaE2000(
						toLab( colours[ i ][ 1 ], MACHADO[ vision ] ),
						toLab( colours[ j ][ 1 ], MACHADO[ vision ] )
					);
					if ( d < closest.d ) {
						closest = {
							d,
							a: colours[ i ][ 0 ],
							b: colours[ j ][ 0 ],
						};
					}
				}
			}
			const short = ( p ) =>
				p
					.replace( /^color\.(status\.|chart\.series\.)?/, '' )
					.replace( /\.dot$/, '' );
			parts.push(
				`${ vision } ${ closest.d.toFixed( 1 ) } (${ short(
					closest.a
				) }/${ short( closest.b ) })`
			);
		}
		lines.push( `  ${ name }: ${ parts.join( ', ' ) }` );
	}
	return lines;
}

/* ------------------------------------------------------------------ */
/* Value formatting                                                     */
/* ------------------------------------------------------------------ */

const GENERIC_FAMILIES = new Set( [
	'serif',
	'sans-serif',
	'monospace',
	'cursive',
	'fantasy',
	'system-ui',
	'ui-monospace',
	'ui-sans-serif',
	'ui-serif',
] );

function fontFamily( list ) {
	return list
		.map( ( name, i ) =>
			! GENERIC_FAMILIES.has( name ) && ( i === 0 || /\s/.test( name ) )
				? `"${ name }"`
				: name
		)
		.join( ', ' );
}

const shortNumber = ( n ) => String( n ).replace( /^(-?)0\./, '$1.' );

function cubicBezier( points ) {
	if ( points.join( ',' ) === '0,0,1,1' ) {
		return 'linear';
	}
	return `cubic-bezier(${ points.map( shortNumber ).join( ',' ) })`;
}

/**
 * The CSS value of a token: references become var(--eo-…).
 */
function cssValue( token ) {
	const toVar = ( value ) =>
		typeof value === 'string'
			? value.replace( REF, ( _, ref ) => `var(${ cssVarName( ref ) })` )
			: String( value );
	const { type, value, path } = token;
	if ( type === 'fontFamily' && Array.isArray( value ) ) {
		return fontFamily( value );
	}
	if ( type === 'cubicBezier' && Array.isArray( value ) ) {
		return cubicBezier( value );
	}
	if ( type === 'typography' ) {
		const v = ( key, fallback ) =>
			value[ key ] !== undefined ? toVar( value[ key ] ) : fallback;
		return `${ v( 'fontWeight', '400' ) } ${ v( 'fontSize' ) }/${ v(
			'lineHeight',
			'normal'
		) } ${ v( 'fontFamily' ) }`;
	}
	if ( type === 'string' && path.endsWith( '.glyph' ) ) {
		return JSON.stringify( value );
	}
	return toVar( value );
}

/**
 * The literal value of a token for TS, SCSS and PHP.
 */
function literalValue( token, resolved ) {
	if ( token.type === 'fontFamily' && Array.isArray( resolved ) ) {
		return fontFamily( resolved );
	}
	if ( token.type === 'cubicBezier' && Array.isArray( resolved ) ) {
		return cubicBezier( resolved );
	}
	return resolved;
}

/* ------------------------------------------------------------------ */
/* Outputs                                                              */
/* ------------------------------------------------------------------ */

const GENERATED =
	'Generated from packages/ui/tokens/tokens.json by packages/ui/scripts/build-tokens.mjs. Do not edit: change tokens.json and run `npm run tokens`.';

const TYPOGRAPHY_CSS = {
	fontFamily: 'font-family',
	fontSize: 'font-size',
	fontWeight: 'font-weight',
	lineHeight: 'line-height',
	letterSpacing: 'letter-spacing',
	textTransform: 'text-transform',
	color: 'color',
};

function buildCss( tokens, contrastByPath, version ) {
	const lines = [
		'@layer eo.tokens {',
		`\t/* Orbit UI tokens ${ version }. ${ GENERATED } */`,
		'\t.eo-root,',
		'\t.eo-portal {',
	];
	for ( const token of tokens.values() ) {
		const check = contrastByPath.get( token.path );
		const note = check
			? ` /* ${ check.ratio.toFixed( 2 ) }:1 on ${ check.on } (min ${
					check.min
			  }) */`
			: '';
		lines.push(
			`\t\t${ cssVarName( token.path ) }: ${ cssValue(
				token
			) };${ note }`
		);
	}
	lines.push( '', '\t\t/* Short aliases (tokens.md) */' );
	for ( const [ alias, path ] of aliasesFor( tokens ) ) {
		lines.push( `\t\t${ alias }: var(${ cssVarName( path ) });` );
	}
	lines.push( '', '\t\tfont-variant-numeric: tabular-nums;', '\t}', '}', '' );

	const durations = [ ...tokens.values() ].filter(
		( t ) =>
			t.path.startsWith( 'motion.duration.' ) &&
			t.path !== 'motion.duration.instant'
	);
	lines.push(
		'@media (prefers-reduced-motion: reduce) {',
		'\t@layer eo.tokens {',
		'\t\t.eo-root,',
		'\t\t.eo-portal {'
	);
	for ( const token of durations ) {
		lines.push( `\t\t\t${ cssVarName( token.path ) }: 0ms;` );
	}
	lines.push( '\t\t}', '\t}', '}', '' );

	const text = [ ...tokens.values() ].filter(
		( t ) => t.type === 'typography'
	);
	lines.push( '@layer eo.utilities {' );
	for ( const token of text ) {
		const cls = `.eo-${ token.path.split( '.' ).map( kebab ).join( '-' ) }`;
		lines.push( `\t.eo-root ${ cls },`, `\t.eo-portal ${ cls } {` );
		for ( const [ key, prop ] of Object.entries( TYPOGRAPHY_CSS ) ) {
			if ( token.value[ key ] !== undefined ) {
				const value = String( token.value[ key ] ).replace(
					REF,
					( _, ref ) => `var(${ cssVarName( ref ) })`
				);
				lines.push( `\t\t${ prop }: ${ value };` );
			}
		}
		lines.push( '\t}' );
	}
	lines.push( '}', '' );
	return lines.join( '\n' );
}

function setDeep( target, parts, value ) {
	let node = target;
	parts.slice( 0, -1 ).forEach( ( key ) => {
		node[ key ] = node[ key ] ?? {};
		node = node[ key ];
	} );
	node[ parts[ parts.length - 1 ] ] = value;
}

function tsLiteral( value, indent = 1 ) {
	const pad = '\t'.repeat( indent );
	if ( value && typeof value === 'object' ) {
		const entries = Object.entries( value ).map(
			( [ key, inner ] ) =>
				`${ pad }${
					/^[A-Za-z_$][\w$]*$/.test( key ) ? key : `'${ key }'`
				}: ${ tsLiteral( inner, indent + 1 ) },`
		);
		return `{\n${ entries.join( '\n' ) }\n${ '\t'.repeat( indent - 1 ) }}`;
	}
	if ( typeof value === 'number' ) {
		return String( value );
	}
	return `'${ String( value )
		.replace( /\\/g, '\\\\' )
		.replace( /'/g, "\\'" ) }'`;
}

function groupKeys( tokens, prefix ) {
	const keys = new Set();
	for ( const path of tokens.keys() ) {
		if ( path.startsWith( prefix ) ) {
			keys.add( path.slice( prefix.length ).split( '.' )[ 0 ] );
		}
	}
	return [ ...keys ];
}

function buildTs( tokens, literal, version ) {
	const tree = {};
	for ( const token of tokens.values() ) {
		setDeep( tree, token.path.split( '.' ), literal.get( token.path ) );
	}
	const statuses = groupKeys( tokens, 'color.status.' );
	const flags = groupKeys( tokens, 'color.flag.' );
	const campaigns = groupKeys( tokens, 'color.campaign.' );
	const avatars = groupKeys( tokens, 'color.avatar.' );
	const series = groupKeys( tokens, 'color.chart.series.' );
	const union = ( list ) => list.map( ( s ) => `'${ s }'` ).join( ' | ' );
	const px = ( path ) => parseFloat( literal.get( path ) );

	return `/* eslint-disable */
/**
 * Orbit UI design tokens ${ version }.
 *
 * ${ GENERATED }
 */

export const tokensVersion = '${ version }';

/** Every token with its literal value, by token path (tokens.json). */
export const tokens = ${ tsLiteral( tree ) } as const;

/** Every token path in tokens.json. */
export type TokenPath =
${ [ ...tokens.keys() ].map( ( p ) => `\t| '${ p }'` ).join( '\n' ) };

/** The CSS custom property name of a token: \`color.ink-3\` → \`--eo-color-ink-3\`. */
export function cssVarName( path: TokenPath ): string {
	return \`--${ PREFIX }-\${ path
		.split( '.' )
		.map( ( part ) => part.replace( /([a-z0-9])([A-Z])/g, '$1-$2' ).toLowerCase() )
		.join( '-' ) }\`;
}

/** \`var(--eo-…)\` for a token, for inline styles. */
export function cssVar( path: TokenPath ): string {
	return \`var(\${ cssVarName( path ) })\`;
}

export type StatusSlug = ${ union( statuses ) };
export type FlagSlug = ${ union( flags ) };
export type CampaignColorName = ${ union( campaigns ) };
export type AvatarTintName = ${ union( avatars ) };

export interface StatusStyle {
	slug: StatusSlug;
	text: string;
	bg: string;
	dot: string;
	vars: { text: string; bg: string; dot: string };
}

export interface FlagStyle {
	slug: FlagSlug;
	text: string;
	bg: string;
	glyph: string;
	border?: string;
	vars: { text: string; bg: string; border?: string };
}

export const statusSlugs: readonly StatusSlug[] = [ ${ statuses
		.map( ( s ) => `'${ s }'` )
		.join( ', ' ) } ];
export const flagSlugs: readonly FlagSlug[] = [ ${ flags
		.map( ( s ) => `'${ s }'` )
		.join( ', ' ) } ];

/** The fixed style of a built-in status (tokens.md §2.2), or undefined for an unknown slug. */
export function statusStyle( slug: string ): StatusStyle | undefined {
	if ( ! ( statusSlugs as readonly string[] ).includes( slug ) ) {
		return undefined;
	}
	const s = slug as StatusSlug;
	const t = tokens.color.status[ s ];
	return {
		slug: s,
		text: t.text,
		bg: t.bg,
		dot: t.dot,
		vars: {
			text: \`var(--${ PREFIX }-color-status-\${ s }-text)\`,
			bg: \`var(--${ PREFIX }-color-status-\${ s }-bg)\`,
			dot: \`var(--${ PREFIX }-color-status-\${ s }-dot)\`,
		},
	};
}

/** The style of a flag pill (tokens.md §2.2), or undefined for an unknown slug. */
export function flagStyle( slug: string ): FlagStyle | undefined {
	if ( ! ( flagSlugs as readonly string[] ).includes( slug ) ) {
		return undefined;
	}
	const f = slug as FlagSlug;
	const t: { text: string; bg: string; glyph: string; border?: string } = tokens.color.flag[ f ];
	return {
		slug: f,
		text: t.text,
		bg: t.bg,
		glyph: t.glyph,
		...( t.border ? { border: t.border } : {} ),
		vars: {
			text: \`var(--${ PREFIX }-color-flag-\${ f }-text)\`,
			bg: \`var(--${ PREFIX }-color-flag-\${ f }-bg)\`,
			...( t.border ? { border: \`var(--${ PREFIX }-color-flag-\${ f }-border)\` } : {} ),
		},
	};
}

/** The campaign palette in picker order (tokens.md §2.4). */
export const campaignColors: ReadonlyArray< { name: CampaignColorName; value: string } > = [
${ campaigns
	.map(
		( c ) =>
			`\t{ name: '${ c }', value: '${ literal.get(
				`color.campaign.${ c }`
			) }' },`
	)
	.join( '\n' ) }
];

/** Chart series colours in their fixed order; a 7th series folds into "Other" (tokens.md §2.5). */
export const chartSeries: readonly string[] = [ ${ series
		.map( ( n ) => `'${ literal.get( `color.chart.series.${ n }` ) }'` )
		.join( ', ' ) } ];

/** Avatar tints, picked by a stable hash of the user ID (EO-DS-008). */
export const avatarTints: ReadonlyArray< { name: AvatarTintName; bg: string; text: string } > = [
${ avatars
	.map(
		( a ) =>
			`\t{ name: '${ a }', bg: '${ literal.get(
				`color.avatar.${ a }.bg`
			) }', text: '${ literal.get( `color.avatar.${ a }.text` ) }' },`
	)
	.join( '\n' ) }
];

/** Breakpoints in px, for useMediaQuery (CSS variables can't be used in @media). */
export const breakpoints = {
${ groupKeys( tokens, 'breakpoint.' )
	.map( ( b ) => `\t'${ b }': ${ px( `breakpoint.${ b }` ) },` )
	.join( '\n' ) }
} as const;
`;
}

/** EditorialOrbit admin colour scheme slots (tokens.md §7) and the token each one reads. */
const ADMIN_SCHEME = [
	[ 'base-color', 'color.surface', 'menu background' ],
	[ 'text-color', 'color.ink-menu', 'menu text' ],
	[ 'icon-color', 'color.line-strong', 'menu icons' ],
	[ 'highlight-color', 'color.accent' ],
	[ 'notification-color', 'color.bubble' ],
	[ 'menu-highlight-background', 'color.surface-2', 'hover' ],
	[ 'menu-highlight-text', 'color.ink', 'hover' ],
	[ 'menu-current-background', 'color.accent-tint' ],
	[ 'menu-current-text', 'color.accent' ],
	[ 'menu-current-icon', 'color.accent' ],
	[ 'menu-submenu-background', 'color.surface' ],
	[ 'menu-submenu-text', 'color.ink-2' ],
	[ 'menu-submenu-focus-text', 'color.accent' ],
	[ 'menu-submenu-current-text', 'color.accent' ],
	[ 'menu-bubble-background', 'color.bubble' ],
	[ 'adminbar-background', 'color.surface' ],
	[ 'adminbar-text', 'color.ink' ],
	[ 'adminbar-icon', 'color.ink-2' ],
	[ 'adminbar-submenu-background', 'color.surface' ],
	[ 'link', 'color.accent' ],
	[ 'link-focus', 'color.accent-hover' ],
	[ 'button-color', 'color.accent' ],
	[ 'form-checked', 'color.accent' ],
];
const ADMIN_SCHEME_EXTRA = [
	[ 'eo-wp-admin-theme-color', 'color.accent', '--wp-admin-theme-color' ],
	[
		'eo-wp-admin-theme-color-darker-10',
		'color.accent-hover',
		'--wp-admin-theme-color-darker-10',
	],
	[
		'eo-wp-admin-theme-color-darker-20',
		'color.accent-pressed',
		'--wp-admin-theme-color-darker-20',
	],
	[
		'eo-menu-border',
		'color.line',
		'1px right border of the menu, bottom border of the admin bar',
	],
	[
		'eo-menu-current-marker',
		'color.accent',
		'3px inset left marker on the current item',
	],
];
const ADMIN_SWATCHES = [
	'color.surface',
	'color.page',
	'color.accent',
	'color.ink',
];
const ADMIN_ICONS = [
	[ 'base', 'color.line-strong' ],
	[ 'focus', 'color.accent' ],
	[ 'current', 'color.accent' ],
];

function buildScss( literal, version ) {
	const lines = [
		`// EditorialOrbit admin colour scheme variables (tokens ${ version }, tokens.md §7).`,
		`// ${ GENERATED }`,
		"// Used by M1-T63: set these, then import core's wp-admin/css/colors/_admin.scss.",
		'',
	];
	for ( const [ name, path, note ] of [
		...ADMIN_SCHEME,
		...ADMIN_SCHEME_EXTRA,
	] ) {
		lines.push(
			`$${ name }: ${ literal.get( path ) }; // ${ path }${
				note ? ` (${ note })` : ''
			}`
		);
	}
	lines.push(
		'',
		`$eo-admin-scheme-swatches: ( ${ ADMIN_SWATCHES.map( ( p ) =>
			literal.get( p )
		).join( ', ' ) } );`
	);
	lines.push(
		`$eo-admin-scheme-icons: ( ${ ADMIN_ICONS.map(
			( [ k, p ] ) => `"${ k }": ${ literal.get( p ) }`
		).join( ', ' ) } );`,
		''
	);
	return lines.join( '\n' );
}

const phpString = ( value ) =>
	`'${ String( value ).replace( /\\/g, '\\\\' ).replace( /'/g, "\\'" ) }'`;

function phpArray( entries, indent ) {
	const pad = '\t'.repeat( indent );
	const width = Math.max(
		...entries.map( ( [ key ] ) => phpString( key ).length )
	);
	return entries
		.map(
			( [ key, value ] ) =>
				`${ pad }${ phpString( key ).padEnd( width ) } => ${ value },`
		)
		.join( '\n' );
}

function buildPhp( tokens, literal, version ) {
	const phpValue = ( v ) =>
		typeof v === 'number' ? String( v ) : phpString( v );
	const flat = [ ...tokens.values() ].map( ( token ) => {
		const value = literal.get( token.path );
		if ( token.type === 'typography' ) {
			const v = ( key ) => value[ key ];
			return [
				token.path,
				phpString(
					`${ v( 'fontWeight' ) ?? 400 } ${ v( 'fontSize' ) }/${
						v( 'lineHeight' ) ?? 'normal'
					} ${ v( 'fontFamily' ) }`
				),
			];
		}
		return [ token.path, phpValue( value ) ];
	} );
	// PHP keys are snake_case (WPCS, R71); they mirror the SCSS variable names.
	const scheme = [ ...ADMIN_SCHEME, ...ADMIN_SCHEME_EXTRA ].map(
		( [ name, path ] ) => [
			name.replace( /-/g, '_' ),
			phpString( literal.get( path ) ),
		]
	);
	const top = [
		[ 'version', phpString( version ) ],
		[ 'tokens', `array(\n${ phpArray( flat, 2 ) }\n\t)` ],
		[ 'admin_scheme', `array(\n${ phpArray( scheme, 2 ) }\n\t)` ],
		[
			'admin_scheme_swatches',
			`array( ${ ADMIN_SWATCHES.map( ( p ) =>
				phpString( literal.get( p ) )
			).join( ', ' ) } )`,
		],
		[
			'admin_scheme_icons',
			`array(\n${ phpArray(
				ADMIN_ICONS.map( ( [ k, p ] ) => [
					k,
					phpString( literal.get( p ) ),
				] ),
				2
			) }\n\t)`,
		],
	];
	return `<?php
/**
 * Orbit UI design tokens ${ version } for PHP: email template colours and the
 * EditorialOrbit admin colour scheme (tokens.md §7, §11).
 *
 * ${ GENERATED }
 *
 * The file returns an array and defines nothing global. The free plugin build
 * copies it to build/orbit-tokens.php: \`$tokens = require $plugin_dir . 'build/orbit-tokens.php';\`
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

return array(
${ phpArray( top, 1 ) }
);
`;
}

/* ------------------------------------------------------------------ */
/* Main                                                                 */
/* ------------------------------------------------------------------ */

export function build( { src, out, check = false, quiet = false } ) {
	const log = quiet
		? () => {}
		: ( message ) => process.stdout.write( `${ message }\n` );
	let tree;
	try {
		tree = JSON.parse( readFileSync( src, 'utf8' ) );
	} catch ( error ) {
		throw new TokenError( `Can't read ${ src }: ${ error.message }` );
	}
	const version = tree.$extensions?.[ 'eo.version' ] ?? '0.0.0';
	const tokens = flatten( tree );
	checkReferences( tokens );
	const resolveToken = makeResolver( tokens );

	const literal = new Map();
	for ( const token of tokens.values() ) {
		literal.set(
			token.path,
			literalValue( token, resolveToken( token.path ) )
		);
	}

	const names = new Map();
	for ( const name of [
		...[ ...tokens.keys() ].map( cssVarName ),
		...aliasesFor( tokens ).map( ( [ a ] ) => a ),
	] ) {
		if ( names.has( name ) ) {
			throw new TokenError(
				`Two tokens produce the same CSS variable ${ name }.`
			);
		}
		names.set( name, true );
	}

	const results = contrastGate( tokens, resolveToken );
	const failures = results.filter( ( r ) => ! r.pass );
	if ( failures.length ) {
		throw new TokenError(
			`Contrast gate failed (${ failures.length } of ${ results.length } pairs below their minimum):\n` +
				failures
					.map(
						( f ) =>
							`  ${ f.path }: ${ f.ratio.toFixed( 2 ) }:1 (${
								f.fg
							} on ${ f.on } ${ f.bg }) is below the minimum ${
								f.min
							}:1`
					)
					.join( '\n' )
		);
	}
	const stale = results.filter(
		( r ) =>
			typeof r.declared === 'number' &&
			Math.abs( r.declared - r.ratio ) > 0.05
	);
	for ( const r of stale ) {
		log(
			`warning: ${ r.path } declares ratio ${
				r.declared
			} but measures ${ r.ratio.toFixed( 2 ) } on ${ r.on }`
		);
	}

	const contrastByPath = new Map( results.map( ( r ) => [ r.path, r ] ) );
	const outputs = {
		'dist/tokens.css': buildCss( tokens, contrastByPath, version ),
		'src/tokens.ts': buildTs( tokens, literal, version ),
		'scss/_admin-scheme.scss': buildScss( literal, version ),
		'php/tokens.php': buildPhp( tokens, literal, version ),
	};

	if ( check ) {
		// dist/ is build output (git-ignored); the other three files are committed.
		const outdated = Object.entries( outputs ).filter(
			( [ file, content ] ) => {
				if ( file.startsWith( 'dist/' ) ) {
					return false;
				}
				const target = join( out, file );
				return (
					! existsSync( target ) ||
					readFileSync( target, 'utf8' ) !== content
				);
			}
		);
		if ( outdated.length ) {
			throw new TokenError(
				`Generated files are out of date: ${ outdated
					.map( ( [ f ] ) => f )
					.join( ', ' ) }. Run \`npm run tokens\`.`
			);
		}
		log(
			`Tokens ${ version }: ${ tokens.size } tokens, ${ results.length } contrast pairs pass, outputs up to date.`
		);
		return { tokens, results, outputs };
	}

	for ( const [ file, content ] of Object.entries( outputs ) ) {
		const target = join( out, file );
		mkdirSync( dirname( target ), { recursive: true } );
		writeFileSync( target, content );
	}
	log(
		`Tokens ${ version }: ${ tokens.size } tokens, ${
			results.length
		} contrast pairs pass (lowest ${ Math.min(
			...results.map( ( r ) => r.ratio )
		).toFixed( 2 ) }:1).`
	);
	log( 'Colour-vision check (closest pair, CIEDE2000, Machado 2009):' );
	colourVisionReport( tokens, resolveToken ).forEach( log );
	log(
		`Wrote ${ Object.keys( outputs )
			.map( ( f ) => relative( process.cwd(), join( out, f ) ) )
			.join( ', ' ) }`
	);
	return { tokens, results, outputs };
}

if (
	process.argv[ 1 ] &&
	resolve( process.argv[ 1 ] ) === fileURLToPath( import.meta.url )
) {
	try {
		build( parseArgs( process.argv.slice( 2 ) ) );
	} catch ( error ) {
		if ( error instanceof TokenError ) {
			process.stderr.write( `build-tokens: ${ error.message }\n` );
			process.exit( 1 );
		}
		throw error;
	}
}

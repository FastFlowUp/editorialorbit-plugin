/**
 * Colour maths for runtime colours (custom statuses, EO-SET-002): tints and a text
 * colour that reaches 4.5:1 (EO-DS-008, TC-DS-008b). Built-in colours come from tokens.
 */
import { tokens } from '../tokens';

type Rgb = [ number, number, number ];

export const MIN_TEXT_CONTRAST = 4.5;

/** `#RGB` or `#RRGGBB` → [r, g, b]; undefined for anything else. */
export function parseHex( hex: string ): Rgb | undefined {
	const match = /^#?([0-9a-f]{3}|[0-9a-f]{6})$/i.exec( hex.trim() );
	if ( ! match ) {
		return undefined;
	}
	const digits =
		match[ 1 ].length === 3
			? match[ 1 ].replace( /./g, ( digit ) => digit + digit )
			: match[ 1 ];
	return [ 0, 2, 4 ].map( ( start ) =>
		parseInt( digits.slice( start, start + 2 ), 16 )
	) as Rgb;
}

export const toHex = ( rgb: Rgb ): string =>
	'#' +
	rgb
		.map( ( channel ) =>
			Math.round( channel ).toString( 16 ).padStart( 2, '0' )
		)
		.join( '' )
		.toUpperCase();

/** `amount` of `top` over `base` (0–1). */
const mix = ( base: Rgb, top: Rgb, amount: number ): Rgb =>
	base.map(
		( channel, index ) => channel + ( top[ index ] - channel ) * amount
	) as Rgb;

const luminance = ( rgb: Rgb ): number => {
	const [ r, g, b ] = rgb.map( ( channel ) => {
		const value = channel / 255;
		return value <= 0.03928
			? value / 12.92
			: Math.pow( ( value + 0.055 ) / 1.055, 2.4 );
	} );
	return 0.2126 * r + 0.7152 * g + 0.0722 * b;
};

/** WCAG contrast ratio of two hex colours. */
export function contrastRatio( a: string, b: string ): number {
	const first = parseHex( a );
	const second = parseHex( b );
	if ( ! first || ! second ) {
		return 1;
	}
	const [ light, dark ] = [ luminance( first ), luminance( second ) ].sort(
		( x, y ) => y - x
	);
	return ( light + 0.05 ) / ( dark + 0.05 );
}

/**
 * The pill colours of a custom status: a 12% tint of `color` on the surface, and the
 * colour itself darkened towards ink until the text reaches 4.5:1 on that tint.
 */
export function customStatusColors(
	color: string
): { bg: string; text: string; dot: string } | undefined {
	const rgb = parseHex( color );
	const surface = parseHex( tokens.color.surface ) as Rgb;
	const ink = parseHex( tokens.color.ink ) as Rgb;
	if ( ! rgb ) {
		return undefined;
	}
	const bg = toHex( mix( surface, rgb, 0.12 ) );
	let text = toHex( rgb );
	for (
		let step = 1;
		step <= 20 && contrastRatio( text, bg ) < MIN_TEXT_CONTRAST;
		step++
	) {
		text = toHex( mix( rgb, ink, step / 20 ) );
	}
	return { bg, text, dot: toHex( rgb ) };
}

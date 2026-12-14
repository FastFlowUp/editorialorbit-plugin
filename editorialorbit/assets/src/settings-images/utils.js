/**
 * Pure helpers for Settings › Images (SCR-IMG-01, 02, 04, 06).
 */
import { __, _n, sprintf } from '@wordpress/i18n';

export const FORMATS = [ 'jpeg', 'png', 'webp', 'avif', 'gif', 'svg', 'heic' ];

export const LABELS = {
	jpeg: 'JPEG',
	png: 'PNG',
	webp: 'WebP',
	avif: 'AVIF',
	gif: 'GIF',
	svg: 'SVG',
	heic: 'HEIC',
};

/**
 * One server-tools pill: its word and tone.
 *
 * @param {Object|undefined} format `{read, write}` from `GET /images/capabilities`.
 * @return {{word: string, tone: string}} `tone`: `yes`, `no` or `read`.
 */
export function pillState( format ) {
	if ( format?.read && format?.write ) {
		return { word: __( 'Yes', 'editorialorbit' ), tone: 'yes' };
	}
	if ( format?.read ) {
		return { word: __( 'Read only', 'editorialorbit' ), tone: 'read' };
	}
	return { word: __( 'No', 'editorialorbit' ), tone: 'no' };
}

/**
 * The editor line: "Imagick 7.1.1" or "GD 2.3.3".
 *
 * @param {Object} caps Capabilities.
 * @return {string} Text.
 */
export function editorLine( caps ) {
	if ( ! caps?.editor ) {
		return __( 'No image tools', 'editorialorbit' );
	}
	const name = caps.editor === 'imagick' ? 'Imagick' : 'GD';
	return caps.editor_version ? `${ name } ${ caps.editor_version }` : name;
}

/**
 * "Your server can't make AVIF files. …" for a format this server can't write.
 *
 * @param {string} format `webp` or `avif`.
 * @return {string} Sentence.
 */
export function cantWrite( format ) {
	return format === 'avif'
		? __(
				'Your server can’t make AVIF files. Ask your host to add AVIF support to Imagick or GD.',
				'editorialorbit'
		  )
		: __(
				'Your server can’t make WebP files. Ask your host to add WebP support to Imagick or GD.',
				'editorialorbit'
		  );
}

/**
 * Helper text for each quality preset.
 *
 * @param {string} preset `balanced`, `high` or `smallest`.
 * @return {string} Helper.
 */
export function qualityHelp( preset ) {
	switch ( preset ) {
		case 'high':
			return __(
				'High quality: for photography sites. Files are about half the size.',
				'editorialorbit'
			);
		case 'smallest':
			return __(
				'Smallest file: the fastest pages. Fine detail may look a little soft.',
				'editorialorbit'
			);
		default:
			return sprintf(
				/* translators: %s: a range of percentages, e.g. "60–80%". */
				__(
					'Balanced: good for most sites. Photos look the same and are usually %s smaller.',
					'editorialorbit'
				),
				'60–80%'
			);
	}
}

/**
 * Bytes as "1.8 MB".
 *
 * @param {number} bytes Bytes.
 * @return {string} Text.
 */
export function formatBytes( bytes ) {
	const value = Number( bytes ) || 0;
	const units = [ 'B', 'KB', 'MB', 'GB', 'TB' ];
	let size = value;
	let unit = 0;
	while ( size >= 1024 && unit < units.length - 1 ) {
		size /= 1024;
		unit += 1;
	}
	const digits = unit === 0 || size >= 100 ? 0 : 1;
	return `${ size.toFixed( digits ).replace( /\.0$/, '' ) } ${
		units[ unit ]
	}`;
}

/**
 * "about 3 hours", "about 12 min", "less than a minute".
 *
 * @param {number} seconds Seconds.
 * @return {string} Text.
 */
export function formatEta( seconds ) {
	const s = Math.max( 0, Math.round( Number( seconds ) || 0 ) );
	if ( s < 60 ) {
		return __( 'less than a minute', 'editorialorbit' );
	}
	const minutes = Math.round( s / 60 );
	if ( minutes < 60 ) {
		/* translators: %d: minutes. */
		return sprintf( __( 'about %d min', 'editorialorbit' ), minutes );
	}
	const hours = Math.floor( minutes / 60 );
	const rest = minutes % 60;
	if ( rest === 0 || hours >= 3 ) {
		return sprintf(
			/* translators: %d: hours. */
			_n( 'about %d hour', 'about %d hours', hours, 'editorialorbit' ),
			hours
		);
	}
	return sprintf(
		/* translators: 1: hours, 2: minutes. */
		__( 'about %1$d h %2$d min', 'editorialorbit' ),
		hours,
		rest
	);
}

/**
 * Estimated time for images not done yet, from 1.5 s per image until a run measures it.
 *
 * @param {number} count      Images.
 * @param {number} [perImage] Seconds per image.
 * @return {number} Seconds.
 */
export function estimateSeconds( count, perImage = 1.5 ) {
	return Math.max( 0, Number( count ) || 0 ) * perImage;
}

/**
 * Percent saved, rounded: 62.
 *
 * @param {number} before Bytes before.
 * @param {number} after  Bytes after.
 * @return {number} Percent, 0 when nothing was saved.
 */
export function savedPercent( before, after ) {
	const b = Number( before ) || 0;
	const a = Number( after ) || 0;
	if ( b <= 0 || a >= b ) {
		return 0;
	}
	return Math.round( ( ( b - a ) / b ) * 100 );
}

/**
 * Greatest common divisor.
 *
 * @param {number} a A.
 * @param {number} b B.
 * @return {number} GCD.
 */
function gcd( a, b ) {
	return b === 0 ? a : gcd( b, a % b );
}

/**
 * Ratio text for a size: "3 : 1", "1.91 : 1" when it doesn't reduce to small numbers.
 *
 * @param {number} width  Width.
 * @param {number} height Height.
 * @return {string} Ratio, or '' when a side is missing.
 */
export function ratioText( width, height ) {
	const w = parseInt( width, 10 );
	const h = parseInt( height, 10 );
	if ( ! w || ! h || w < 1 || h < 1 ) {
		return '';
	}
	const d = gcd( w, h );
	const rw = w / d;
	const rh = h / d;
	if ( rw <= 32 && rh <= 32 ) {
		return `${ rw } : ${ rh }`;
	}
	const value = w / h;
	return value >= 1
		? `${ Number( value.toFixed( 2 ) ) } : 1`
		: `1 : ${ Number( ( h / w ).toFixed( 2 ) ) }`;
}

/**
 * The machine name a new size gets: `eorb-newsletter-banner`.
 *
 * @param {string} name Name.
 * @return {string} Size name.
 */
export function sizeSlug( name ) {
	const slug = String( name || '' )
		.toLowerCase()
		.normalize( 'NFKD' )
		.replace( /[̀-ͯ]/g, '' )
		.replace( /[^a-z0-9]+/g, '-' )
		.replace( /^-+|-+$/g, '' )
		.slice( 0, 36 );
	return `eorb-${ slug.length >= 2 ? slug : 'size' }`;
}

/**
 * Field errors for the size drawer, before it is sent (the server checks again).
 *
 * @param {Object}        draft   `{name, width, height}`.
 * @param {Array<Object>} presets Existing sizes.
 * @param {string|null}   editing Slug being edited.
 * @return {Object} Field => message.
 */
export function validateSize( draft, presets, editing ) {
	const errors = {};
	const name = String( draft.name || '' ).trim();
	if ( name.length < 2 || name.length > 40 ) {
		errors.name = __( 'Use 2 to 40 characters.', 'editorialorbit' );
	} else {
		const taken = ( presets || [] ).find(
			( preset ) =>
				preset.slug !== editing &&
				preset.name.toLowerCase() === name.toLowerCase()
		);
		if ( taken ) {
			errors.name = sprintf(
				/* translators: %s: size name. */
				__( 'There’s already a size called %s.', 'editorialorbit' ),
				taken.name
			);
		}
	}
	[ 'width', 'height' ].forEach( ( side ) => {
		const value = Number( draft[ side ] );
		if ( ! Number.isInteger( value ) || value < 16 || value > 6000 ) {
			errors[ side ] =
				side === 'width'
					? __(
							'Width must be between 16 and 6000',
							'editorialorbit'
					  )
					: __(
							'Height must be between 16 and 6000',
							'editorialorbit'
					  );
		}
	} );
	return errors;
}

/**
 * "Social share image", "Featured image on connected sites", "Blocks only".
 *
 * @param {string[]} useFor Roles.
 * @return {string} Text.
 */
export function usedForText( useFor ) {
	const list = useFor || [];
	if ( list.includes( 'social' ) ) {
		return __( 'Social share image', 'editorialorbit' );
	}
	if ( list.includes( 'featured_sites' ) ) {
		return __( 'Featured image on connected sites', 'editorialorbit' );
	}
	return __( 'Blocks only', 'editorialorbit' );
}

/**
 * Field errors per resize input (the server sends one message for `resize`).
 *
 * @param {Object} resize `{on, max_width, max_height}`.
 * @return {{max_width?: string, max_height?: string}} Errors.
 */
export function resizeErrors( resize ) {
	const errors = {};
	if ( ! resize?.on ) {
		return errors;
	}
	[ 'max_width', 'max_height' ].forEach( ( side ) => {
		const value = Number( resize[ side ] );
		if ( ! Number.isInteger( value ) || value < 640 || value > 8000 ) {
			errors[ side ] = __( 'Use 640 to 8000 pixels.', 'editorialorbit' );
		}
	} );
	return errors;
}

/**
 * "{done} of {total} · about {eta} left".
 *
 * @param {Object} bulk `GET /images/bulk`.
 * @return {string} Text.
 */
export function progressText( bulk ) {
	const done = ( bulk?.done || 0 ) + ( bulk?.failed || 0 );
	return sprintf(
		/* translators: 1: images done, 2: images in the run, 3: time left, e.g. "about 3 hours". */
		__( '%1$s of %2$s · %3$s left', 'editorialorbit' ),
		done.toLocaleString(),
		( bulk?.total || 0 ).toLocaleString(),
		formatEta( bulk?.eta_seconds || 0 )
	);
}

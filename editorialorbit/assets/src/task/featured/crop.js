/**
 * The Edit image maths (SCR-WF-23, EO-WF-045, R221), kept free of React so it can be tested
 * on its own. Everything is in pixels of the **original** file after rotate and flip (the
 * "space" the server crops in: `FeaturedImage.edit` width × height, turned when the image
 * is on its side). The preview only scales these numbers.
 *
 * State: `{source: {width, height}, rotate: 0|90|180|270, flip: {h, v}, crop: {x, y, w, h},
 * ratio: 'free'|'16:9'|'1.91:1'|'1:1'|'4:5', size: {width, height}|null, lock: boolean}`.
 * `size` null means the result is the crop's own size.
 */
import { __, sprintf } from '@wordpress/i18n';

/** Smallest and largest side of the result (ImageVersionService::MIN_SIDE / MAX_SIDE). */
export const MIN_SIDE = 16;
export const MAX_SIDE = 6000;

/** A result whose shorter side is under this gets the "may look blurry" note. */
export const SMALL_SIDE = 200;

/** The basic ratios (M1); image sizes arrive in M3 (EO-WF-046). */
export const RATIOS = [
	{ value: 'free', ratio: null },
	{ value: '16:9', ratio: 16 / 9 },
	{ value: '1.91:1', ratio: 1.91 },
	{ value: '1:1', ratio: 1 },
	{ value: '4:5', ratio: 4 / 5 },
];

/**
 * The SegmentedControl options.
 *
 * @return {Object[]} `{value, label}`.
 */
export function ratioOptions() {
	return [
		{ value: 'free', label: __( 'Free', 'editorialorbit' ) },
		{ value: '16:9', label: '16:9' },
		{ value: '1.91:1', label: __( '1.91:1 (Social)', 'editorialorbit' ) },
		{ value: '1:1', label: '1:1' },
		{ value: '4:5', label: '4:5' },
	];
}

/**
 * @param {string} key Ratio key.
 * @return {number|null} Width / height, or null for Free.
 */
export function ratioOf( key ) {
	return (
		RATIOS.find( ( item ) => item.value === key )?.ratio ??
		EXTRA_RATIOS.get( key ) ??
		null
	);
}

/** Image sizes the crop extras add (EO-WF-046): key => width / height. */
const EXTRA_RATIOS = new Map();

/**
 * Make an image size a ratio the box keeps (EO-WF-046).
 *
 * @param {string} key   Ratio key (the size, e.g. `eorb-hero`).
 * @param {number} ratio Width / height.
 */
export function addRatio( key, ratio ) {
	if ( key && ratio > 0 ) {
		EXTRA_RATIOS.set( key, ratio );
	}
}

const clamp = ( value, min, max ) => Math.min( max, Math.max( min, value ) );

/**
 * The space's size: the original, turned when it's on its side.
 *
 * @param {Object} state State.
 * @return {{width: number, height: number}} Size.
 */
export function spaceOf( state ) {
	const { width, height } = state.source;
	return state.rotate % 180
		? { width: height, height: width }
		: { width, height };
}

/**
 * A fresh state for an original of this size: the whole image, Free, lock on.
 *
 * @param {number} width  Original width.
 * @param {number} height Original height.
 * @return {Object} State.
 */
export function initialState( width, height ) {
	const w = Math.max( 1, Math.round( width ) || 1 );
	const h = Math.max( 1, Math.round( height ) || 1 );
	return {
		source: { width: w, height: h },
		rotate: 0,
		flip: { h: false, v: false },
		crop: { x: 0, y: 0, w, h },
		ratio: 'free',
		size: null,
		lock: true,
	};
}

/**
 * Keep a box inside the space, whole pixels, at least 1 × 1.
 *
 * @param {Object} box   `{x, y, w, h}`.
 * @param {Object} space `{width, height}`.
 * @return {Object} Box.
 */
export function clampBox( box, space ) {
	const w = clamp( Math.round( box.w ), 1, space.width );
	const h = clamp( Math.round( box.h ), 1, space.height );
	return {
		x: clamp( Math.round( box.x ), 0, space.width - w ),
		y: clamp( Math.round( box.y ), 0, space.height - h ),
		w,
		h,
	};
}

/**
 * The largest box of a ratio that fits the space, centred on a point and kept inside.
 *
 * @param {number} ratio  Width / height.
 * @param {Object} space  `{width, height}`.
 * @param {Object} centre `{x, y}`.
 * @return {Object} Box.
 */
export function boxForRatio( ratio, space, centre ) {
	let w = space.width;
	let h = w / ratio;
	if ( h > space.height ) {
		h = space.height;
		w = h * ratio;
	}
	w = Math.max( 1, Math.round( w ) );
	h = Math.max( 1, Math.round( h ) );
	return clampBox(
		{ x: centre.x - w / 2, y: centre.y - h / 2, w, h },
		space
	);
}

const centreOf = ( box ) => ( { x: box.x + box.w / 2, y: box.y + box.h / 2 } );

/**
 * The ratio the result keeps: the chosen preset's, else the crop's.
 *
 * @param {Object} state State.
 * @return {number} Width / height.
 */
export function lockedRatio( state ) {
	return ratioOf( state.ratio ) ?? state.crop.w / state.crop.h;
}

/**
 * After the crop changed: an explicit size keeps its width (no larger than the crop) and
 * takes the crop's ratio.
 *
 * @param {Object} state State with the new crop.
 * @return {Object} State.
 */
function followCrop( state ) {
	if ( ! state.size ) {
		return state;
	}
	const ratio = lockedRatio( state );
	let width = Math.min( state.size.width, state.crop.w );
	let height = Math.round( width / ratio );
	if ( height > state.crop.h ) {
		height = state.crop.h;
		width = Math.round( height * ratio );
	}
	if ( width === state.crop.w && height === state.crop.h ) {
		return { ...state, size: null };
	}
	return { ...state, size: { width, height } };
}

/**
 * Choose a ratio: the box takes it, centred on the current box or a given point (the focal
 * point, EO-WF-046); Free keeps the box.
 *
 * @param {Object}  state    State.
 * @param {string}  key      Ratio key.
 * @param {?Object} [centre] `{x, y}` in space pixels.
 * @return {Object} State.
 */
export function setRatio( state, key, centre = null ) {
	const ratio = ratioOf( key );
	if ( ! ratio ) {
		return { ...state, ratio: 'free' };
	}
	const crop = boxForRatio(
		ratio,
		spaceOf( state ),
		centre || centreOf( state.crop )
	);
	return { ...state, ratio: key, crop, size: null };
}

/**
 * Choose an image size (EO-WF-046): its ratio, the box the extras placed (around the focal
 * point) and its width and height as the result's size.
 *
 * @param {Object} state         State.
 * @param {Object} pick          `{key, ratio, crop, width, height}`.
 * @param {string} pick.key      Size (`eorb-hero`).
 * @param {number} pick.ratio    Width / height.
 * @param {Object} [pick.crop]   Box in space pixels.
 * @param {number} [pick.width]  Width of the result.
 * @param {number} [pick.height] Height of the result.
 * @return {Object} State.
 */
export function setPreset( state, { key, ratio, crop, width, height } ) {
	addRatio( key, ratio );
	const box = crop
		? clampBox( crop, spaceOf( state ) )
		: boxForRatio( ratio, spaceOf( state ), centreOf( state.crop ) );
	return {
		...state,
		ratio: key,
		preset: key,
		crop: box,
		size: width && height ? { width, height } : null,
	};
}

/**
 * Move the box by a distance in space pixels, kept inside.
 *
 * @param {Object} state State.
 * @param {number} dx    Across.
 * @param {number} dy    Down.
 * @return {Object} State.
 */
export function moveCrop( state, dx, dy ) {
	const { crop } = state;
	return {
		...state,
		crop: clampBox(
			{ ...crop, x: crop.x + dx, y: crop.y + dy },
			spaceOf( state )
		),
	};
}

/**
 * Resize the box from a handle (`n`, `ne`, `e`, `se`, `s`, `sw`, `w`, `nw`) by a distance
 * in space pixels. The opposite side stays put; with a ratio (a preset, or Shift on Free)
 * the box keeps it and edge handles grow it around the middle of that edge.
 *
 * @param {Object}  start  The box when the drag started.
 * @param {string}  handle Handle.
 * @param {number}  dx     Across since the start.
 * @param {number}  dy     Down since the start.
 * @param {Object}  space  `{width, height}`.
 * @param {?number} ratio  Ratio to keep, or null.
 * @return {Object} Box.
 */
export function resizeBox( start, handle, dx, dy, space, ratio ) {
	const min = Math.min( MIN_SIDE, space.width, space.height );
	const west = handle.includes( 'w' );
	const east = handle.includes( 'e' );
	const north = handle.includes( 'n' );
	const south = handle.includes( 's' );
	const right = start.x + start.w;
	const bottom = start.y + start.h;

	if ( ! ratio ) {
		let { x, y, w, h } = start;
		if ( west ) {
			x = clamp( start.x + dx, 0, right - min );
			w = right - x;
		}
		if ( east ) {
			w = clamp( start.w + dx, min, space.width - start.x );
		}
		if ( north ) {
			y = clamp( start.y + dy, 0, bottom - min );
			h = bottom - y;
		}
		if ( south ) {
			h = clamp( start.h + dy, min, space.height - start.y );
		}
		return clampBox( { x, y, w, h }, space );
	}

	const minW = Math.max( min, min * ratio );
	// Room for the width the handle may reach, from the fixed side(s).
	let roomW;
	if ( west ) {
		roomW = right;
	} else if ( east ) {
		roomW = space.width - start.x;
	} else {
		const middle = start.x + start.w / 2;
		roomW = 2 * Math.min( middle, space.width - middle );
	}
	let roomH;
	if ( north ) {
		roomH = bottom;
	} else if ( south ) {
		roomH = space.height - start.y;
	} else {
		const middle = start.y + start.h / 2;
		roomH = 2 * Math.min( middle, space.height - middle );
	}
	const maxW = Math.min( roomW, roomH * ratio );

	let w;
	if ( ( west || east ) && ( north || south ) ) {
		// Corner: follow whichever way the pointer went further.
		const byX = start.w + ( west ? -dx : dx );
		const byY = ( start.h + ( north ? -dy : dy ) ) * ratio;
		w = Math.abs( byX - start.w ) >= Math.abs( byY - start.w ) ? byX : byY;
	} else if ( west || east ) {
		w = start.w + ( west ? -dx : dx );
	} else {
		w = ( start.h + ( north ? -dy : dy ) ) * ratio;
	}
	w = clamp( w, Math.min( minW, maxW ), maxW );
	const h = w / ratio;

	let x;
	if ( west ) {
		x = right - w;
	} else if ( east ) {
		x = start.x;
	} else {
		x = start.x + start.w / 2 - w / 2;
	}
	let y;
	if ( north ) {
		y = bottom - h;
	} else if ( south ) {
		y = start.y;
	} else {
		y = start.y + start.h / 2 - h / 2;
	}
	return clampBox( { x, y, w, h }, space );
}

/**
 * Set a new crop box (from a drag) and let an explicit size follow it.
 *
 * @param {Object} state State.
 * @param {Object} box   Box.
 * @return {Object} State.
 */
export function setCrop( state, box ) {
	return followCrop( { ...state, crop: clampBox( box, spaceOf( state ) ) } );
}

/**
 * Turn the picture 90° the way the person sees it. With one flip on, a visible turn to the
 * right is a turn to the left of the original (the flip mirrors it), so the stored rotation
 * goes the other way; the box turns with the picture.
 *
 * @param {Object} state     State.
 * @param {string} direction `right` (clockwise) or `left`.
 * @return {Object} State.
 */
export function turn( state, direction ) {
	const space = spaceOf( state );
	const { x, y, w, h } = state.crop;
	const clockwise = direction === 'right';
	const crop = clockwise
		? { x: space.height - ( y + h ), y: x, w: h, h: w }
		: { x: y, y: space.width - ( x + w ), w: h, h: w };
	const mirrored = state.flip.h !== state.flip.v;
	const step = clockwise !== mirrored ? 90 : 270;
	const next = {
		...state,
		rotate: ( state.rotate + step ) % 360,
		crop,
	};
	const size = state.size
		? { width: state.size.height, height: state.size.width }
		: null;
	const ratio = ratioOf( state.ratio );
	// A preset turned on its side isn't that preset any more (4:5 becomes 5:4).
	return {
		...next,
		size,
		crop: clampBox( crop, spaceOf( next ) ),
		ratio: ratio && ratio !== 1 ? 'free' : state.ratio,
	};
}

/**
 * Mirror the picture the way the person sees it; the box mirrors with it.
 *
 * @param {Object} state State.
 * @param {string} axis  `h` (left to right) or `v` (upside down).
 * @return {Object} State.
 */
export function mirror( state, axis ) {
	const space = spaceOf( state );
	const { x, y, w, h } = state.crop;
	const crop =
		axis === 'h'
			? { x: space.width - x - w, y, w, h }
			: { x, y: space.height - y - h, w, h };
	return {
		...state,
		flip: { ...state.flip, [ axis ]: ! state.flip[ axis ] },
		crop,
	};
}

/**
 * The result's size: the explicit one, else the crop's.
 *
 * @param {Object} state State.
 * @return {{width: number, height: number}} Size.
 */
export function resultSize( state ) {
	return state.size || { width: state.crop.w, height: state.crop.h };
}

/**
 * Change Width or Height. With Lock ratio on the other follows; with it off the other stays
 * and the crop box takes the new shape (centred, as large as fits).
 *
 * @param {Object} state State.
 * @param {string} side  `width` or `height`.
 * @param {number} value Pixels typed.
 * @return {Object} State (with `size` as typed, even when out of range: sizeError says why).
 */
export function setSize( state, side, value ) {
	const number = Math.round( Number( value ) ) || 0;
	if ( state.lock ) {
		const ratio = lockedRatio( state );
		const size =
			side === 'width'
				? { width: number, height: Math.round( number / ratio ) }
				: { width: Math.round( number * ratio ), height: number };
		return { ...state, size };
	}
	const size = { ...resultSize( state ), [ side ]: number };
	// Half-typed numbers ("1" on the way to "1200") don't reshape the box yet.
	if ( size.width < MIN_SIDE || size.height < MIN_SIDE ) {
		return { ...state, size };
	}
	const crop = boxForRatio(
		size.width / size.height,
		spaceOf( state ),
		centreOf( state.crop )
	);
	return { ...state, size, crop, ratio: 'free' };
}

/**
 * Why the size can't be used, or ''.
 *
 * @param {Object} state State.
 * @return {string} Message.
 */
export function sizeError( state ) {
	const { width, height } = resultSize( state );
	if (
		width < MIN_SIDE ||
		height < MIN_SIDE ||
		width > MAX_SIDE ||
		height > MAX_SIDE
	) {
		return sprintf(
			/* translators: 1: smallest size, 2: largest size, in pixels. */
			__( 'Use sizes from %1$d to %2$d pixels.', 'editorialorbit' ),
			MIN_SIDE,
			MAX_SIDE
		);
	}
	if ( width > state.crop.w || height > state.crop.h ) {
		return sprintf(
			/* translators: 1: crop width, 2: crop height, in pixels. */
			__(
				'Can’t be larger than the crop (%1$d × %2$d).',
				'editorialorbit'
			),
			state.crop.w,
			state.crop.h
		);
	}
	return '';
}

/**
 * Whether the result's shorter side is under 200 pixels.
 *
 * @param {Object} state State.
 * @return {boolean} Small.
 */
export function isSmall( state ) {
	const { width, height } = resultSize( state );
	return Math.min( width, height ) < SMALL_SIDE;
}

/**
 * Whether anything differs from the original.
 *
 * @param {Object} state State.
 * @return {boolean} Changed.
 */
export function hasChanges( state ) {
	const { crop } = state;
	const space = spaceOf( state );
	const size = resultSize( state );
	return (
		state.rotate !== 0 ||
		state.flip.h ||
		state.flip.v ||
		crop.x !== 0 ||
		crop.y !== 0 ||
		crop.w !== space.width ||
		crop.h !== space.height ||
		size.width !== crop.w ||
		size.height !== crop.h
	);
}

/**
 * The `POST /images/{id}/edit` body (R221).
 *
 * @param {Object} state State.
 * @return {Object} `{crop, rotate, flip, resize?, preset?}`.
 */
export function editBody( state ) {
	const size = resultSize( state );
	const body = {
		crop: { ...state.crop },
		rotate: state.rotate,
		flip: { h: state.flip.h, v: state.flip.v },
	};
	if ( size.width !== state.crop.w || size.height !== state.crop.h ) {
		body.resize = { width: size.width, height: size.height };
	}
	if ( state.preset && state.ratio === state.preset ) {
		body.preset = state.preset;
	}
	return body;
}

/**
 * A key on the crop box: arrows move one preview pixel (Shift ten), Alt+arrows resize from
 * the bottom-right corner (keeping the ratio when there is one).
 *
 * @param {Object} state State.
 * @param {Object} event `{key, shiftKey, altKey}`.
 * @param {number} scale Space pixels per preview pixel.
 * @return {Object|null} The new state, or null when the key isn't ours.
 */
export function keyCrop( state, event, scale = 1 ) {
	const moves = {
		ArrowLeft: [ -1, 0 ],
		ArrowRight: [ 1, 0 ],
		ArrowUp: [ 0, -1 ],
		ArrowDown: [ 0, 1 ],
	};
	const move = moves[ event.key ];
	if ( ! move ) {
		return null;
	}
	const step = Math.max(
		1,
		Math.round( ( event.shiftKey ? 10 : 1 ) * scale )
	);
	const [ dx, dy ] = [ move[ 0 ] * step, move[ 1 ] * step ];
	if ( ! event.altKey ) {
		return moveCrop( state, dx, dy );
	}
	const ratio = ratioOf( state.ratio );
	const box = ratio
		? resizeBox(
				state.crop,
				'se',
				dx || dy * ratio,
				0,
				spaceOf( state ),
				ratio
		  )
		: resizeBox( state.crop, 'se', dx, dy, spaceOf( state ), null );
	return setCrop( state, box );
}

/**
 * The crop box's name for screen readers: "Crop area, 2280 by 1194 pixels".
 *
 * @param {Object} crop Box.
 * @return {string} Name.
 */
export function cropLabel( crop ) {
	return sprintf(
		/* translators: 1: width, 2: height, in pixels. */
		__( 'Crop area, %1$d by %2$d pixels', 'editorialorbit' ),
		crop.w,
		crop.h
	);
}

/**
 * The CSS transform that shows the original turned and mirrored (rotate first, then flip,
 * like the server).
 *
 * @param {Object} state State.
 * @return {string} Transform.
 */
export function previewTransform( state ) {
	const sx = state.flip.h ? -1 : 1;
	const sy = state.flip.v ? -1 : 1;
	return `translate(-50%, -50%) scale(${ sx }, ${ sy }) rotate(${ state.rotate }deg)`;
}

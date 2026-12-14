/**
 * The browser port of `Presets\CropBox::compute()` (images.md §5.1): the crop box of a size
 * around a focal point, the same as the file the server makes. Tested against the shared
 * fixture table `tests/fixtures/crop-boxes.json`.
 */

/**
 * PHP's round(): half away from zero.
 *
 * @param {number} value Value.
 * @return {number} Rounded.
 */
function phpRound( value ) {
	return value < 0 ? -Math.round( -value ) : Math.round( value );
}

/**
 * @param {number}                      origW Original width.
 * @param {number}                      origH Original height.
 * @param {number}                      destW Size width.
 * @param {number}                      destH Size height.
 * @param {{x: number, y: number}|null} focal Focal point as fractions, null for the centre.
 * @return {{box: {x: number, y: number, w: number, h: number}, delivered: {w: number, h: number}, upscaled: boolean}|null} Result.
 */
export function cropBox( origW, origH, destW, destH, focal = null ) {
	if ( origW <= 0 || origH <= 0 || destW <= 0 || destH <= 0 ) {
		return null;
	}
	const newW = Math.min( destW, origW );
	const newH = Math.min( destH, origH );
	const ratio = Math.max( newW / origW, newH / origH );
	const cropW = phpRound( newW / ratio );
	const cropH = phpRound( newH / ratio );

	let x;
	let y;
	if ( ! focal ) {
		x = Math.floor( ( origW - cropW ) / 2 );
		y = Math.floor( ( origH - cropH ) / 2 );
	} else {
		const fx = Math.max( 0, Math.min( 1, Number( focal.x ) ) );
		const fy = Math.max( 0, Math.min( 1, Number( focal.y ) ) );
		x = phpRound( fx * origW - cropW / 2 );
		y = phpRound( fy * origH - cropH / 2 );
		x = Math.max( 0, Math.min( origW - cropW, x ) );
		y = Math.max( 0, Math.min( origH - cropH, y ) );
	}

	return {
		box: { x, y, w: cropW, h: cropH },
		delivered: { w: newW, h: newH },
		upscaled: origW >= destW && origH >= destH,
	};
}

/**
 * CSS for a preview box showing the crop of a scaled image (`width`, `left`, `top` in %).
 *
 * @param {{x: number, y: number, w: number, h: number}} box   Crop box in original pixels.
 * @param {number}                                       origW Original width.
 * @param {number}                                       origH Original height.
 * @return {{width: string, height: string, left: string, top: string}} Style.
 */
export function previewStyle( box, origW, origH ) {
	return {
		width: `${ ( origW / box.w ) * 100 }%`,
		height: `${ ( origH / box.h ) * 100 }%`,
		left: `${ ( -box.x / box.w ) * 100 }%`,
		top: `${ ( -box.y / box.h ) * 100 }%`,
	};
}

/**
 * Move a point by keyboard: 1% per arrow, 10% with Shift.
 *
 * @param {{x: number, y: number}} point Point.
 * @param {string}                 key   `ArrowLeft`, … .
 * @param {boolean}                shift Shift held.
 * @return {{x: number, y: number}|null} New point, or null for other keys.
 */
export function nudge( point, key, shift ) {
	const step = shift ? 0.1 : 0.01;
	const clamp = ( value ) =>
		Math.max( 0, Math.min( 1, Math.round( value * 10000 ) / 10000 ) );
	switch ( key ) {
		case 'ArrowLeft':
			return { x: clamp( point.x - step ), y: point.y };
		case 'ArrowRight':
			return { x: clamp( point.x + step ), y: point.y };
		case 'ArrowUp':
			return { x: point.x, y: clamp( point.y - step ) };
		case 'ArrowDown':
			return { x: point.x, y: clamp( point.y + step ) };
		default:
			return null;
	}
}

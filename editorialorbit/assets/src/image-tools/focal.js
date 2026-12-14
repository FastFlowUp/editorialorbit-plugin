/**
 * The focal point in Edit image (EO-WF-046, images.md §5.2): where it sits once the picture is
 * turned and mirrored (the same steps as the server's `Presets\FocalCarry::map`), and the box
 * of an image size around it (`cropBox`, the same maths as `FocalCrop`).
 */
import { cropBox } from './cropBox';

/**
 * Turn clockwise by `rotate` degrees, then mirror (`flip.h` left to right, `flip.v` upside down).
 *
 * @param {{x: number, y: number}}   point  Fractions of the original.
 * @param {number}                   rotate 0, 90, 180 or 270.
 * @param {{h: boolean, v: boolean}} flip   Mirror.
 * @return {{x: number, y: number}} Fractions of the turned, mirrored picture.
 */
export function focalInSpace( point, rotate = 0, flip = {} ) {
	let { x, y } = point;
	switch ( ( ( rotate % 360 ) + 360 ) % 360 ) {
		case 90:
			[ x, y ] = [ 1 - y, x ];
			break;
		case 180:
			[ x, y ] = [ 1 - x, 1 - y ];
			break;
		case 270:
			[ x, y ] = [ y, 1 - x ];
			break;
	}
	if ( flip.h ) {
		x = 1 - x;
	}
	if ( flip.v ) {
		y = 1 - y;
	}
	return { x, y };
}

/**
 * The box of an image size placed around the focal point: the size's ratio, as large as the
 * picture allows (a smaller picture keeps the ratio), clamped to the edges.
 *
 * @param {{width: number, height: number}} space Picture size (turned).
 * @param {{width: number, height: number}} size  Image size.
 * @param {?{x: number, y: number}}         focal Fractions, or null for the centre.
 * @return {{x: number, y: number, w: number, h: number}|null} Box.
 */
export function sizeBox( space, size, focal ) {
	if ( ! size.width || ! size.height ) {
		return null;
	}
	const fit = Math.min(
		1,
		space.width / size.width,
		space.height / size.height
	);
	const result = cropBox(
		space.width,
		space.height,
		Math.max( 1, Math.floor( size.width * fit ) ),
		Math.max( 1, Math.floor( size.height * fit ) ),
		focal
	);
	return result ? result.box : null;
}

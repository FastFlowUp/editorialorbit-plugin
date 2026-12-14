/**
 * The focal-point control (SCR-IMG-03): the image with a marker people drag, touch or move with
 * the arrow keys (1%, Shift 10%). Shared by Focal point in File details and the featured image
 * on the task page (EO-IMG-013, EO-WF-040). A `slider` with "Focal point, 62% across, 38% down".
 */
import { useCallback, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { nudge } from './cropBox';

/**
 * "Focal point, 52% across, 38% down".
 *
 * @param {{x: number, y: number}} point Point.
 * @return {string} Text.
 */
export function pointText( point ) {
	return sprintf(
		/* translators: 1: percent across, 2: percent down. */
		__( 'Focal point, %1$d%% across, %2$d%% down', 'editorialorbit' ),
		Math.round( point.x * 100 ),
		Math.round( point.y * 100 )
	);
}

/**
 * @param {Object}   props
 * @param {string}   props.src         Image URL.
 * @param {Object}   props.point       `{x, y}` fractions.
 * @param {Function} props.onChange    `( point ) => void`.
 * @param {boolean}  [props.disabled]  Read-only.
 * @param {string}   [props.className] Extra class on the frame.
 * @param {Object}   [props.style]     Style on the frame.
 */
export default function FocalMarker( {
	src,
	point,
	onChange,
	disabled = false,
	className = '',
	style,
} ) {
	const frame = useRef( null );
	const dragging = useRef( false );
	const [ loaded, setLoaded ] = useState( false );
	const active = loaded && ! disabled;

	const fromEvent = useCallback(
		( event ) => {
			const rect = frame.current?.getBoundingClientRect();
			if ( ! rect || rect.width === 0 ) {
				return;
			}
			const clamp = ( value ) =>
				Math.round( Math.max( 0, Math.min( 1, value ) ) * 10000 ) /
				10000;
			onChange( {
				x: clamp( ( event.clientX - rect.left ) / rect.width ),
				y: clamp( ( event.clientY - rect.top ) / rect.height ),
			} );
		},
		[ onChange ]
	);

	return (
		<div
			className={ `eo-img-tools__frame ${ className }`.trim() }
			style={ style }
			ref={ frame }
			data-disabled={ active ? undefined : 'true' }
			onPointerDown={ ( event ) => {
				if ( ! active ) {
					return;
				}
				dragging.current = true;
				event.currentTarget.setPointerCapture?.( event.pointerId );
				fromEvent( event );
			} }
			onPointerMove={ ( event ) =>
				dragging.current && fromEvent( event )
			}
			onPointerUp={ () => {
				dragging.current = false;
			} }
			onPointerCancel={ () => {
				dragging.current = false;
			} }
		>
			<img
				src={ src }
				alt=""
				draggable={ false }
				onLoad={ () => setLoaded( true ) }
			/>
			<button
				type="button"
				className="eo-img-tools__marker"
				style={ {
					left: `${ point.x * 100 }%`,
					top: `${ point.y * 100 }%`,
				} }
				disabled={ ! active }
				role="slider"
				aria-label={ __( 'Focal point', 'editorialorbit' ) }
				aria-orientation="horizontal"
				aria-valuemin={ 0 }
				aria-valuemax={ 100 }
				aria-valuenow={ Math.round( point.x * 100 ) }
				aria-valuetext={ pointText( point ) }
				onKeyDown={ ( event ) => {
					const next = nudge( point, event.key, event.shiftKey );
					if ( next ) {
						event.preventDefault();
						onChange( next );
					}
				} }
			/>
		</div>
	);
}

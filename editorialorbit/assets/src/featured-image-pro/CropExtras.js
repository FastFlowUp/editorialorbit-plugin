/**
 * Image sizes and the focal point in Edit image (SCR-WF-23, EO-WF-046, R66).
 *
 * `Sizes` lists every enabled cropping image size after the basic ratios (Social, Hero,
 * Square, then custom ones, from `GET /images/presets`); choosing one places the box with
 * `sizeBox` around the image's focal point and fills Width and Height with the size. `Focal`
 * shows the focal point on the canvas (read-only), turned and mirrored with the picture.
 */
import { useEffect, useId, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Select } from '@editorialorbit/ui';
import { focalInSpace, sizeBox } from '../image-tools/focal';
import { pointText } from '../image-tools/FocalMarker';

const presetsCache = new Map();
const focalCache = new Map();

/**
 * The attachment ID of a FeaturedImage or a Library image.
 *
 * @param {Object} image Image.
 * @return {number} ID.
 */
const idOf = ( image ) => Number( image?.attachment_id || image?.id || 0 );

/**
 * Enabled cropping sizes, built-ins first (cached per page).
 *
 * @param {Function} api REST client.
 * @return {Promise<Object[]>} Sizes.
 */
export function loadSizes( api ) {
	if ( ! presetsCache.has( api ) ) {
		presetsCache.set(
			api,
			api( '/images/presets' )
				.then( ( list ) =>
					( Array.isArray( list ) ? list : [] ).filter(
						( preset ) => preset.enabled && preset.crop
					)
				)
				.catch( () => {
					presetsCache.delete( api );
					return [];
				} )
		);
	}
	return presetsCache.get( api );
}

/**
 * The image's saved focal point, or null (cached per image).
 *
 * @param {Function} api REST client.
 * @param {number}   id  Attachment.
 * @return {Promise<Object|null>} Point.
 */
export function loadFocal( api, id ) {
	if ( ! focalCache.has( id ) ) {
		focalCache.set(
			id,
			api( `/images/${ id }` )
				.then( ( answer ) => answer?.focal_point || null )
				.catch( () => null )
		);
	}
	return focalCache.get( id );
}

/**
 * The image's focal point, turned with the picture, in space pixels; the dialog places basic
 * ratios around it.
 *
 * @param {Object}   image Image.
 * @param {Object}   state Edit state (`rotate`, `flip`, `source`).
 * @param {Function} api   REST client.
 * @return {Promise<{x: number, y: number}|null>} Point.
 */
export async function focalCentre( image, state, api ) {
	const point = await loadFocal( api, idOf( image ) );
	if ( ! point ) {
		return null;
	}
	const turned = focalInSpace( point, state.rotate, state.flip );
	const side = state.rotate % 180 !== 0;
	const width = side ? state.source.height : state.source.width;
	const height = side ? state.source.width : state.source.height;
	return { x: turned.x * width, y: turned.y * height };
}

/** Tests: forget what was loaded. */
export function resetCaches() {
	presetsCache.clear();
	focalCache.clear();
}

/**
 * The option label "Hero · 1920 × 800".
 *
 * @param {Object} preset Size.
 * @return {string} Label.
 */
export function presetLabel( preset ) {
	return sprintf(
		/* translators: 1: size name, 2: width, 3: height, in pixels. */
		__( '%1$s · %2$d × %3$d', 'editorialorbit' ),
		preset.name,
		preset.width,
		preset.height
	);
}

/**
 * @param {Object} api REST client.
 * @return {Function} The `Sizes` slot.
 */
export function makeSizes( api ) {
	/**
	 * @param {Object}   props
	 * @param {Object}   props.image  Image.
	 * @param {Object}   props.state  Edit state.
	 * @param {Function} props.onPick `( {key, ratio, crop, width, height} ) => void`.
	 */
	return function Sizes( { image, state, onPick } ) {
		const [ sizes, setSizes ] = useState( null );
		const id = useId();

		useEffect( () => {
			let live = true;
			loadSizes( api ).then( ( list ) => live && setSizes( list ) );
			loadFocal( api, idOf( image ) );
			return () => {
				live = false;
			};
		}, [ image ] );

		if ( sizes && sizes.length === 0 ) {
			return null;
		}
		const current = sizes?.find(
			( preset ) => preset.size === state?.ratio
		);

		const pick = async ( value ) => {
			const preset = sizes.find( ( item ) => item.size === value );
			if ( ! preset || ! state ) {
				return;
			}
			const point = await loadFocal( api, idOf( image ) );
			const side = state.rotate % 180 !== 0;
			const space = side
				? { width: state.source.height, height: state.source.width }
				: { width: state.source.width, height: state.source.height };
			const crop = sizeBox(
				space,
				preset,
				point ? focalInSpace( point, state.rotate, state.flip ) : null
			);
			onPick( {
				key: preset.size,
				ratio: preset.width / preset.height,
				crop,
				width: preset.width,
				height: preset.height,
			} );
		};

		return (
			<div className="eo-image-edit__group">
				<span className="eo-image-edit__label" id={ `${ id }-sizes` }>
					{ __( 'Image sizes', 'editorialorbit' ) }
				</span>
				<Select
					aria-labelledby={ `${ id }-sizes` }
					size="sm"
					loading={ ! sizes }
					placeholder={ __( 'Choose a size', 'editorialorbit' ) }
					value={ current ? current.size : '' }
					options={ ( sizes || [] ).map( ( preset ) => ( {
						value: preset.size,
						label: presetLabel( preset ),
					} ) ) }
					onChange={ pick }
					className="eo-image-edit__sizes"
				/>
			</div>
		);
	};
}

/**
 * @param {Object} api REST client.
 * @return {Function} The `Focal` slot.
 */
export function makeFocal( api ) {
	/**
	 * @param {Object} props
	 * @param {Object} props.image Image.
	 * @param {Object} props.state Edit state.
	 */
	return function Focal( { image, state } ) {
		const [ point, setPoint ] = useState( null );

		useEffect( () => {
			let live = true;
			loadFocal( api, idOf( image ) ).then(
				( found ) => live && setPoint( found )
			);
			return () => {
				live = false;
			};
		}, [ image ] );

		if ( ! point || ! state ) {
			return null;
		}
		const shown = focalInSpace( point, state.rotate, state.flip );
		return (
			<span
				className="eo-image-edit__focal"
				role="img"
				aria-label={ pointText( point ) }
				style={ {
					left: `${ shown.x * 100 }%`,
					top: `${ shown.y * 100 }%`,
				} }
			/>
		);
	};
}

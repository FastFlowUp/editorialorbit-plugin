/**
 * Add or edit an image size (SCR-IMG-02; EO-IMG-012).
 */
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import {
	Banner,
	Button,
	Checkbox,
	Drawer,
	FormField,
	Input,
	Radio,
	RadioGroup,
} from '@editorialorbit/ui';
import { errorMessage } from '../common/api';
import { cropBox, previewStyle } from '../image-tools/cropBox';
import { ratioText, sizeSlug, validateSize } from './utils';

/**
 * The most recent Library image with a focal point (else the most recent image), for the
 * preview: `{url, width, height, focal}` or null.
 *
 * @param {Function} api REST client.
 * @return {Promise<Object|null>} Sample.
 */
export async function previewSample( api ) {
	let images = [];
	try {
		images = await apiFetch( {
			path: '/wp/v2/media?media_type=image&per_page=5&orderby=date&order=desc&_fields=id,source_url,media_details,mime_type',
		} );
	} catch ( error ) {
		return null;
	}
	const usable = ( Array.isArray( images ) ? images : [] ).filter(
		( image ) =>
			image.mime_type !== 'image/svg+xml' &&
			image.media_details?.width > 0 &&
			image.media_details?.height > 0
	);
	if ( ! usable.length ) {
		return null;
	}
	const shape = ( image, focal ) => ( {
		url: image.source_url,
		width: image.media_details.width,
		height: image.media_details.height,
		focal: focal || null,
	} );
	for ( const image of usable ) {
		try {
			const details = await api( `/images/${ image.id }` );
			if ( details?.focal_point ) {
				return shape( image, details.focal_point );
			}
		} catch ( error ) {
			// Not one this person can edit, or not optimised: try the next.
		}
	}
	return shape( usable[ 0 ], null );
}

/**
 * Preview (SCR-IMG-02): the sample image cut to the size around its focal point, or scaled
 * inside it. Decorative help; the form never needs it.
 *
 * @param {Object}      props
 * @param {Object|null} props.sample `previewSample()`; undefined while loading.
 * @param {string}      props.name   Size name.
 * @param {number}      props.width  Width.
 * @param {number}      props.height Height.
 * @param {boolean}     props.crop   Crop to fit.
 */
function SizePreview( { sample, name, width, height, crop } ) {
	const valid = width >= 16 && height >= 16;
	const alt = sprintf(
		/* translators: %s: size name, e.g. "Newsletter banner". */
		__( 'Preview of %s crop', 'editorialorbit' ),
		name || __( 'this size', 'editorialorbit' )
	);
	let body = null;
	if ( sample === null ) {
		body = (
			<span className="eo-img__preview-frame is-empty">
				{ __( 'Upload an image to see a preview.', 'editorialorbit' ) }
			</span>
		);
	} else if ( sample && valid && crop ) {
		const result = cropBox(
			sample.width,
			sample.height,
			width,
			height,
			sample.focal
		);
		body = result && (
			<span
				className="eo-img__preview-frame"
				style={ { aspectRatio: `${ width } / ${ height }` } }
			>
				<img
					src={ sample.url }
					alt={ alt }
					style={ previewStyle(
						result.box,
						sample.width,
						sample.height
					) }
				/>
			</span>
		);
	} else if ( sample && valid ) {
		body = (
			<span
				className="eo-img__preview-frame is-fit"
				style={ { aspectRatio: `${ width } / ${ height }` } }
			>
				<img src={ sample.url } alt={ alt } />
			</span>
		);
	}

	return (
		<div className="eo-img__preview">
			<span className="eo-img__preview-label">
				{ __( 'Preview', 'editorialorbit' ) }
			</span>
			{ body }
		</div>
	);
}

const EMPTY = {
	name: '',
	width: '',
	height: '',
	crop: true,
	use_for: [ 'blocks' ],
};

/**
 * @param {Object}        props
 * @param {boolean}       props.open     Open.
 * @param {Object|null}   props.editing  Size being edited, or null to add.
 * @param {Array<Object>} props.presets  Every size.
 * @param {Function}      props.api      REST client.
 * @param {Function}      props.onClose  Close.
 * @param {Function}      props.onSaved  `( preset, added ) => void`.
 * @param {Object}        props.returnTo Ref to focus after closing.
 */
export default function SizeDrawer( {
	open,
	editing,
	presets,
	api,
	onClose,
	onSaved,
	returnTo,
} ) {
	const [ draft, setDraft ] = useState( EMPTY );
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( false );
	const [ failure, setFailure ] = useState( '' );
	// `undefined` while loading, `null` when the Library has no image.
	const [ sample, setSample ] = useState( undefined );

	useEffect( () => {
		if ( ! open || sample !== undefined ) {
			return undefined;
		}
		let live = true;
		previewSample( api ).then( ( found ) => live && setSample( found ) );
		return () => {
			live = false;
		};
	}, [ open, sample, api ] );

	useEffect( () => {
		if ( open ) {
			setDraft(
				editing
					? {
							name: editing.name,
							width: String( editing.width ),
							height: String( editing.height ),
							crop: editing.crop,
							use_for: editing.use_for.length
								? editing.use_for
								: [ 'blocks' ],
					  }
					: EMPTY
			);
			setErrors( {} );
			setFailure( '' );
		}
	}, [ open, editing ] );

	const set = ( key ) => ( value ) => {
		setDraft( ( current ) => ( { ...current, [ key ]: value } ) );
		setErrors( ( current ) => ( { ...current, [ key ]: undefined } ) );
	};

	const save = async () => {
		const found = validateSize(
			{
				...draft,
				width: Number( draft.width ),
				height: Number( draft.height ),
			},
			presets,
			editing?.slug || null
		);
		if ( Object.keys( found ).length ) {
			setErrors( found );
			return;
		}
		setBusy( true );
		setFailure( '' );
		const data = {
			name: draft.name.trim(),
			width: Number( draft.width ),
			height: Number( draft.height ),
			crop: draft.crop,
			use_for: draft.use_for.filter( ( role ) => role !== 'blocks' ),
		};
		try {
			const saved = editing
				? await api( `/images/presets/${ editing.slug }`, {
						method: 'PUT',
						data,
				  } )
				: await api( '/images/presets', { method: 'POST', data } );
			onSaved( saved, ! editing );
		} catch ( error ) {
			if ( error?.data?.params ) {
				setErrors( error.data.params );
			} else {
				setFailure( errorMessage( error ) );
			}
		} finally {
			setBusy( false );
		}
	};

	const ratio = ratioText( draft.width, draft.height );
	const toggleRole = ( role ) => ( checked ) =>
		set( 'use_for' )(
			checked
				? [ ...draft.use_for.filter( ( r ) => r !== role ), role ]
				: draft.use_for.filter( ( r ) => r !== role )
		);

	return (
		<Drawer
			open={ open }
			onOpenChange={ ( next ) => ! next && onClose() }
			title={
				editing
					? sprintf(
							/* translators: %s: size name. */
							__( 'Edit %s', 'editorialorbit' ),
							editing.name
					  )
					: __( 'Add image size', 'editorialorbit' )
			}
			finalFocus={ returnTo }
			footer={
				<>
					<Button variant="secondary" onClick={ onClose }>
						{ __( 'Cancel', 'editorialorbit' ) }
					</Button>
					<Button variant="primary" onClick={ save } loading={ busy }>
						{ editing
							? __( 'Save size', 'editorialorbit' )
							: __( 'Add size', 'editorialorbit' ) }
					</Button>
				</>
			}
		>
			<div className="eo-img__drawer">
				{ failure && <Banner kind="error">{ failure }</Banner> }
				{ editing?.builtin && (
					<Banner kind="info">
						{ __(
							'This is a built-in size. You can change it or turn it off, but not delete it.',
							'editorialorbit'
						) }
					</Banner>
				) }
				<FormField
					label={ __( 'Name', 'editorialorbit' ) }
					help={ sprintf(
						/* translators: %s: machine name, e.g. "eorb-newsletter-banner". */
						__( 'Machine name: %s', 'editorialorbit' ),
						editing ? editing.size : sizeSlug( draft.name )
					) }
					error={ errors.name }
				>
					<Input
						value={ draft.name }
						onChange={ set( 'name' ) }
						maxLength={ 40 }
					/>
				</FormField>
				<div className="eo-img__dims">
					<FormField
						label={ __( 'Width', 'editorialorbit' ) }
						error={ errors.width }
					>
						<Input
							type="number"
							inputMode="numeric"
							min={ 16 }
							max={ 6000 }
							width="auto"
							suffix="px"
							value={ draft.width }
							onChange={ set( 'width' ) }
						/>
					</FormField>
					<FormField
						label={ __( 'Height', 'editorialorbit' ) }
						error={ errors.height }
					>
						<Input
							type="number"
							inputMode="numeric"
							min={ 16 }
							max={ 6000 }
							width="auto"
							suffix="px"
							value={ draft.height }
							onChange={ set( 'height' ) }
						/>
					</FormField>
					{ ratio && (
						<span className="eo-img__ratio" aria-live="polite">
							{ ratio }
						</span>
					) }
				</div>
				<SizePreview
					sample={ sample }
					name={ draft.name.trim() }
					width={ Number( draft.width ) }
					height={ Number( draft.height ) }
					crop={ draft.crop }
				/>
				<RadioGroup
					label={ __( 'Fit', 'editorialorbit' ) }
					value={ draft.crop ? 'crop' : 'fit' }
					onChange={ ( value ) => set( 'crop' )( value === 'crop' ) }
				>
					<Radio
						value="crop"
						label={ __( 'Crop to fit', 'editorialorbit' ) }
						description={ __(
							'Exactly this size, cut around the focal point.',
							'editorialorbit'
						) }
					/>
					<Radio
						value="fit"
						label={ __( 'Fit inside', 'editorialorbit' ) }
						description={ __(
							'Never cropped; one side may be smaller.',
							'editorialorbit'
						) }
					/>
				</RadioGroup>
				<fieldset className="eo-img__roles">
					<legend>{ __( 'Use for', 'editorialorbit' ) }</legend>
					<Checkbox
						label={ __( 'Social share image', 'editorialorbit' ) }
						description={ __(
							'Only one size holds this. Choosing it here moves it from the other size.',
							'editorialorbit'
						) }
						checked={ draft.use_for.includes( 'social' ) }
						onChange={ toggleRole( 'social' ) }
					/>
					<Checkbox
						label={ __(
							'Featured image on connected sites',
							'editorialorbit'
						) }
						checked={ draft.use_for.includes( 'featured_sites' ) }
						onChange={ toggleRole( 'featured_sites' ) }
					/>
				</fieldset>
			</div>
		</Drawer>
	);
}

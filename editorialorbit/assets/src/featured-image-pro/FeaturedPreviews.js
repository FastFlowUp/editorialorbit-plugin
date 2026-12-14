/**
 * Focal point and crop previews on the task's featured image (SCR-WF-09, EO-WF-040, R66).
 *
 * The focal-point marker sits on the thumbnail (the same control as SCR-IMG-03) and a row of
 * crop previews, one per enabled cropping image size, follows it. Moving the marker recomputes
 * every box in the browser with `cropBox` (the same maths as the server's `CropBox::compute`);
 * nothing is sent until **Save focal point**.
 */
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Button, Card, Fold, Skeleton, useToast } from '@editorialorbit/ui';
import { cropBox, previewStyle } from '../image-tools/cropBox';
import FocalMarker from '../image-tools/FocalMarker';

const CENTRE = { x: 0.5, y: 0.5 };

const same = ( a, b ) =>
	Boolean( a && b ) &&
	Math.abs( a.x - b.x ) < 0.00005 &&
	Math.abs( a.y - b.y ) < 0.00005;

/**
 * "Social · 1200 × 630".
 *
 * @param {Object} size Size.
 * @return {string} Label.
 */
export function sizeLabel( size ) {
	return sprintf(
		/* translators: 1: size name, 2: width, 3: height, in pixels. */
		__( '%1$s · %2$d × %3$d', 'editorialorbit' ),
		size.name,
		size.width,
		size.height
	);
}

/**
 * "Smaller than 1920 × 800. Sites get it at 1600 × 800." when WordPress can't make the full size.
 *
 * @param {Object} size     Size (`width`, `height`).
 * @param {Object} original `{width, height}`.
 * @param {Object} point    Focal point.
 * @return {string} Note, or ''.
 */
export function smallerNote( size, original, point ) {
	const result = cropBox(
		original.width,
		original.height,
		size.width,
		size.height,
		point
	);
	if ( ! result || result.upscaled ) {
		return '';
	}
	return sprintf(
		/* translators: 1: size width, 2: size height, 3: delivered width, 4: delivered height. */
		__(
			'Smaller than %1$d × %2$d. Sites get it at %3$d × %4$d.',
			'editorialorbit'
		),
		size.width,
		size.height,
		result.delivered.w,
		result.delivered.h
	);
}

/**
 * The stage holding the marker: the thumbnail's 16:10 box with the picture contained in it.
 *
 * @param {Object} original `{width, height}`.
 * @return {Object} Frame style.
 */
function frameStyle( original ) {
	const ratio = original.width / original.height || 1.6;
	return ratio >= 1.6
		? { aspectRatio: `${ ratio }`, inlineSize: '100%' }
		: { aspectRatio: `${ ratio }`, blockSize: '100%' };
}

/**
 * @param {Object}   props
 * @param {Object}   props.task  Task (`id`).
 * @param {Object}   props.image FeaturedImage (`attachment_id`, `full_url`).
 * @param {Function} props.api   REST client.
 */
export default function FeaturedPreviews( { task, image, api } ) {
	const toast = useToast();
	const [ data, setData ] = useState( null );
	const [ point, setPoint ] = useState( CENTRE );
	const [ busy, setBusy ] = useState( false );
	const [ spoken, setSpoken ] = useState( '' );
	const attachment = image?.attachment_id;

	const load = useCallback( async () => {
		try {
			const answer = await api(
				`/tasks/${ task.id }/featured-image/previews`
			);
			setData( answer );
			setPoint( answer.focal_point || CENTRE );
		} catch ( error ) {
			setData( false );
		}
		// `attachment` reloads after the image changes.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ api, task.id, attachment ] );

	useEffect( () => {
		setData( null );
		load();
	}, [ load ] );

	if ( data === false ) {
		return null;
	}
	if ( ! data ) {
		return (
			<div className="eo-fip">
				<Skeleton variant="block" height="6rem" />
			</div>
		);
	}

	const original = data.original || {};
	const sizes = data.sizes || [];
	const moved = ! same( point, data.focal_point || CENTRE );
	const canEdit = Boolean( data.can_edit );

	const save = async ( next ) => {
		setBusy( true );
		setSpoken( '' );
		try {
			const answer = await api(
				`/images/${ data.attachment_id }/focal-point`,
				{ method: 'PUT', data: next }
			);
			const saved = answer.focal_point || next;
			setData( { ...data, focal_point: saved, focal_saved: true } );
			setPoint( saved );
			const message = __(
				'Focal point saved. Sizes are being made again.',
				'editorialorbit'
			);
			setSpoken( message );
			toast.show( { variant: 'success', message } );
		} catch ( error ) {
			const message = __(
				'Couldn’t save the focal point. Try again.',
				'editorialorbit'
			);
			setSpoken( message );
			toast.show( { variant: 'error', message } );
		} finally {
			setBusy( false );
		}
	};

	return (
		<div className="eo-fip">
			<div className="eo-fip__stage">
				<FocalMarker
					src={ original.url || image.full_url }
					point={ point }
					onChange={ setPoint }
					disabled={ ! canEdit || busy }
					className="eo-fip__frame"
					style={ frameStyle( original ) }
				/>
			</div>
			{ sizes.length > 0 && (
				<Fold
					title={ __( 'Crop previews', 'editorialorbit' ) }
					persistKey="eo-featured-crops"
					defaultOpen
					variant="plain"
					headingLevel={ 3 }
					className="eo-fip__fold"
				>
					<ul className="eo-visually-hidden">
						{ sizes.map( ( size ) => (
							<li key={ size.slug }>{ sizeLabel( size ) }</li>
						) ) }
					</ul>
					<ul className="eo-fip__previews" aria-hidden="true">
						{ sizes.map( ( size ) => {
							const result = cropBox(
								original.width,
								original.height,
								size.width,
								size.height,
								point
							);
							if ( ! result ) {
								return null;
							}
							const note = smallerNote( size, original, point );
							return (
								<li key={ size.slug } data-size={ size.slug }>
									<Card
										padding="sm"
										className="eo-fip__preview"
									>
										<span
											className="eo-fip__crop"
											style={ {
												aspectRatio: `${ size.width } / ${ size.height }`,
											} }
										>
											<img
												src={ original.url }
												alt=""
												style={ previewStyle(
													result.box,
													original.width,
													original.height
												) }
											/>
										</span>
										<span className="eo-fip__name">
											{ sizeLabel( size ) }
											{ ( size.sites || [] ).map(
												( site ) =>
													site.icon_url ? (
														<img
															key={ site.id }
															className="eo-fip__site"
															src={
																site.icon_url
															}
															alt=""
															title={ site.name }
															data-site={
																site.name
															}
														/>
													) : (
														<span
															key={ site.id }
															className="eo-fip__site eo-fip__site--letter"
															title={ site.name }
															data-site={
																site.name
															}
														>
															{ (
																site.name || '?'
															)
																.charAt( 0 )
																.toUpperCase() }
														</span>
													)
											) }
										</span>
										{ ( size.use_for || [] ).includes(
											'social'
										) && (
											<span className="eo-fip__use">
												{ __(
													'Used when the post is shared',
													'editorialorbit'
												) }
											</span>
										) }
										{ note && (
											<span className="eo-fip__note">
												{ note }
											</span>
										) }
									</Card>
								</li>
							);
						} ) }
					</ul>
				</Fold>
			) }
			{ canEdit && (
				<div className="eo-fip__actions">
					<span className="eo-fip__where">
						{ sprintf(
							/* translators: 1: percent across, 2: percent down. */
							__( 'x %1$d%% · y %2$d%%', 'editorialorbit' ),
							Math.round( point.x * 100 ),
							Math.round( point.y * 100 )
						) }
					</span>
					<Button
						variant="tertiary"
						size="sm"
						disabled={ busy || same( point, CENTRE ) }
						onClick={ () => setPoint( CENTRE ) }
					>
						{ __( 'Reset', 'editorialorbit' ) }
					</Button>
					<Button
						variant={ moved ? 'primary' : 'secondary' }
						size="sm"
						loading={ busy }
						disabled={ ! moved }
						onClick={ () => save( point ) }
					>
						{ __( 'Save focal point', 'editorialorbit' ) }
					</Button>
				</div>
			) }
			{ canEdit && moved && data.usage_count > 1 && (
				<p className="eo-fip__usage">
					{ sprintf(
						/* translators: %d: number of posts. */
						_n(
							'Changes the focal point everywhere this image is used (%d post)',
							'Changes the focal point everywhere this image is used (%d posts)',
							data.usage_count,
							'editorialorbit'
						),
						data.usage_count
					) }
				</p>
			) }
			<span className="eo-visually-hidden" aria-live="polite">
				{ spoken }
			</span>
		</div>
	);
}

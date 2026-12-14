/**
 * **Focal point** in File details and the media modal (SCR-IMG-03; EO-IMG-013).
 */
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Card, Fold, useToast } from '@editorialorbit/ui';
import { cropBox, previewStyle } from './cropBox';
import FocalMarker, { pointText } from './FocalMarker';

const CENTRE = { x: 0.5, y: 0.5 };

export { pointText };

/**
 * @param {Object}   props
 * @param {Object}   props.image `GET /images/{id}`.
 * @param {Function} props.api   REST client.
 */
export default function FocalPointPanel( { image, api } ) {
	const toast = useToast();
	const [ point, setPoint ] = useState( image.focal_point || CENTRE );
	const [ saved, setSaved ] = useState( image.focal_point );
	const [ busy, setBusy ] = useState( false );

	const orig = image.original || image.optimised;
	const preview = image.previews_from;

	const save = async ( next ) => {
		setBusy( true );
		try {
			const response = await api( `/images/${ image.id }/focal-point`, {
				method: 'PUT',
				data: next,
			} );
			setSaved( response.focal_point );
			setPoint( response.focal_point );
			toast.show( {
				variant: 'success',
				message: __(
					'Focal point saved. Crops are being remade.',
					'editorialorbit'
				),
			} );
		} catch ( error ) {
			toast.show( {
				variant: 'error',
				message: __(
					'Couldn’t save the focal point. Try again.',
					'editorialorbit'
				),
			} );
		} finally {
			setBusy( false );
		}
	};

	return (
		<Fold
			title={ __( 'Focal point', 'editorialorbit' ) }
			persistKey="eo-img-focal"
			variant="plain"
			headingLevel={ 3 }
			className="eo-img-tools__fold"
		>
			{ ! saved && (
				<p className="eo-img-tools__muted">
					{ __(
						'Crops are centred until you choose a point.',
						'editorialorbit'
					) }
				</p>
			) }
			<FocalMarker
				src={ preview?.url }
				point={ point }
				onChange={ setPoint }
			/>
			<ul className="eo-img-tools__previews" aria-hidden="true">
				{ ( image.crop_sizes || [] ).map( ( size ) => {
					const result = orig
						? cropBox(
								orig.width,
								orig.height,
								size.width,
								size.height,
								point
						  )
						: null;
					if ( ! result ) {
						return null;
					}
					return (
						<li key={ size.size }>
							<Card
								padding="sm"
								className="eo-img-tools__preview"
							>
								<span
									className="eo-img-tools__crop"
									style={ {
										aspectRatio: `${ size.width } / ${ size.height }`,
									} }
								>
									<img
										src={ preview?.url }
										alt=""
										style={ previewStyle(
											result.box,
											orig.width,
											orig.height
										) }
									/>
								</span>
								<span className="eo-img-tools__preview-name">
									{ size.name } · { size.width } ×{ ' ' }
									{ size.height }
								</span>
							</Card>
						</li>
					);
				} ) }
			</ul>
			<div className="eo-img-tools__actions">
				<span className="eo-img-tools__muted">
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
					disabled={ busy }
					onClick={ () => save( CENTRE ) }
				>
					{ __( 'Reset', 'editorialorbit' ) }
				</Button>
				<Button
					variant="primary"
					size="sm"
					loading={ busy }
					onClick={ () => save( point ) }
				>
					{ __( 'Save focal point', 'editorialorbit' ) }
				</Button>
			</div>
		</Fold>
	);
}

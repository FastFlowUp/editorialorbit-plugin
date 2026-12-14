/**
 * **Image optimisation** in File details (SCR-IMG-05; EO-IMG-004, EO-IMG-015): size line,
 * before-and-after slider, Restore original, Optimise again.
 */
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	DescriptionList,
	Fold,
	StatusPill,
	useConfirm,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage } from '../common/api';
import { formatBytes, savedPercent } from '../settings-images/utils';

const PRESETS = {
	balanced: () => __( 'Balanced', 'editorialorbit' ),
	high: () => __( 'High quality', 'editorialorbit' ),
	smallest: () => __( 'Smallest file', 'editorialorbit' ),
};

/**
 * "Saved 1.8 MB (62%) · Balanced".
 *
 * @param {Object} image `GET /images/{id}`.
 * @return {string} Line, or '' when nothing was saved.
 */
export function sizeLine( image ) {
	if ( ! image.before_bytes || ! image.saved_bytes ) {
		return '';
	}
	return sprintf(
		/* translators: 1: bytes saved, 2: percent, 3: quality preset. */
		__( 'Saved %1$s (%2$d%%) · %3$s', 'editorialorbit' ),
		formatBytes( image.saved_bytes ),
		savedPercent( image.before_bytes, image.after_bytes ),
		( PRESETS[ image.preset ] || PRESETS.balanced )()
	);
}

/**
 * The status word.
 *
 * @param {string|null} state `_eorb_img.state`.
 * @return {{label: string, color: string}} Pill.
 */
function status( state ) {
	switch ( state ) {
		case 'optimised':
			return {
				label: __( 'Optimised', 'editorialorbit' ),
				color: '#1F7A4D',
			};
		case 'restored':
			return {
				label: __( 'Original restored', 'editorialorbit' ),
				color: '#3B5BDB',
			};
		case 'failed':
			return {
				label: __( 'Couldn’t optimise', 'editorialorbit' ),
				color: '#B42318',
			};
		default:
			return {
				label: __( 'Not optimised', 'editorialorbit' ),
				color: '#6B6F76',
			};
	}
}

/**
 * A step's error in words.
 *
 * @param {Object} error `{step, message}`.
 * @return {string} Text.
 */
function errorWords( error ) {
	if ( error.step === 'webp' ) {
		return __(
			'WebP version couldn’t be made on this server',
			'editorialorbit'
		);
	}
	if ( error.step === 'avif' ) {
		return __(
			'AVIF version couldn’t be made on this server',
			'editorialorbit'
		);
	}
	return error.message;
}

/**
 * @param {Object}   props
 * @param {Object}   props.image    `GET /images/{id}`.
 * @param {Function} props.api      REST client.
 * @param {Function} props.onChange Reload the image after a change.
 */
export default function OptimisationPanel( { image, api, onChange } ) {
	const toast = useToast();
	const confirm = useConfirm();
	const [ position, setPosition ] = useState( 50 );
	const [ busy, setBusy ] = useState( '' );
	const pill = status( image.state );
	const original = image.original;
	const optimised = image.optimised;

	const run = async ( action, message, failMessage ) => {
		setBusy( action );
		try {
			await api( `/images/${ image.id }/${ action }`, {
				method: 'POST',
			} );
			toast.show( { variant: 'success', message } );
			onChange();
		} catch ( error ) {
			toast.show( {
				variant: 'error',
				message: failMessage || errorMessage( error ),
			} );
		} finally {
			setBusy( '' );
		}
	};

	const restore = async () => {
		const ok = await confirm( {
			title: __( 'Restore original?', 'editorialorbit' ),
			description: sprintf(
				/* translators: %s: file size, e.g. "4.8 MB". */
				__(
					'The original %s file will be used again, and its sizes made again from it.',
					'editorialorbit'
				),
				formatBytes( original.bytes )
			),
			confirmLabel: __( 'Restore original', 'editorialorbit' ),
		} );
		if ( ok ) {
			await run(
				'restore',
				__( 'Original restored', 'editorialorbit' ),
				__(
					'Couldn’t restore the original. Nothing changed.',
					'editorialorbit'
				)
			);
		}
	};

	const line = sizeLine( image );
	const describe = ( file ) =>
		file
			? `${ ( file.mime || '' )
					.replace( 'image/', '' )
					.toUpperCase() } · ${ formatBytes( file.bytes ) } · ${
					file.width
			  }×${ file.height }`
			: '';

	return (
		<Fold
			title={ __( 'Image optimisation', 'editorialorbit' ) }
			summary={
				<StatusPill
					variant="custom"
					label={ pill.label }
					color={ pill.color }
					size="sm"
				/>
			}
			persistKey="eo-img-optimisation"
			variant="plain"
			headingLevel={ 3 }
			className="eo-img-tools__fold"
		>
			{ line && <p className="eo-img-tools__line">{ line }</p> }
			{ ! image.state && (
				<p className="eo-img-tools__muted">
					{ __( 'Not optimised yet.', 'editorialorbit' ) }
				</p>
			) }
			{ ( image.errors || [] ).map( ( error, index ) => (
				<p key={ index } className="eo-img-tools__error">
					{ errorWords( error ) }
				</p>
			) ) }
			{ image.can_edit && original && (
				<div className="eo-img-tools__compare">
					<div className="eo-img-tools__stack">
						<img src={ optimised.url } alt="" />
						<img
							src={ original.url }
							alt=""
							className="eo-img-tools__before"
							style={ {
								clipPath: `inset(0 ${ 100 - position }% 0 0)`,
							} }
						/>
					</div>
					<input
						type="range"
						min={ 0 }
						max={ 100 }
						step={ 5 }
						value={ position }
						onChange={ ( event ) =>
							setPosition( Number( event.target.value ) )
						}
						aria-label={ sprintf(
							/* translators: %d: percent. */
							__(
								'Compare before and after, %d%%',
								'editorialorbit'
							),
							position
						) }
						className="eo-img-tools__range"
					/>
				</div>
			) }
			<DescriptionList
				items={ [
					...( original
						? [
								{
									term: __( 'Original', 'editorialorbit' ),
									value: describe( original ),
								},
						  ]
						: [] ),
					{
						term: original
							? __( 'Optimised', 'editorialorbit' )
							: __( 'File', 'editorialorbit' ),
						value: describe( optimised ),
					},
					...( image.formats?.length
						? [
								{
									term: __( 'Versions', 'editorialorbit' ),
									value: image.formats
										.map( ( f ) => f.toUpperCase() )
										.join( ', ' ),
								},
						  ]
						: [] ),
				] }
			/>
			{ ! original && image.state && (
				<p className="eo-img-tools__muted">
					{ __( 'This is the uploaded file.', 'editorialorbit' ) }
				</p>
			) }
			{ image.can_edit && (
				<div className="eo-img-tools__actions">
					{ ! image.state && (
						<Button
							variant="secondary"
							size="sm"
							loading={ busy === 'optimise' }
							onClick={ () =>
								run(
									'optimise',
									__( 'Optimised', 'editorialorbit' )
								)
							}
						>
							{ __( 'Optimise now', 'editorialorbit' ) }
						</Button>
					) }
					{ ( image.state === 'restored' ||
						image.state === 'failed' ) && (
						<Button
							variant="tertiary"
							size="sm"
							loading={ busy === 'optimise' }
							onClick={ () =>
								run(
									'optimise',
									__( 'Optimised again', 'editorialorbit' )
								)
							}
						>
							{ __( 'Optimise again', 'editorialorbit' ) }
						</Button>
					) }
					{ original && (
						<Button
							variant="secondary"
							size="sm"
							loading={ busy === 'restore' }
							onClick={ restore }
						>
							{ __( 'Restore original', 'editorialorbit' ) }
						</Button>
					) }
				</div>
			) }
		</Fold>
	);
}

/**
 * The **From a link** tab of Choose featured image (SCR-WF-22, EO-WF-044, R220): an address
 * field and **Get image**; the site fetches the image (never the browser) and sends back a
 * 600-pixel preview as a data URL, with the file facts, the host, Alt text and Caption.
 * Nothing is in the Library until **Add to Library** (this tab's primary button), which
 * moves the new image to the Selected panel, after which the dialog's button is **Use this
 * image** again. With `EORB_DISABLE_EXTERNAL_REQUESTS` the tab only says links are off.
 */
import {
	useEffect,
	useId,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	FormField,
	Input,
	Spinner,
	Textarea,
	useToast,
} from '@editorialorbit/ui';
import { AltTextField } from './AltTextField';
import { imageCalls } from './api';
import {
	URL_MAX,
	addressError,
	importedImage,
	linkError,
	previewFacts,
	turnedOffText,
} from './link';
import { CAPTION_MAX, allowedTypes, altState } from './model';

/**
 * Whether the site allows links (boot `task.uploads.from_link`; missing means allowed).
 *
 * @param {Object} boot Boot data.
 * @return {boolean} Allowed.
 */
export function linksAllowed( boot ) {
	return boot?.task?.uploads?.from_link !== false;
}

/**
 * @param {Object}   props
 * @param {Object}   props.task        Task (`id`).
 * @param {Object}   props.boot        Boot data (`task.uploads`).
 * @param {Function} props.api         Fetcher.
 * @param {boolean}  props.active      The tab is showing.
 * @param {Function} props.onPick      `( image, source ) => void`.
 * @param {Function} [props.setAction] Replaces the dialog's primary button (or null).
 */
export function LinkTab( { task, boot, api, active, onPick, setAction } ) {
	const toast = useToast();
	const calls = useMemo( () => imageCalls( api ), [ api ] );
	const limits = useMemo(
		() => ( {
			maxSize: Number( boot?.task?.uploads?.max_size ) || 0,
			types: allowedTypes(),
		} ),
		[ boot ]
	);
	const allowed = linksAllowed( boot );
	const [ address, setAddress ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const [ loading, setLoading ] = useState( false );
	const [ preview, setPreview ] = useState( null );
	const [ text, setText ] = useState( { alt: '', caption: '' } );
	const [ touched, setTouched ] = useState( false );
	const [ added, setAdded ] = useState( '' );
	const controller = useRef( null );
	const altRef = useRef( null );
	const id = useId();
	const ids = { help: `${ id }-help`, error: `${ id }-error` };

	useEffect( () => () => controller.current?.abort?.(), [] );

	const getImage = async () => {
		const invalid = addressError( address );
		if ( invalid ) {
			setError( invalid );
			return;
		}
		controller.current?.abort?.();
		controller.current =
			typeof window.AbortController === 'function'
				? new window.AbortController()
				: null;
		setError( '' );
		setAdded( '' );
		setPreview( null );
		setLoading( true );
		try {
			const data = await calls.preview(
				address.trim(),
				task?.id,
				controller.current?.signal
			);
			setPreview( data );
			setText( { alt: '', caption: '' } );
			setTouched( false );
			window.requestAnimationFrame?.( () => altRef.current?.focus() );
		} catch ( failure ) {
			if ( failure?.name !== 'AbortError' ) {
				setError( linkError( failure, limits ) );
			}
		} finally {
			setLoading( false );
		}
	};

	const { error: altError } = altState( text.alt );

	// Add to Library is the dialog's primary while a preview waits on this tab.
	const pending = Boolean( active && preview );
	const addRef = useRef( null );
	addRef.current = async () => {
		try {
			const created = await calls.import( {
				token: preview.token,
				alt: text.alt.trim(),
				caption: text.caption,
				title: preview.filename || undefined,
			} );
			const image = importedImage( created, preview, text );
			setAdded( image.file );
			setPreview( null );
			setAddress( '' );
			onPick( image, 'link' );
			toast.show( {
				variant: 'success',
				message: __( 'Added to the Library', 'editorialorbit' ),
			} );
		} catch ( failure ) {
			if ( failure?.code === 'eorb_token_expired' ) {
				setPreview( null );
			}
			if ( failure?.code === 'eorb_featured_alt_required' ) {
				setTouched( true );
			}
			throw new Error( linkError( failure, limits ) );
		}
	};
	useEffect( () => {
		if ( ! setAction ) {
			return undefined;
		}
		if ( ! pending ) {
			setAction( null );
			return undefined;
		}
		setAction( {
			label: __( 'Add to Library', 'editorialorbit' ),
			onAction: () => addRef.current(),
			disabledReason: altError
				? __( 'Add alt text first', 'editorialorbit' )
				: undefined,
			keepOpen: true,
		} );
		return () => setAction( null );
	}, [ pending, altError, setAction ] );

	if ( ! allowed ) {
		return (
			<div className="eo-featured-link">
				<p className="eo-featured-link__off" role="status">
					{ turnedOffText() }
				</p>
			</div>
		);
	}

	return (
		<div className="eo-featured-link">
			<div className="eo-featured-link__row">
				<FormField label={ __( 'Image address', 'editorialorbit' ) }>
					<Input
						type="url"
						width="full"
						value={ address }
						maxLength={ URL_MAX }
						placeholder="https://"
						invalid={ Boolean( error ) }
						aria-invalid={ error ? true : undefined }
						aria-describedby={
							error ? `${ ids.help } ${ ids.error }` : ids.help
						}
						onChange={ ( next ) => {
							setAddress( next );
							if ( error ) {
								setError( '' );
							}
						} }
						onKeyDown={ ( event ) => {
							// Enter gets the image; it never runs the dialog's button.
							if ( event.key === 'Enter' ) {
								event.preventDefault();
								event.stopPropagation();
								getImage();
							}
						} }
					/>
				</FormField>
				<Button
					variant="secondary"
					loading={ loading }
					disabled={ loading }
					onClick={ getImage }
				>
					{ __( 'Get image', 'editorialorbit' ) }
				</Button>
			</div>
			{ error && (
				<p
					id={ ids.error }
					className="eo-featured-link__error"
					role="alert"
				>
					{ error }
				</p>
			) }
			<p id={ ids.help } className="eo-featured-link__help">
				{ __(
					'The site downloads the image for you. Only http and https links; private network addresses are refused.',
					'editorialorbit'
				) }
			</p>
			<div aria-live="polite" className="eo-featured-link__status">
				{ loading && (
					<p className="eo-featured-link__loading">
						<Spinner size="sm" />
						{ __( 'Getting the image…', 'editorialorbit' ) }
					</p>
				) }
				{ added && ! preview && ! loading && (
					<p className="eo-featured-link__added">
						{ sprintf(
							/* translators: %s: file name. */
							__(
								'%s is in the Library and selected below.',
								'editorialorbit'
							),
							added
						) }
					</p>
				) }
			</div>
			{ preview && (
				<div className="eo-featured-link__preview">
					<img
						className="eo-featured-link__image"
						src={ preview.preview_data_url }
						alt=""
					/>
					<div className="eo-featured-link__fields">
						<p className="eo-featured-link__facts">
							<span className="eo-featured-link__file">
								{ previewFacts( preview ) }
							</span>
							{ preview.host && (
								<span>
									{ sprintf(
										/* translators: %s: web site the image comes from, e.g. "press.example.com". */
										__( 'From %s', 'editorialorbit' ),
										preview.host
									) }
								</span>
							) }
						</p>
						<AltTextField
							ref={ altRef }
							value={ text.alt }
							onChange={ ( alt ) =>
								setText( ( previous ) => ( {
									...previous,
									alt,
								} ) )
							}
							onBlur={ () => setTouched( true ) }
							error={ touched ? altError : '' }
						/>
						<FormField
							label={ __( 'Caption', 'editorialorbit' ) }
							optional
						>
							<Textarea
								rows={ 2 }
								maxLength={ CAPTION_MAX }
								value={ text.caption }
								onChange={ ( caption ) =>
									setText( ( previous ) => ( {
										...previous,
										caption,
									} ) )
								}
							/>
						</FormField>
						<p className="eo-featured-link__note">
							{ __(
								'Not in the Library yet. Add it to use it.',
								'editorialorbit'
							) }
						</p>
					</div>
				</div>
			) }
		</div>
	);
}

export default LinkTab;

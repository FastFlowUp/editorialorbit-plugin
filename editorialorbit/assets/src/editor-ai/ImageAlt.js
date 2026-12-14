/**
 * "Suggest alt text" for an image in the EditorialOrbit editor (EO-AI-005 AC1, M3-T27,
 * TC-AI-005m). Registered as a Write line (`window.editorialOrbit.write.registerLine`): when the
 * selected node is an image, a line above the strip names it and offers **✦ Suggest alt text**,
 * which opens a popover with the suggestion (at most 125 characters) in a field the person can
 * edit. **Save alt text** sets the image node's `alt` as one undoable edit; it reaches the
 * post's `core/image` block on the next content sync. Nothing changes until Save, and
 * accepting is logged (`POST /ai/decisions`, part `alt_text`, EO-AI-015).
 *
 * The suggestion needs the image's Library ID (`POST /ai/alt-text`); an image from a link has
 * none. When the chosen model can't read images, the button is disabled with "Your selected
 * model can't read images".
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	FormField,
	IconAI,
	Popover,
	Textarea,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage } from '../common/api';

/** Longest alt text a suggestion holds (EO-AI-005). */
export const ALT_MAX = 125;

/**
 * Why the button is disabled, or ''.
 *
 * @param {Object}      ai    `window.eorbAi`.
 * @param {Object|null} image Selected image.
 * @return {string} Reason.
 */
export function altBlockedReason( ai, image ) {
	if ( ! ai?.ready ) {
		return __( 'AI isn’t set up yet', 'editorialorbit' );
	}
	if ( ai.capReached ) {
		return __( 'This month’s AI limit has been reached', 'editorialorbit' );
	}
	if ( ! ai.altText ) {
		return __( 'Your selected model can’t read images', 'editorialorbit' );
	}
	if ( ! image?.id ) {
		return __(
			'This image isn’t in the Media Library, so AI can’t read it.',
			'editorialorbit'
		);
	}
	return '';
}

/**
 * Follow the editor's selected image.
 *
 * @param {Object|null} editor Editor API.
 * @return {Object|null} `{pos, id, src, alt}` or null.
 */
export function useSelectedImage( editor ) {
	const [ image, setImage ] = useState( () =>
		editor?.selectedImage ? editor.selectedImage() : null
	);
	useEffect( () => {
		if ( ! editor?.onSelectionChange || ! editor?.selectedImage ) {
			return undefined;
		}
		const read = () => {
			const next = editor.selectedImage();
			setImage( ( current ) =>
				current?.pos === next?.pos &&
				current?.id === next?.id &&
				current?.alt === next?.alt
					? current
					: next
			);
		};
		read();
		return editor.onSelectionChange( read );
	}, [ editor ] );
	return image;
}

/**
 * The suggestion field: ask, edit, save.
 *
 * @param {Object}   props
 * @param {Object}   props.image   `{pos, id, src, alt}` (pos taken when opened).
 * @param {Object}   props.task    Task (`id`, `title`).
 * @param {Function} props.api     REST client.
 * @param {Object}   props.editor  Editor API.
 * @param {Function} props.onDone  Called after Save or Dismiss.
 * @param {Function} [props.toast] Toast `show`.
 */
export function AltSuggest( { image, task, api, editor, onDone, toast } ) {
	const [ state, setState ] = useState( { busy: true, error: '' } );
	const [ text, setText ] = useState( '' );
	const asked = useRef( false );

	const ask = () => {
		setState( { busy: true, error: '' } );
		api( '/ai/alt-text', {
			method: 'POST',
			data: { attachment_id: image.id, post_title: task?.title || '' },
		} ).then(
			( result ) => {
				setText( String( result?.alt_text || '' ).slice( 0, ALT_MAX ) );
				setState( { busy: false, error: '' } );
			},
			( failure ) =>
				setState( {
					busy: false,
					error:
						failure?.code === 'eorb_ai_failed'
							? __(
									'Couldn’t suggest alt text.',
									'editorialorbit'
							  )
							: errorMessage( failure ),
				} )
		);
	};

	useEffect( () => {
		if ( ! asked.current ) {
			asked.current = true;
			ask();
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps -- once, when opened.
	}, [] );

	const decide = ( decision, extra = {} ) =>
		api( '/ai/decisions', {
			method: 'POST',
			data: {
				feature: 'alt_text',
				decision,
				task_id: task?.id || 0,
				attachment_id: image.id,
				part: 'alt_text',
				...extra,
			},
		} ).catch( () => {} );

	const save = () => {
		const value = text.trim();
		if ( ! value || ! editor?.setImageAlt?.( image.pos, value ) ) {
			toast?.( {
				variant: 'info',
				message: __(
					'That image isn’t in the draft any more.',
					'editorialorbit'
				),
			} );
			return;
		}
		decide( 'accepted', { chars: value.length } );
		toast?.( {
			variant: 'success',
			message: __(
				'Alt text added. It saves with the text.',
				'editorialorbit'
			),
		} );
		onDone();
	};

	if ( state.error ) {
		return (
			<Banner
				kind="error"
				actions={
					<Button size="sm" variant="secondary" onClick={ ask }>
						{ __( 'Retry', 'editorialorbit' ) }
					</Button>
				}
			>
				{ state.error }
			</Banner>
		);
	}

	return (
		<div className="eo-ai-alt">
			<FormField
				label={ __( 'Alt text', 'editorialorbit' ) }
				help={ sprintf(
					/* translators: 1: characters used, 2: the limit. */
					__(
						'%1$d/%2$d · Edit it before you save.',
						'editorialorbit'
					),
					text.length,
					ALT_MAX
				) }
			>
				<Textarea
					value={ state.busy ? '' : text }
					placeholder={
						state.busy
							? __(
									'Working… up to 30 seconds',
									'editorialorbit'
							  )
							: ''
					}
					disabled={ state.busy }
					maxLength={ ALT_MAX }
					rows={ 3 }
					onChange={ ( value ) =>
						setText( value.slice( 0, ALT_MAX ) )
					}
				/>
			</FormField>
			<div className="eo-ai-panel__actions">
				<Button
					size="sm"
					variant="primary"
					disabled={ state.busy || ! text.trim() }
					disabledReason={ __(
						'Wait for the suggestion, or write the alt text yourself.',
						'editorialorbit'
					) }
					onClick={ save }
				>
					{ __( 'Save alt text', 'editorialorbit' ) }
				</Button>
				<Button
					size="sm"
					variant="tertiary"
					onClick={ () => {
						if ( text ) {
							decide( 'rejected', {
								detail: text.slice( 0, 200 ),
							} );
						}
						onDone();
					} }
				>
					{ __( 'Dismiss', 'editorialorbit' ) }
				</Button>
			</div>
		</div>
	);
}

/**
 * The Write line for the selected image.
 *
 * @param {Object}   props
 * @param {Object}   props.task   Task.
 * @param {Function} props.api    REST client.
 * @param {Object}   props.editor Editor API.
 */
export function ImageAltLine( { task, api, editor } ) {
	const toasts = useToast();
	const toast = ( options ) => toasts.show( options );
	const image = useSelectedImage( editor );
	const [ open, setOpen ] = useState( false );
	const [ target, setTarget ] = useState( null );
	const ai = window.eorbAi || {};

	if ( ! image && ! open ) {
		return null;
	}
	const shown = open ? target : image;
	const reason = altBlockedReason( ai, shown );
	return (
		<span className="eo-ai-alt-line">
			<span className="eo-ai-alt-line__text">
				{ shown?.alt
					? sprintf(
							/* translators: %s: the image's alt text. */
							__( 'Image · alt text: “%s”', 'editorialorbit' ),
							shown.alt
					  )
					: __( 'Image · no alt text yet', 'editorialorbit' ) }
			</span>{ ' ' }
			<Popover
				open={ open }
				onOpenChange={ ( next ) => {
					if ( next ) {
						setTarget( image );
					}
					setOpen( next );
				} }
				title={ __( 'Suggest alt text', 'editorialorbit' ) }
				size="md"
				placement="bottom-start"
				trigger={
					<Button
						size="sm"
						variant="tertiary"
						icon={ IconAI }
						disabled={ Boolean( reason ) || ! task?.can?.edit }
						disabledReason={
							reason ||
							__(
								'You can read this draft but not change it.',
								'editorialorbit'
							)
						}
					>
						{ __( 'Suggest alt text', 'editorialorbit' ) }
					</Button>
				}
			>
				{ open && target && (
					<AltSuggest
						image={ target }
						task={ task }
						api={ api }
						editor={ editor }
						toast={ toast }
						onDone={ () => {
							setOpen( false );
							setTarget( null );
						} }
					/>
				) }
			</Popover>
		</span>
	);
}

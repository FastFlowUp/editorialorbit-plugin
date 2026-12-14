/**
 * "Write a brief" (EO-BRF-008 AC1): free text with headings, lists and links in a dialog.
 *
 * A small rich-text field (contenteditable with a toolbar: Heading, Subheading, Bold, Italic,
 * Bulleted list, Numbered list, Link). The server keeps only those tags (kses) and allows up
 * to 10,000 characters of text (BRF rule 4).
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Dialog, Input } from '@editorialorbit/ui';
import { errorMessage } from '../common/api';

/** Most characters of text (BRF rule 4). */
export const MAX_TEXT = 10000;

/**
 * Plain text of some HTML, as the server counts it.
 *
 * @param {string} html HTML.
 * @return {string} Text.
 */
export function textOf( html ) {
	const doc = new window.DOMParser().parseFromString(
		String( html || '' ),
		'text/html'
	);
	return ( doc.body.textContent || '' ).replace( /\s+/g, ' ' ).trim();
}

/**
 * Whether a link address is http(s) with a host.
 *
 * @param {string} url URL.
 * @return {boolean} Valid.
 */
export function isWebUrl( url ) {
	try {
		const parsed = new window.URL( String( url || '' ).trim() );
		return (
			( parsed.protocol === 'http:' || parsed.protocol === 'https:' ) &&
			Boolean( parsed.hostname )
		);
	} catch {
		return false;
	}
}

/**
 * Run an editing command on the field (no-op where the browser has none, as in tests).
 *
 * @param {string} command Command.
 * @param {string} [value] Value.
 */
function exec( command, value ) {
	if ( typeof window.document.execCommand === 'function' ) {
		window.document.execCommand( command, false, value );
	}
}

/**
 * @param {Object}   props
 * @param {boolean}  props.open         Open.
 * @param {Function} props.onOpenChange Open state change.
 * @param {string}   [props.html]       The written brief being edited.
 * @param {Function} props.onSave       `( html ) => Promise`.
 * @return {Element} The dialog.
 */
export function WrittenBriefDialog( {
	open,
	onOpenChange,
	html = '',
	onSave,
} ) {
	const field = useRef( null );
	const saved = useRef( null );
	const [ length, setLength ] = useState( textOf( html ).length );
	const [ linking, setLinking ] = useState( false );
	const [ address, setAddress ] = useState( '' );
	const [ linkError, setLinkError ] = useState( '' );
	const [ error, setError ] = useState( '' );

	// The field starts from the brief each time the dialog opens.
	useEffect( () => {
		if ( open ) {
			setLength( textOf( html ).length );
			setError( '' );
			setLinking( false );
		} else {
			field.current = null;
		}
	}, [ open, html ] );

	const attach = ( node ) => {
		if ( node && node !== field.current ) {
			field.current = node;
			node.innerHTML = html;
		}
	};

	const update = () => setLength( textOf( field.current?.innerHTML ).length );

	const run = ( command, value ) => {
		field.current?.focus();
		exec( command, value );
		update();
	};

	const startLink = () => {
		const selection =
			field.current?.ownerDocument?.defaultView?.getSelection?.();
		saved.current =
			selection && selection.rangeCount
				? selection.getRangeAt( 0 ).cloneRange()
				: null;
		setAddress( '' );
		setLinkError( '' );
		setLinking( true );
	};

	const addLink = () => {
		if ( ! isWebUrl( address ) ) {
			setLinkError( __( 'Enter a valid URL.', 'editorialorbit' ) );
			return;
		}
		field.current?.focus();
		const selection =
			field.current?.ownerDocument?.defaultView?.getSelection?.();
		if ( saved.current && selection ) {
			selection.removeAllRanges();
			selection.addRange( saved.current );
		}
		exec( 'createLink', address.trim() );
		setLinking( false );
		update();
	};

	const save = async () => {
		const value = field.current?.innerHTML || '';
		const count = textOf( value ).length;
		if ( count === 0 ) {
			setError( __( 'Write the brief.', 'editorialorbit' ) );
			throw null; // eslint-disable-line no-throw-literal
		}
		if ( count > MAX_TEXT ) {
			setError(
				sprintf(
					/* translators: %s: maximum number of characters. */
					__( 'Keep it under %s characters.', 'editorialorbit' ),
					MAX_TEXT.toLocaleString()
				)
			);
			throw null; // eslint-disable-line no-throw-literal
		}
		setError( '' );
		try {
			await onSave( value );
		} catch ( caught ) {
			const problem = caught?.data?.params?.document_html;
			if ( problem ) {
				setError( problem );
				throw null; // eslint-disable-line no-throw-literal
			}
			throw new Error(
				errorMessage(
					caught,
					__(
						'The brief couldn’t be saved. Try again.',
						'editorialorbit'
					)
				)
			);
		}
	};

	const tools = [
		{
			label: __( 'Heading', 'editorialorbit' ),
			run: () => run( 'formatBlock', 'h2' ),
		},
		{
			label: __( 'Subheading', 'editorialorbit' ),
			run: () => run( 'formatBlock', 'h3' ),
		},
		{
			label: __( 'Text', 'editorialorbit' ),
			run: () => run( 'formatBlock', 'p' ),
		},
		{ label: __( 'Bold', 'editorialorbit' ), run: () => run( 'bold' ) },
		{
			label: __( 'Italic', 'editorialorbit' ),
			run: () => run( 'italic' ),
		},
		{
			label: __( 'Bulleted list', 'editorialorbit' ),
			run: () => run( 'insertUnorderedList' ),
		},
		{
			label: __( 'Numbered list', 'editorialorbit' ),
			run: () => run( 'insertOrderedList' ),
		},
		{ label: __( 'Link', 'editorialorbit' ), run: startLink },
	];

	return (
		<Dialog
			open={ open }
			onOpenChange={ onOpenChange }
			size="lg"
			className="eo-written-brief"
			title={
				html
					? __( 'Edit brief', 'editorialorbit' )
					: __( 'Write a brief', 'editorialorbit' )
			}
			primaryAction={ {
				label: __( 'Save brief', 'editorialorbit' ),
				onAction: save,
			} }
		>
			<div
				className="eo-written-brief__tools"
				role="toolbar"
				aria-label={ __( 'Formatting', 'editorialorbit' ) }
			>
				{ tools.map( ( tool ) => (
					<Button
						key={ tool.label }
						variant="tertiary"
						size="sm"
						onClick={ tool.run }
					>
						{ tool.label }
					</Button>
				) ) }
			</div>
			{ linking && (
				<div className="eo-written-brief__link">
					<Input
						aria-label={ __( 'Link address', 'editorialorbit' ) }
						placeholder="https://"
						value={ address }
						onChange={ setAddress }
						invalid={ Boolean( linkError ) }
					/>
					<Button variant="secondary" size="sm" onClick={ addLink }>
						{ __( 'Add link', 'editorialorbit' ) }
					</Button>
					<Button
						variant="tertiary"
						size="sm"
						onClick={ () => setLinking( false ) }
					>
						{ __( 'Cancel', 'editorialorbit' ) }
					</Button>
					{ linkError && (
						<p className="eo-written-brief__error">{ linkError }</p>
					) }
				</div>
			) }
			<div
				ref={ attach }
				className="eo-written-brief__field eo-campaign-brief__prose"
				contentEditable
				suppressContentEditableWarning
				role="textbox"
				aria-multiline="true"
				aria-label={ __( 'Brief', 'editorialorbit' ) }
				aria-invalid={ error ? true : undefined }
				aria-describedby="eo-written-brief-count"
				tabIndex={ 0 }
				onInput={ update }
			/>
			<p id="eo-written-brief-count" className="eo-written-brief__count">
				{ sprintf(
					/* translators: 1: characters used, 2: maximum. */
					__( '%1$s / %2$s characters', 'editorialorbit' ),
					length.toLocaleString(),
					MAX_TEXT.toLocaleString()
				) }
			</p>
			{ error && (
				<p className="eo-written-brief__error" role="alert">
					{ error }
				</p>
			) }
		</Dialog>
	);
}

export default WrittenBriefDialog;

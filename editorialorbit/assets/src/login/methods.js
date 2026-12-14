/**
 * The M5 sign-in pages (SCR-AUTH-02, SCR-AUTH-05, SCR-AUTH-06): the code field submits itself
 * 300 ms after the sixth digit (any key cancels it), Copy buttons, and the backup codes step
 * (Download as text, Print, and Done only after "I've saved my backup codes").
 */

/**
 * Copy text, or select it so it can be copied by hand.
 *
 * @param {Element}  element Element whose text is copied.
 * @param {Function} done    Called after copying.
 */
function copyText( element, done ) {
	const text = element.innerText || element.textContent || '';
	if ( window.navigator.clipboard && window.isSecureContext ) {
		window.navigator.clipboard
			.writeText( text.trim() )
			.then( done, () => selectText( element ) );
		return;
	}
	selectText( element );
}

/**
 * Select an element's text.
 *
 * @param {Element} element The element.
 */
function selectText( element ) {
	const range = document.createRange();
	range.selectNodeContents( element );
	const selection = element.ownerDocument.defaultView.getSelection();
	selection.removeAllRanges();
	selection.addRange( range );
}

/**
 * Only the digits of a typed code.
 *
 * @param {string} value Typed value.
 * @return {string} Digits.
 */
export function codeDigits( value ) {
	return String( value || '' ).replace( /\D+/g, '' );
}

/**
 * Submit the code form 300 ms after the sixth digit; any key in between cancels.
 *
 * @param {Document} doc Document.
 */
function autoSubmit( doc ) {
	const input = doc.querySelector( '[data-eo-autosubmit]' );
	if ( ! input || ! input.form ) {
		return;
	}
	const want = Number( input.getAttribute( 'data-eo-autosubmit' ) ) || 6;
	let timer = 0;

	const cancel = () => {
		window.clearTimeout( timer );
		timer = 0;
	};

	input.addEventListener( 'keydown', cancel );
	input.addEventListener( 'input', () => {
		cancel();
		if ( codeDigits( input.value ).length === want ) {
			timer = window.setTimeout( () => {
				if ( typeof input.form.requestSubmit === 'function' ) {
					input.form.requestSubmit();
				} else {
					input.form.submit();
				}
			}, 300 );
		}
	} );
}

/**
 * `[data-eo-copy="id"]` buttons copy that element's text.
 *
 * @param {Document} doc     Document.
 * @param {Object}   strings Words.
 */
function copyButtons( doc, strings ) {
	doc.querySelectorAll( '[data-eo-copy]' ).forEach( ( button ) => {
		const target = doc.getElementById(
			button.getAttribute( 'data-eo-copy' )
		);
		if ( ! target ) {
			return;
		}
		const label = button.textContent;
		button.addEventListener( 'click', () =>
			copyText( target, () => {
				button.textContent =
					button.getAttribute( 'data-eo-copied' ) || strings.copied;
				window.setTimeout( () => {
					button.textContent = label;
				}, 2000 );
			} )
		);
	} );
}

/**
 * The text file of backup codes.
 *
 * @param {string}   site  Site name.
 * @param {string[]} codes Codes.
 * @return {string} File text.
 */
export function backupCodesText( site, codes ) {
	return [ `${ site } backup codes`, '', ...codes, '' ].join( '\n' );
}

/**
 * Backup codes step: Download, Print, and Done after the tick.
 *
 * @param {Document} doc Document.
 */
function backupCodes( doc ) {
	const step = doc.querySelector( '[data-eo-backup-codes]' );
	if ( ! step ) {
		return;
	}
	const codes = Array.from(
		step.querySelectorAll( '.eo-login__codes code' )
	).map( ( code ) => code.textContent.trim() );
	const site = step.getAttribute( 'data-eo-site' ) || '';
	const download = step.querySelector( '[data-eo-codes-download]' );
	const print = step.querySelector( '[data-eo-codes-print]' );
	const saved = step.querySelector( '[data-eo-codes-saved]' );
	const done = step.querySelector( '[data-eo-codes-done]' );

	if ( download ) {
		download.addEventListener( 'click', () => {
			const blob = new window.Blob( [ backupCodesText( site, codes ) ], {
				type: 'text/plain',
			} );
			const link = doc.createElement( 'a' );
			link.href = window.URL.createObjectURL( blob );
			link.download =
				step.getAttribute( 'data-eo-file' ) || 'backup-codes.txt';
			doc.body.appendChild( link );
			link.click();
			link.remove();
			window.setTimeout(
				() => window.URL.revokeObjectURL( link.href ),
				1000
			);
		} );
	}
	if ( print ) {
		print.addEventListener( 'click', () => window.print() );
	}
	if ( saved && done ) {
		const sync = () =>
			done.setAttribute(
				'aria-disabled',
				saved.checked ? 'false' : 'true'
			);
		saved.addEventListener( 'change', sync );
		done.addEventListener( 'click', ( event ) => {
			if ( ! saved.checked ) {
				event.preventDefault();
			}
		} );
		sync();
	}
}

/**
 * The inbox page's heading takes focus, so it's read first (SCR-AUTH-02).
 *
 * @param {Document} doc Document.
 */
function focusInbox( doc ) {
	if ( ! doc.querySelector( '[data-eo-focus-heading]' ) ) {
		return;
	}
	const heading = doc.querySelector( '.eo-login__title' );
	if ( heading ) {
		heading.setAttribute( 'tabindex', '-1' );
		heading.focus();
	}
}

/**
 * Run the M5 enhancements.
 *
 * @param {Object}   strings Words.
 * @param {Document} doc     Document.
 */
export function enhanceMethods( strings, doc = document ) {
	autoSubmit( doc );
	copyButtons( doc, strings );
	backupCodes( doc );
	focusInbox( doc );
}

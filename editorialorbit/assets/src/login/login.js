/**
 * Small enhancements on core's sign-in form (SCR-AUTH-01, EO-AUTH-002): the Show button,
 * "Forgot password?" beside the Password label, empty-field messages under the fields,
 * the loading state and Copy for the support reference. On the reset and invite pages
 * (SCR-AUTH-03, SCR-AUTH-04): the strength meter in words and the Weak refusal.
 *
 * Words come from PHP (`eorbLogin`, LoginStyles::strings()) so they are translated there.
 */

import { enhanceMethods } from './methods';

const STRINGS = Object.assign(
	{
		show: 'Show',
		hide: 'Hide',
		showPassword: 'Show password',
		emptyUser: 'Enter your email or username',
		emptyPassword: 'Enter your password',
		signingIn: 'Signing in…',
		copy: 'Copy',
		copied: 'Copied',
		weak: 'Weak',
		fair: 'Fair',
		strong: 'Strong',
		veryStrong: 'Very strong',
		strength: 'Password strength: %s',
		tooWeak: 'Choose a stronger password. Try a few unrelated words.',
		emptyNew: 'Choose a password',
		saving: 'Saving…',
	},
	window.eorbLogin || {}
);

/**
 * Show and Hide as text inside the password field; `aria-pressed` follows the state.
 *
 * Core's user-profile.js switches the field type on click; this only reads the result.
 */
function enhanceShowButton() {
	const button = document.querySelector( '#loginform .wp-hide-pw' );
	const input = document.getElementById( 'user_pass' );

	if ( ! button || ! input ) {
		return;
	}

	// After wrong details the server prints a hint under the field (LoginMessages::password_hint()).
	if ( document.getElementById( input.id + '-eo-error' ) ) {
		input.setAttribute( 'aria-invalid', 'true' );
		input.setAttribute(
			'aria-describedby',
			[ input.getAttribute( 'aria-describedby' ), input.id + '-eo-error' ]
				.filter( Boolean )
				.join( ' ' )
		);
	}

	const text = document.createElement( 'span' );
	text.className = 'eo-login__show-text';
	button.appendChild( text );

	const update = () => {
		const shown = input.getAttribute( 'type' ) === 'text';
		text.textContent = shown ? STRINGS.hide : STRINGS.show;
		button.setAttribute( 'aria-pressed', shown ? 'true' : 'false' );
		button.setAttribute( 'aria-label', STRINGS.showPassword );
	};

	update();
	button.addEventListener( 'click', () => window.setTimeout( update, 0 ) );
}

/**
 * Put "Forgot password?" on the Password label row, as the screen shows it. Without script
 * the link stays under the form.
 */
function moveForgotLink() {
	const nav = document.getElementById( 'nav' );
	const link = nav && nav.querySelector( '.wp-login-lost-password' );
	const label = document.querySelector(
		'#loginform .user-pass-wrap > label[for="user_pass"]'
	);

	if ( ! link || ! label ) {
		return;
	}

	const row = document.createElement( 'div' );
	row.className = 'eo-login__label-row';
	label.parentNode.insertBefore( row, label );
	row.appendChild( label );
	row.appendChild( link );

	if ( ! nav.querySelector( 'a' ) ) {
		nav.classList.add( 'eo-login__nav--empty' );
	}
}

/**
 * Show a message under a field and link it with `aria-describedby`.
 *
 * @param {HTMLInputElement} input   The field.
 * @param {Element}          after   Element the message goes after.
 * @param {string}           message The words.
 */
function showFieldError( input, after, message ) {
	const id = input.id + '-eo-error';
	const error = document.createElement( 'span' );
	error.className = 'eo-login__field-error';
	error.id = id;
	error.textContent = message;
	after.insertAdjacentElement( 'afterend', error );

	const describedBy = ( input.getAttribute( 'aria-describedby' ) || '' )
		.split( ' ' )
		.filter( Boolean );
	describedBy.push( id );
	input.setAttribute( 'aria-describedby', describedBy.join( ' ' ) );
	input.setAttribute( 'aria-invalid', 'true' );
}

/**
 * Remove a field's message.
 *
 * @param {HTMLInputElement} input The field.
 */
function clearFieldError( input ) {
	const id = input.id + '-eo-error';
	const error = document.getElementById( id );

	if ( error ) {
		error.remove();
	}

	const describedBy = ( input.getAttribute( 'aria-describedby' ) || '' )
		.split( ' ' )
		.filter( ( part ) => part && part !== id );

	if ( describedBy.length ) {
		input.setAttribute( 'aria-describedby', describedBy.join( ' ' ) );
	} else {
		input.removeAttribute( 'aria-describedby' );
	}

	input.removeAttribute( 'aria-invalid' );
}

/**
 * Turn the primary button into its loading state.
 *
 * @param {HTMLFormElement} form The form.
 */
function setLoading( form ) {
	const submit = form.querySelector( '#wp-submit' );

	if ( ! submit ) {
		return;
	}

	const wrap = submit.parentElement;
	const busy = document.createElement( 'span' );
	busy.className = 'eo-login__busy';
	busy.setAttribute( 'aria-hidden', 'true' );
	busy.innerHTML = '<span class="eo-login__spinner"></span>';
	busy.appendChild( document.createTextNode( STRINGS.signingIn ) );

	wrap.classList.add( 'eo-login__submit--busy' );
	wrap.appendChild( busy );
	submit.setAttribute( 'aria-busy', 'true' );
	form.setAttribute( 'aria-busy', 'true' );
}

/**
 * Undo the loading state (back-forward cache).
 *
 * @param {HTMLFormElement} form The form.
 */
function clearLoading( form ) {
	const submit = form.querySelector( '#wp-submit' );
	const busy = form.querySelector( '.eo-login__busy' );

	if ( busy ) {
		busy.remove();
	}

	if ( submit ) {
		submit.parentElement.classList.remove( 'eo-login__submit--busy' );
		submit.removeAttribute( 'aria-busy' );
	}

	form.removeAttribute( 'aria-busy' );
	delete form.dataset.eoSubmitting;
}

/**
 * Empty fields get a message under them and nothing is sent; a valid form shows the
 * loading state and can't be sent twice.
 */
function handleSubmit() {
	const form = document.getElementById( 'loginform' );
	const user = document.getElementById( 'user_login' );
	const pass = document.getElementById( 'user_pass' );

	if ( ! form || ! user || ! pass ) {
		return;
	}

	form.setAttribute( 'novalidate', 'novalidate' );

	form.addEventListener( 'submit', ( event ) => {
		if ( form.dataset.eoSubmitting ) {
			event.preventDefault();
			return;
		}

		clearFieldError( user );
		clearFieldError( pass );

		const invalid = [];

		if ( ! user.value.trim() ) {
			showFieldError( user, user, STRINGS.emptyUser );
			invalid.push( user );
		}

		if ( ! pass.value ) {
			showFieldError(
				pass,
				pass.closest( '.wp-pwd' ) || pass,
				STRINGS.emptyPassword
			);
			invalid.push( pass );
		}

		if ( invalid.length ) {
			event.preventDefault();
			invalid[ 0 ].focus();
			return;
		}

		form.dataset.eoSubmitting = '1';
		setLoading( form );

		// Another sign-in plugin may stop this submit to ask for something first (Wordfence's
		// two-step code, a captcha) and send the form again itself: then this wasn't the real
		// send, so let the next one through (M5-T52, R726).
		window.setTimeout( () => {
			if ( event.defaultPrevented ) {
				delete form.dataset.eoSubmitting;
				clearLoading( form );
			}
		}, 0 );
	} );

	[ user, pass ].forEach( ( input ) =>
		input.addEventListener( 'input', () => {
			if ( input.getAttribute( 'aria-invalid' ) === 'true' ) {
				clearFieldError( input );
			}
		} )
	);

	window.addEventListener( 'pageshow', ( event ) => {
		if ( event.persisted ) {
			clearLoading( form );
		}
	} );
}

/**
 * Copy for the support reference under a message.
 */
function addCopyButtons() {
	document.querySelectorAll( '.eo-login__ref' ).forEach( ( ref ) => {
		const code = ref.querySelector( 'code' );

		if ( ! code || ref.querySelector( '.eo-login__copy' ) ) {
			return;
		}

		const button = document.createElement( 'button' );
		button.type = 'button';
		button.className = 'eo-login__copy';
		button.textContent = STRINGS.copy;

		button.addEventListener( 'click', () => {
			const done = () => {
				button.textContent = STRINGS.copied;
				window.setTimeout( () => {
					button.textContent = STRINGS.copy;
				}, 2000 );
			};

			if ( window.navigator.clipboard && window.isSecureContext ) {
				window.navigator.clipboard
					.writeText( code.textContent )
					.then( done, () => selectText( code ) );
			} else {
				selectText( code );
			}
		} );

		ref.appendChild( button );
	} );
}

/**
 * Select an element's text so it can be copied by hand.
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
 * zxcvbn score of a password through core's `password-strength-meter`: 0–4, or -1 while
 * zxcvbn is still loading (the server checks then).
 *
 * @param {string} password The password.
 * @return {number} Score.
 */
export function strengthScore( password ) {
	const meter = window.wp && window.wp.passwordStrength;

	if ( ! password || ! meter || typeof meter.meter !== 'function' ) {
		return -1;
	}

	const list =
		typeof meter.userInputDisallowedList === 'function'
			? meter.userInputDisallowedList()
			: [];
	const score = meter.meter( password, list, password );

	return score >= 0 && score <= 4 ? score : -1;
}

/**
 * The word and number of filled segments for a score (SCR-AUTH-03: Weak, Fair, Strong,
 * Very strong; below 3 can't be saved).
 *
 * @param {number} score zxcvbn score, or -1.
 * @return {{key: string, word: string, filled: number, ok: boolean}} Meter state.
 */
export function strengthLevel( score ) {
	if ( score < 0 ) {
		return { key: 'empty', word: '', filled: 0, ok: true };
	}
	if ( score <= 1 ) {
		return { key: 'weak', word: STRINGS.weak, filled: 1, ok: false };
	}
	if ( score === 2 ) {
		return { key: 'fair', word: STRINGS.fair, filled: 2, ok: false };
	}
	if ( score === 3 ) {
		return { key: 'strong', word: STRINGS.strong, filled: 3, ok: true };
	}
	return {
		key: 'very-strong',
		word: STRINGS.veryStrong,
		filled: 4,
		ok: true,
	};
}

/**
 * Show and Hide for a new-password field core's script doesn't handle (the invite page).
 *
 * @param {HTMLInputElement} input The field.
 */
function bindOwnShowButton( input ) {
	const wrap = input.closest( '.wp-pwd' );
	const button = wrap && wrap.querySelector( '.wp-hide-pw' );

	if ( ! button || button.dataset.eoBound ) {
		return;
	}

	button.dataset.eoBound = '1';
	const text = document.createElement( 'span' );
	text.className = 'eo-login__show-text';
	button.appendChild( text );

	const update = () => {
		const shown = input.getAttribute( 'type' ) === 'text';
		text.textContent = shown ? STRINGS.hide : STRINGS.show;
		button.setAttribute( 'aria-pressed', shown ? 'true' : 'false' );
		button.setAttribute( 'aria-label', STRINGS.showPassword );
	};

	update();
	button.addEventListener( 'click', () => {
		input.setAttribute(
			'type',
			input.getAttribute( 'type' ) === 'text' ? 'password' : 'text'
		);
		update();
		input.focus();
	} );
}

/**
 * Show and Hide as words on core's reset form (core's user-profile.js switches the type).
 *
 * @param {HTMLInputElement} input The field.
 */
function labelCoreShowButton( input ) {
	const wrap = input.closest( '.wp-pwd' );
	const button = wrap && wrap.querySelector( '.wp-hide-pw' );

	if ( ! button || button.querySelector( '.eo-login__show-text' ) ) {
		return;
	}

	const text = document.createElement( 'span' );
	text.className = 'eo-login__show-text';
	button.appendChild( text );

	const update = () => {
		const shown = input.getAttribute( 'type' ) === 'text';
		text.textContent = shown ? STRINGS.hide : STRINGS.show;
		button.setAttribute( 'aria-pressed', shown ? 'true' : 'false' );
		button.setAttribute( 'aria-label', STRINGS.showPassword );
	};

	update();
	new window.MutationObserver( update ).observe( input, {
		attributes: true,
		attributeFilter: [ 'type' ],
	} );
}

/**
 * The strength meter and the Weak refusal on the reset (`#resetpassform`) and invite
 * (`#eorb-inviteform`) forms.
 */
function enhanceNewPassword() {
	const form =
		document.getElementById( 'resetpassform' ) ||
		document.getElementById( 'eorb-inviteform' );
	const input = form && form.querySelector( '#pass1' );

	if ( ! form || ! input ) {
		return;
	}

	const core = form.id === 'resetpassform';
	if ( core ) {
		labelCoreShowButton( input );
	} else {
		bindOwnShowButton( input );
	}

	// One meter: four segments and the word, announced as it changes.
	let meter = document.getElementById( 'eo-strength' );
	if ( ! meter ) {
		meter = document.createElement( 'div' );
		meter.id = 'eo-strength';
		meter.className = 'eo-login__strength';
		meter.setAttribute( 'aria-live', 'polite' );
		( input.closest( '.wp-pwd' ) || input ).insertAdjacentElement(
			'afterend',
			meter
		);
		input.setAttribute(
			'aria-describedby',
			[ 'eo-strength', input.getAttribute( 'aria-describedby' ) ]
				.filter( Boolean )
				.join( ' ' )
		);
	}

	const bars = document.createElement( 'span' );
	bars.className = 'eo-login__meter';
	bars.setAttribute( 'aria-hidden', 'true' );
	for ( let i = 0; i < 4; i++ ) {
		bars.appendChild( document.createElement( 'span' ) );
	}
	const word = document.createElement( 'span' );
	word.className = 'eo-login__meter-word';
	meter.replaceChildren( bars, word );

	// A server message under the field (Weak, empty) is linked to it.
	if ( document.getElementById( 'pass1-eo-error' ) ) {
		input.setAttribute( 'aria-invalid', 'true' );
	}

	const submit = form.querySelector( '#wp-submit' );
	let level = strengthLevel( -1 );

	const update = () => {
		level = strengthLevel( strengthScore( input.value ) );
		meter.dataset.level = level.key;
		word.textContent = level.word;
		meter.setAttribute(
			'aria-label',
			level.word ? STRINGS.strength.replace( '%s', level.word ) : ''
		);
		if ( level.ok && input.getAttribute( 'aria-invalid' ) === 'true' ) {
			clearFieldError( input );
		}
	};

	[ 'input', 'change', 'keyup', 'pwupdate' ].forEach( ( type ) =>
		input.addEventListener( type, update )
	);
	// zxcvbn arrives late, and core fills a suggested password on the reset page.
	window.setTimeout( update, 400 );
	window.setTimeout( update, 1500 );
	update();

	// Core disables the button for weak passwords; here the button stays and says why.
	if ( submit && core ) {
		new window.MutationObserver( () => {
			if ( submit.disabled ) {
				submit.disabled = false;
			}
		} ).observe( submit, {
			attributes: true,
			attributeFilter: [ 'disabled' ],
		} );
		submit.disabled = false;
	}

	form.setAttribute( 'novalidate', 'novalidate' );
	form.addEventListener( 'submit', ( event ) => {
		if ( form.dataset.eoSubmitting ) {
			event.preventDefault();
			return;
		}

		update();
		clearFieldError( input );

		let message = '';
		if ( ! input.value.trim() ) {
			message = STRINGS.emptyNew;
		} else if ( ! level.ok ) {
			message = STRINGS.tooWeak;
		}

		if ( message ) {
			event.preventDefault();
			showFieldError( input, meter, message );
			input.focus();
			return;
		}

		form.dataset.eoSubmitting = '1';
		const strings = STRINGS.signingIn;
		STRINGS.signingIn = STRINGS.saving;
		setLoading( form );
		STRINGS.signingIn = strings;
	} );
}

/**
 * The "If there's an account…" message takes focus, so it's read first (SCR-AUTH-03).
 */
function focusSentMessage() {
	if ( ! document.body.classList.contains( 'eo-login--reset-sent' ) ) {
		return;
	}

	const message = document.getElementById( 'login-message' );
	if ( message ) {
		message.setAttribute( 'tabindex', '-1' );
		message.focus();
	}
}

/**
 * Run every enhancement on an EditorialOrbit sign-in page.
 */
export function enhanceLogin() {
	if ( ! document.body.classList.contains( 'eo-login' ) ) {
		return;
	}

	enhanceShowButton();
	moveForgotLink();
	handleSubmit();
	addCopyButtons();
	enhanceNewPassword();
	focusSentMessage();
	enhanceMethods( STRINGS );

	document.body.classList.add( 'eo-login--enhanced' );
}

/**
 * Alt text with AI in wp-admin (EO-AI-005, M3-T27): the **Suggest alt text** button in the
 * attachment details (Media modal and edit screen) and Media › Alt text suggestions (SCR-AI-02).
 * The suggestion goes into the alt text field; it is saved only when the person saves (in the
 * Media modal, when they leave the field).
 */
import { __ } from '@wordpress/i18n';
import { mount } from '@editorialorbit/ui/wp';
import { apiFromBoot, errorMessage } from '../common/api';
import { AltReview } from './AltReview';
import './ai-alt-text.scss';

/**
 * The alt text field next to a button.
 *
 * @param {HTMLElement} button The button.
 * @return {HTMLTextAreaElement|HTMLInputElement|null} Field.
 */
function altField( button ) {
	const scope =
		button.closest(
			'.attachment-details, .media-sidebar, .media-modal, form#post'
		) || document;
	return scope.querySelector(
		'[data-setting="alt"] textarea, [data-setting="alt"] input, #attachment_alt'
	);
}

document.addEventListener( 'click', async ( event ) => {
	const button = event.target?.closest?.( '.eo-ai-alt-suggest' );
	if ( ! button || button.disabled ) {
		return;
	}
	event.preventDefault();
	const status = button.parentElement?.querySelector( '.eo-ai-alt-status' );
	const say = ( text ) => {
		if ( status ) {
			status.textContent = text;
		}
	};
	button.disabled = true;
	say( __( 'Working…', 'editorialorbit' ) );
	try {
		const { alt_text: text } = await apiFromBoot()( '/ai/alt-text', {
			method: 'POST',
			data: {
				attachment_id: Number( button.dataset.attachment ),
				post_title: document.querySelector( '#title' )?.value || '',
			},
		} );
		const field = altField( button );
		if ( field ) {
			field.value = text;
			field.dispatchEvent(
				new window.Event( 'input', { bubbles: true } )
			);
			field.focus();
			say(
				__( 'Suggestion added. Edit it, then save.', 'editorialorbit' )
			);
		} else {
			say( text );
		}
	} catch ( failure ) {
		say( errorMessage( failure ) );
	} finally {
		button.disabled = false;
	}
} );

const review = document.getElementById( 'eo-ai-alt-review' );
if ( review ) {
	mount( review, <AltReview api={ apiFromBoot() } /> );
}

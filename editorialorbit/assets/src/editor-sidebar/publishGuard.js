/**
 * Lock the block editor's Publish and Schedule button, and only that one (M1-T35, EO-WF-005
 * AC2 and AC5: "Save draft still works").
 *
 * `lockPostSaving` can't be used: since WordPress 6.7 the Save draft button and Ctrl+S read
 * the same lock, and the Publish button isn't filterable (hooks.md §3.3 foresaw this). So
 * while the approval check hasn't passed, the Publish/Schedule button (and the toggle that
 * opens the pre-publish panel) is marked `aria-disabled` with the reason in
 * `aria-describedby`, and a click on it (mouse or keyboard) is stopped before WordPress sees
 * it. Anything else that asks for `publish` or `future` (the Status control, another plugin)
 * is still refused by the server with "Needs approval before publishing" (EO-WF-004).
 */

/** The buttons that publish or schedule (or open the pre-publish panel that does). */
export const PUBLISH_SELECTOR = [
	'.editor-post-publish-button__button',
	'.editor-post-publish-panel__toggle',
	'.editor-post-publish-button',
].join( ',' );

export const REASON_ID = 'eo-publish-lock-reason';
const MARK = 'data-eo-publish-locked';

/**
 * Lock the Publish button until the returned function is called.
 *
 * @param {Object}   options
 * @param {string}   options.reason    Why it's locked ("Needs approval before publishing").
 * @param {Function} options.onBlocked Called when someone tries it anyway.
 * @param {Document} [options.doc]     Document.
 * @return {Function} Unlock.
 */
export function guardPublish( { reason, onBlocked, doc = document } ) {
	let note = doc.getElementById( REASON_ID );
	if ( ! note ) {
		note = doc.createElement( 'span' );
		note.id = REASON_ID;
		note.hidden = true;
		doc.body.appendChild( note );
	}
	note.textContent = reason;

	const mark = () => {
		doc.querySelectorAll( PUBLISH_SELECTOR ).forEach( ( button ) => {
			if ( button.getAttribute( MARK ) === '1' ) {
				return;
			}
			button.setAttribute( MARK, '1' );
			button.setAttribute( 'aria-disabled', 'true' );
			button.setAttribute( 'aria-describedby', REASON_ID );
			button.setAttribute( 'title', reason );
		} );
	};

	const stop = ( event ) => {
		const button = event.target?.closest?.( PUBLISH_SELECTOR );
		if ( ! button ) {
			return;
		}
		event.preventDefault();
		event.stopImmediatePropagation();
		onBlocked?.();
	};

	mark();
	doc.addEventListener( 'click', stop, true );
	const Observer = doc.defaultView?.MutationObserver;
	const observer = Observer ? new Observer( mark ) : null;
	observer?.observe( doc.body, { childList: true, subtree: true } );

	return () => {
		observer?.disconnect();
		doc.removeEventListener( 'click', stop, true );
		doc.querySelectorAll( `[${ MARK }]` ).forEach( ( button ) => {
			button.removeAttribute( MARK );
			button.removeAttribute( 'aria-disabled' );
			button.removeAttribute( 'title' );
			if ( button.getAttribute( 'aria-describedby' ) === REASON_ID ) {
				button.removeAttribute( 'aria-describedby' );
			}
		} );
		note?.remove();
	};
}

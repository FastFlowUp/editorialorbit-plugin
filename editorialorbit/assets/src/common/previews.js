/**
 * Preview and Share preview link on this site (SCR-WF-17, EO-WF-034, EO-WF-035; M1-T93, M1-T94).
 * The task page wires these into the editor toolbar, the Publish tab's card for this site and
 * the Preview menu:
 *
 *   await openPreview( api, task.id );                 // opens the copy in a new tab
 *   const { message } = await sharePreviewLink( api, task.id, dates );
 *   toast( message );                                  // "Link copied · works until 14:32"
 *
 * Both call `POST /tasks/{id}/previews`; errors reject with apiFetch's `{code, message}`
 * (`eorb_no_content` → "Write something first").
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Create or refresh the preview copy and get a signed link.
 *
 * @param {Function} api    Client from createApi().
 * @param {number}   taskId Task.
 * @param {boolean}  share  "Share preview link" (logged as `preview.link_copied`).
 * @return {Promise<{url: string, expiresAt: string}>} The link.
 */
export async function requestPreview( api, taskId, share = false ) {
	const data = await api( `/tasks/${ taskId }/previews`, {
		method: 'POST',
		data: { share: !! share },
	} );
	return { url: data.preview_url, expiresAt: data.expires_at };
}

/**
 * Preview: open the copy in a new tab. The tab opens at once (inside the click, so pop-up
 * blockers allow it) and goes to the signed link when it is ready; it closes on failure.
 *
 * @param {Function} api    Client.
 * @param {number}   taskId Task.
 * @param {Window}   win    Window (tests).
 * @return {Promise<{url: string, expiresAt: string}>} The link.
 */
export async function openPreview( api, taskId, win = window ) {
	const tab = win.open( '', '_blank' );
	try {
		const link = await requestPreview( api, taskId, false );
		if ( tab ) {
			tab.opener = null;
			tab.location.href = link.url;
		} else {
			win.open( link.url, '_blank', 'noopener' );
		}
		return link;
	} catch ( error ) {
		tab?.close();
		throw error;
	}
}

/**
 * "Works until 14:32" in the site time zone (or the browser's without a date adapter).
 *
 * @param {string} expiresAt ISO time.
 * @param {Object} dates     Orbit UI date adapter (optional).
 * @return {string} Time, e.g. `14:32`.
 */
export function expiryTime( expiresAt, dates ) {
	// The Orbit UI adapter formats in the site's time zone; the browser's may differ (R308).
	if ( dates?.format ) {
		return dates.format( expiresAt, 'time' );
	}
	const when = new Date( expiresAt );
	return Number.isNaN( when.getTime() )
		? ''
		: `${ String( when.getHours() ).padStart( 2, '0' ) }:${ String(
				when.getMinutes()
		  ).padStart( 2, '0' ) }`;
}

/**
 * Share preview link: refresh the copy, copy a signed link to the clipboard.
 *
 * @param {Function} api       Client.
 * @param {number}   taskId    Task.
 * @param {Object}   dates     Orbit UI date adapter (optional).
 * @param {Object}   clipboard Clipboard (tests).
 * @return {Promise<{url: string, expiresAt: string, copied: boolean, message: string}>} Result;
 *         `copied` is false when the browser refused the clipboard (show the link instead).
 */
export async function sharePreviewLink(
	api,
	taskId,
	dates,
	clipboard = window.navigator?.clipboard
) {
	const link = await requestPreview( api, taskId, true );
	let copied = false;
	try {
		await clipboard.writeText( link.url );
		copied = true;
	} catch {
		copied = false;
	}
	const time = expiryTime( link.expiresAt, dates );
	const message = copied
		? sprintf(
				/* translators: %s: time the link stops working, e.g. 14:32. */
				__( 'Link copied · works until %s', 'editorialorbit' ),
				time
		  )
		: sprintf(
				/* translators: %s: time the link stops working, e.g. 14:32. */
				__(
					'Couldn’t copy the link. Copy it from here · works until %s',
					'editorialorbit'
				),
				time
		  );
	return { ...link, copied, message };
}

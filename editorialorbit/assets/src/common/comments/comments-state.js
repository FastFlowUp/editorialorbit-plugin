/**
 * Pure helpers for the task Comments panel (M1-T38, EO-WF-007): the thread list as
 * `GET /tasks/{id}/comments` returns it (top-level comments oldest first, each with
 * `replies[]` one level deep; R84 stubs for deleted comments with replies), and the changes
 * a post, edit or delete makes to it.
 */

/** Seconds the author may edit a comment (CommentService::EDIT_WINDOW). */
export const EDIT_WINDOW_SECONDS = 15 * 60;

/** Threads per request; the panel reads every page (rest-api.md: max 100). */
export const COMMENTS_PER_PAGE = 100;

/** Most pages the panel reads (2,000 threads). */
export const MAX_PAGES = 20;

/** Characters `GET /users` needs before it searches. */
export const MENTION_MIN_SEARCH = 2;

/**
 * Visible comments: top-level and replies, without deleted stubs.
 *
 * @param {Array} threads Threads.
 * @return {number} Count.
 */
export function countComments( threads ) {
	return ( threads || [] ).reduce(
		( total, thread ) =>
			total +
			( thread.deleted ? 0 : 1 ) +
			( thread.replies || [] ).filter( ( reply ) => ! reply.deleted )
				.length,
		0
	);
}

/**
 * Add a comment the server just saved: a reply goes under its top-level parent (the server
 * has already attached a reply to a reply to the top level), a new thread goes last.
 *
 * @param {Array}  threads Threads.
 * @param {Object} comment Saved comment.
 * @return {Array} New threads.
 */
export function addComment( threads, comment ) {
	if ( comment.parent_id ) {
		return threads.map( ( thread ) =>
			thread.id === comment.parent_id
				? {
						...thread,
						replies: [
							...( thread.replies || [] ).filter(
								( reply ) => reply.id !== comment.id
							),
							comment,
						],
				  }
				: thread
		);
	}
	return [
		...threads.filter( ( thread ) => thread.id !== comment.id ),
		{ ...comment, replies: comment.replies || [] },
	];
}

/**
 * Put an edited comment in place; a top-level comment keeps its loaded replies.
 *
 * @param {Array}  threads Threads.
 * @param {Object} comment Saved comment.
 * @return {Array} New threads.
 */
export function replaceComment( threads, comment ) {
	return threads.map( ( thread ) => {
		if ( thread.id === comment.id ) {
			return { ...comment, replies: thread.replies || [] };
		}
		if ( comment.parent_id && thread.id === comment.parent_id ) {
			return {
				...thread,
				replies: ( thread.replies || [] ).map( ( reply ) =>
					reply.id === comment.id ? comment : reply
				),
			};
		}
		return thread;
	} );
}

/**
 * A deleted top-level comment with replies (R84): empty body, no author.
 *
 * @param {Object} comment Comment.
 * @return {Object} Stub.
 */
function stub( comment ) {
	return {
		...comment,
		deleted: true,
		body: '',
		body_html: '',
		author: null,
		mentions: [],
		can: { edit: false, delete: false },
	};
}

/**
 * Remove a deleted comment from view. A top-level comment with visible replies becomes a
 * stub; a stub left with no replies goes.
 *
 * @param {Array}         threads Threads.
 * @param {number|string} id      Deleted comment.
 * @return {Array} New threads.
 */
export function removeComment( threads, id ) {
	const next = [];
	for ( const thread of threads ) {
		const replies = ( thread.replies || [] ).filter(
			( reply ) => reply.id !== id
		);
		const hasReplies = replies.some( ( reply ) => ! reply.deleted );
		if ( thread.id === id || thread.deleted ) {
			if ( hasReplies ) {
				next.push( { ...stub( thread ), replies } );
			}
			continue;
		}
		next.push( { ...thread, replies } );
	}
	return next;
}

/**
 * Whether the author's 15-minute edit window is still open.
 *
 * @param {Object} comment Comment with `created_at` (ISO 8601).
 * @param {number} now     Milliseconds.
 * @return {boolean} Open.
 */
export function editWindowOpen( comment, now ) {
	const created = Date.parse( comment?.created_at || '' );
	return (
		Number.isFinite( created ) &&
		now - created <= EDIT_WINDOW_SECONDS * 1000
	);
}

/**
 * Turn off `can.edit` on comments whose edit window has closed since they loaded, so the
 * ⋯ menu stops offering Edit (the server would answer `403 eorb_edit_window_closed`).
 *
 * @param {Array}  threads Threads.
 * @param {number} now     Milliseconds.
 * @return {Array} Threads (the same objects when nothing changed).
 */
export function withEditWindow( threads, now ) {
	const close = ( comment ) =>
		comment.can?.edit && ! editWindowOpen( comment, now )
			? { ...comment, can: { ...comment.can, edit: false } }
			: comment;
	return threads.map( ( thread ) => {
		const replies = ( thread.replies || [] ).map( close );
		const top = close( thread );
		return top === thread &&
			replies.every(
				( reply, index ) => reply === thread.replies[ index ]
			)
			? thread
			: { ...top, replies };
	} );
}

/**
 * People from `GET /users` as mention options: the value is the bare user ID, which the
 * composer stores as `@[user:ID]`.
 *
 * @param {Array<{id: number, name: string}>} people People.
 * @return {Array<Object>} Combobox options.
 */
export function mentionOptions( people ) {
	return ( Array.isArray( people ) ? people : [] ).map( ( person ) => ( {
		value: String( person.id ),
		label: person.name,
		kind: 'person',
		avatarId: person.id,
	} ) );
}

/**
 * The task (or campaign) page URL that opens the Comments panel at one comment.
 *
 * @param {number}        objectId     Task or campaign.
 * @param {number|string} id           Comment.
 * @param {string}        adminUrl     wp-admin URL, e.g. `https://site/wp-admin/`.
 * @param {string}        [objectType] `task` (default) or `campaign`.
 * @return {string} URL.
 */
export function commentLink( objectId, id, adminUrl, objectType = 'task' ) {
	const base = String( adminUrl || '' ).replace( /\/*$/, '/' );
	const page =
		objectType === 'campaign'
			? `eorb-campaigns&campaign=${ objectId }`
			: `eorb-task&id=${ objectId }`;
	return `${ base }admin.php?page=${ page }&rail=comments&comment=${ id }`;
}

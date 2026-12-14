/**
 * Shared rules for the Related posts picker and the Meaningful update switch (EO-CORE-023,
 * EO-CORE-024): the task page's Details tab and Publish tab, and the block editor panel
 * (`article-tools`). Plain functions, so Jest covers them without a screen.
 */

/** Most picks per post (RelatedPosts::MAX_PICKS). */
export const MAX_PICKS = 10;

/**
 * Add a post to the picks: at the end, once, never the post itself, at most `max`.
 *
 * @param {Array<{id: number}>} picks  Current picks.
 * @param {{id: number}}        ref    Post to add.
 * @param {number}              postId The post being edited.
 * @param {number}              [max]  Most picks.
 * @return {Array<{id: number}>} New picks (the same array when nothing changes).
 */
export function addPick( picks, ref, postId, max = MAX_PICKS ) {
	const id = Number( ref?.id );
	if (
		! id ||
		id === Number( postId ) ||
		picks.length >= max ||
		picks.some( ( pick ) => Number( pick.id ) === id )
	) {
		return picks;
	}
	return [ ...picks, { ...ref, id } ];
}

/**
 * Remove a pick.
 *
 * @param {Array<{id: number}>} picks Current picks.
 * @param {number}              id    Post to remove.
 * @return {Array<{id: number}>} New picks.
 */
export function removePick( picks, id ) {
	return picks.filter( ( pick ) => Number( pick.id ) !== Number( id ) );
}

/**
 * Move a pick up (-1) or down (+1).
 *
 * @param {Array<{id: number}>} picks Current picks.
 * @param {number}              index Position of the pick.
 * @param {number}              delta -1 or +1.
 * @return {Array<{id: number}>} New picks (the same array at the ends).
 */
export function movePick( picks, index, delta ) {
	const target = index + delta;
	if ( index < 0 || index >= picks.length || target < 0 ) {
		return picks;
	}
	if ( target >= picks.length ) {
		return picks;
	}
	const next = [ ...picks ];
	const [ item ] = next.splice( index, 1 );
	next.splice( target, 0, item );
	return next;
}

/**
 * The IDs to send with `PUT /posts/{id}/related`.
 *
 * @param {Array<{id: number}>} picks Picks.
 * @return {number[]} IDs in order.
 */
export function pickIds( picks ) {
	return picks.map( ( pick ) => Number( pick.id ) ).filter( Boolean );
}

/**
 * Search results not already picked and not the post itself, as Combobox options.
 *
 * @param {Array<{id: number, title: string, date?: string}>} results Search results.
 * @param {Array<{id: number}>}                               picks   Current picks.
 * @param {number}                                            postId  The post being edited.
 * @return {Array<{value: string, label: string}>} Options.
 */
export function searchOptions( results, picks, postId ) {
	const taken = new Set( picks.map( ( pick ) => Number( pick.id ) ) );
	return ( Array.isArray( results ) ? results : [] )
		.filter(
			( ref ) =>
				Number( ref.id ) !== Number( postId ) &&
				! taken.has( Number( ref.id ) )
		)
		.map( ( ref ) => ( {
			value: String( ref.id ),
			label: ref.title,
			hint: ref.date ? String( ref.date ).slice( 0, 10 ) : undefined,
		} ) );
}

/**
 * Whether the stamp is later than publishing (the server applies the threshold too).
 *
 * @param {string|null} updatedAt   ISO stamp.
 * @param {string|null} publishedAt ISO publish date.
 * @return {boolean} Later.
 */
export function isLaterThanPublish( updatedAt, publishedAt ) {
	if ( ! updatedAt ) {
		return false;
	}
	if ( ! publishedAt ) {
		return true;
	}
	return Date.parse( updatedAt ) > Date.parse( publishedAt );
}

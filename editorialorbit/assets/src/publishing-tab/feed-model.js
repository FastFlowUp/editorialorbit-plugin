/**
 * Plain helpers for feed cards under "Where to publish" (SCR-WF-10, M4-T33, EO-FEED-007):
 * splitting a task's targets into sites and feeds, the status pill of a feed card and the
 * feeds that can still be added.
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Whether a target is a feed destination.
 *
 * @param {Object} target Target from `GET /tasks/{id}/targets`.
 * @return {boolean} Feed.
 */
export function isFeedTarget( target ) {
	return target?.target_type === 'feed';
}

/**
 * A task's targets split into site cards and feed cards.
 *
 * @param {Array} targets Targets.
 * @return {{sites: Array, feeds: Array}} Split.
 */
export function splitTargets( targets ) {
	const list = Array.isArray( targets ) ? targets : [];
	return {
		sites: list.filter( ( target ) => ! isFeedTarget( target ) ),
		feeds: list.filter( isFeedTarget ),
	};
}

/**
 * The status pill of a feed card.
 *
 * @param {string} status `display_status`: `included`, `included_by_rule`, `scheduled`,
 *                        `scheduled_after_approval` or `removed`.
 * @return {{status?: string, flag?: string, label: string, afterApproval?: boolean}} Pill.
 */
export function feedPill( status ) {
	switch ( status ) {
		case 'included':
			return {
				status: 'published',
				label: __( 'Included', 'editorialorbit' ),
			};
		case 'included_by_rule':
			return {
				status: 'published',
				label: __( 'Included by rule', 'editorialorbit' ),
			};
		case 'scheduled_after_approval':
			return {
				status: 'scheduled',
				label: __( 'Scheduled · after approval', 'editorialorbit' ),
				afterApproval: true,
			};
		case 'scheduled':
			return {
				status: 'scheduled',
				label: __( 'Scheduled', 'editorialorbit' ),
			};
		default:
			return {
				flag: 'not-scheduled',
				label: __( 'Removed', 'editorialorbit' ),
			};
	}
}

/**
 * The card title: "Feed · Partner newsletter".
 *
 * @param {Object} target Feed target.
 * @return {string} Title.
 */
export function feedTitle( target ) {
	return sprintf(
		/* translators: %s: feed name. */
		__( 'Feed · %s', 'editorialorbit' ),
		target?.feed?.name || ''
	);
}

/**
 * Feeds the picker offers: every feed, marked when the task already has it (not removed).
 *
 * @param {Array} feeds   `GET /feeds` (`{id, name}` at least).
 * @param {Array} targets The task's feed targets.
 * @return {Array<{id: number, name: string, added: boolean}>} Choices.
 */
export function feedChoices( feeds, targets ) {
	const have = new Set(
		( targets || [] )
			.filter( ( target ) => target.display_status !== 'removed' )
			.map( ( target ) => Number( target.feed?.id ) )
	);
	return ( Array.isArray( feeds ) ? feeds : [] ).map( ( feed ) => ( {
		id: Number( feed.id ),
		name: feed.name,
		added: have.has( Number( feed.id ) ),
	} ) );
}

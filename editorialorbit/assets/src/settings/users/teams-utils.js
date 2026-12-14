/**
 * Pure helpers for the Teams section (SCR-SET-17, EO-SET-016).
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/** Team names: 1 to 100 characters (TeamService::NAME_MAX). */
export const TEAM_NAME_MAX = 100;

/**
 * "4 people".
 *
 * @param {number} count Members.
 * @return {string} Text.
 */
export function peopleCount( count ) {
	const n = Number( count ) || 0;
	return sprintf(
		/* translators: %d: number of people. */
		_n( '%d person', '%d people', n, 'editorialorbit' ),
		n
	);
}

/**
 * How many distinct sets of steps use a team (`used_by.workflows` lists one entry per step).
 *
 * @param {{workflows?: Array<{id: number}>}} usedBy `used_by` from `GET /teams/{id}`.
 * @return {number} Sets of steps.
 */
export function workflowCount( usedBy ) {
	return new Set( ( usedBy?.workflows || [] ).map( ( entry ) => entry.id ) )
		.size;
}

/**
 * Whether deleting the team needs a replacement.
 *
 * @param {{workflows?: Array, open_steps?: number}} usedBy `used_by`.
 * @return {boolean} In use.
 */
export function inUse( usedBy ) {
	return (
		( usedBy?.workflows || [] ).length > 0 ||
		Number( usedBy?.open_steps ) > 0
	);
}

/**
 * The quiet line under a team's name: "4 people · used by 2 sets of steps".
 *
 * @param {{member_count?: number}} team   Team.
 * @param {Object|undefined}        usedBy `used_by`, when known.
 * @return {string} Text.
 */
export function teamSummary( team, usedBy ) {
	const parts = [ peopleCount( team.member_count ) ];
	const sets = workflowCount( usedBy );
	if ( sets > 0 ) {
		parts.push(
			sprintf(
				/* translators: %d: number of sets of steps. */
				_n(
					'used by %d set of steps',
					'used by %d sets of steps',
					sets,
					'editorialorbit'
				),
				sets
			)
		);
	}
	return parts.join( ' · ' );
}

/**
 * Sentences for the delete dialog: which sets of steps and how many open steps use it.
 *
 * @param {{workflows?: Array<{id: number, name: string, step: string}>, open_steps?: number}} usedBy `used_by`.
 * @return {string[]} Lines.
 */
export function usageLines( usedBy ) {
	const lines = ( usedBy?.workflows || [] ).map( ( entry ) =>
		sprintf(
			/* translators: 1: set of steps name, 2: step name. */
			__( '%1$s › %2$s', 'editorialorbit' ),
			entry.name,
			entry.step
		)
	);
	const open = Number( usedBy?.open_steps ) || 0;
	if ( open > 0 ) {
		lines.push(
			sprintf(
				/* translators: %d: number of steps in progress. */
				_n(
					'%d task step in progress',
					'%d task steps in progress',
					open,
					'editorialorbit'
				),
				open
			)
		);
	}
	return lines;
}

/**
 * Check a team form before sending it.
 *
 * @param {{name: string}} values Form values.
 * @return {Object<string, string>} Field => message (empty when fine).
 */
export function validateTeam( values ) {
	const name = String( values?.name || '' ).trim();
	if ( ! name || name.length > TEAM_NAME_MAX ) {
		return {
			name: __(
				'Give the team a name of 1 to 100 characters.',
				'editorialorbit'
			),
		};
	}
	return {};
}

/**
 * Member IDs of a team form's people.
 *
 * @param {Array<{type: string, value: number}>} members Picker values.
 * @return {number[]} Sorted IDs.
 */
export function memberIds( members ) {
	return [
		...new Set(
			( members || [] )
				.filter( ( member ) => member.type === 'user' )
				.map( ( member ) => Number( member.value ) )
		),
	].sort( ( a, b ) => a - b );
}

/**
 * Whether two ID lists hold the same people.
 *
 * @param {number[]} a First.
 * @param {number[]} b Second.
 * @return {boolean} Same.
 */
export function sameIds( a, b ) {
	const left = [ ...a ].sort( ( x, y ) => x - y );
	const right = [ ...b ].sort( ( x, y ) => x - y );
	return (
		left.length === right.length &&
		left.every( ( id, index ) => id === right[ index ] )
	);
}

/**
 * Several reviewers on one step in the Steps panel (EO-WF-036, SCR-WF-02, M1-T115): the
 * words for each reviewer's state and the step's rule, from the Run's `reviews`
 * (rest-api.md `GET /tasks/{id}/reviews`). Pure helpers, so they're tested without a browser.
 */
import { __, sprintf } from '@wordpress/i18n';

/** Reviewer statuses (`eorb_step_reviews.status`). */
export const PENDING = 'pending';
export const APPROVED = 'approved';
export const CHANGES_REQUESTED = 'changes_requested';
export const NOT_NEEDED = 'not_needed';

/**
 * The reviewer rows of a run step, or null when it has none.
 *
 * @param {Object} step Run step (`steps[].reviews`).
 * @return {Object|null} `reviews`.
 */
export function stepReviews( step ) {
	const reviews = step?.reviews;
	return reviews &&
		Array.isArray( reviews.reviewers ) &&
		reviews.reviewers.length
		? reviews
		: null;
}

/**
 * The badge for a reviewer's state: its word and tone.
 *
 * @param {string} status Status.
 * @return {{label: string, tone: string}} Badge.
 */
export function reviewBadge( status ) {
	switch ( status ) {
		case APPROVED:
			return { label: __( 'Approved', 'editorialorbit' ), tone: 'ok' };
		case CHANGES_REQUESTED:
			return {
				label: __( 'Asked for changes', 'editorialorbit' ),
				tone: 'error',
			};
		case NOT_NEEDED:
			return { label: __( 'Not needed', 'editorialorbit' ), tone: 'off' };
		default:
			return { label: __( 'Waiting', 'editorialorbit' ), tone: 'warn' };
	}
}

/**
 * Who a reviewer row is ("Legal team", "Maya Chen").
 *
 * @param {Object} row Reviewer.
 * @return {string} Name.
 */
export function reviewerWho( row ) {
	return row?.assignee?.name || '';
}

/**
 * The line under a reviewer: who decided and when ("Maya Chen · 4 Dec, 10:12"), why it
 * isn't needed, or ''.
 *
 * @param {Object}   row    Reviewer.
 * @param {Function} format `( iso ) => string`.
 * @return {string} Text.
 */
export function reviewDetail( row, format ) {
	if ( row?.status === NOT_NEEDED ) {
		return row.rule_result === 'skipped'
			? __( 'Rule didn’t match', 'editorialorbit' )
			: __( 'Another reviewer approved', 'editorialorbit' );
	}
	if (
		( row?.status === APPROVED || row?.status === CHANGES_REQUESTED ) &&
		row.decided_by?.name
	) {
		return row.decided_at
			? sprintf(
					/* translators: 1: person, 2: date and time. */
					__( '%1$s · %2$s', 'editorialorbit' ),
					row.decided_by.name,
					format( row.decided_at )
			  )
			: row.decided_by.name;
	}
	return '';
}

/**
 * The step's rule and where it stands: "Everyone listed · 1 of 2 approved", "Any one of
 * them", plus "Needs a second person" when one person has approved every row so far.
 *
 * @param {Object} reviews `reviews`.
 * @return {string} Text.
 */
export function reviewSummary( reviews ) {
	const rows = ( reviews?.reviewers || [] ).filter(
		( row ) => row.status !== NOT_NEEDED
	);
	const approved = rows.filter( ( row ) => row.status === APPROVED ).length;
	const parts = [];
	if ( reviews?.review_mode === 'any' ) {
		parts.push( __( 'Any one of them', 'editorialorbit' ) );
	} else {
		parts.push(
			__( 'Everyone listed', 'editorialorbit' ),
			sprintf(
				/* translators: 1: reviewers who approved, 2: reviewers. */
				__( '%1$d of %2$d approved', 'editorialorbit' ),
				approved,
				rows.length
			)
		);
	}
	if ( Number( reviews?.min_distinct_approvers ) === 2 ) {
		parts.push(
			reviews?.needs_second_person
				? __( 'Needs a second person', 'editorialorbit' )
				: __( 'Two different people', 'editorialorbit' )
		);
	}
	return parts.join( ' · ' );
}

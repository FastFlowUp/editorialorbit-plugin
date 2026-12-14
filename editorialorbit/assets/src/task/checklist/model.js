/**
 * Checklist results (EO-WF-015, M1-T45) turned into Orbit UI Checklist rows.
 *
 * A result is `{rule, label, mode: blocking|advisory, when: before_approval|before_publish,
 * status: pass|fail|skipped, passed, detail, fix: write|details|''}` (from `gate.checklist`
 * of the Run, `POST /editor/{post_id}/checklist` or `409 eorb_checklist_blocking`
 * `data.rules`).
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * The results in a list, ignoring anything that isn't one.
 *
 * @param {any} value Results.
 * @return {Object[]} Results.
 */
export function results( value ) {
	return Array.isArray( value )
		? value.filter(
				( item ) => item && typeof item === 'object' && item.rule
		  )
		: [];
}

/**
 * The checklist results the task's Run carries.
 *
 * @param {Object} task Task with `run.gate.checklist` (R150).
 * @return {Object[]} Results.
 */
export function taskResults( task ) {
	return results( task?.run?.gate?.checklist );
}

/**
 * "3 of 4 checks pass" (TC-WF-015e). Skipped rules count as passing.
 *
 * @param {Object[]} list Results.
 * @return {string} Sentence, or '' with no rules.
 */
export function summaryText( list ) {
	const all = results( list );
	if ( ! all.length ) {
		return '';
	}
	const passing = all.filter( ( item ) => item.passed !== false ).length;
	return sprintf(
		/* translators: 1: checks that pass, 2: all checks. */
		__( '%1$d of %2$d checks pass', 'editorialorbit' ),
		passing,
		all.length
	);
}

/**
 * When a rule is checked, in plain words.
 *
 * @param {string} when `before_approval` or `before_publish`.
 * @return {string} Words.
 */
export function whenText( when ) {
	return when === 'before_publish'
		? __( 'Before publishing', 'editorialorbit' )
		: __( 'Before approval', 'editorialorbit' );
}

/**
 * The task page address that fixes a rule (`&tab=write|details`; the featured image rules add
 * `#eo-detail-featured`).
 *
 * @param {Object} result Result (`fix`).
 * @param {Object} task   Task (`id`).
 * @param {string} base   Admin URL of the task page (`admin.php?page=eorb-task`).
 * @return {string} URL, or ''.
 */
export function fixHref( result, task, base = 'admin.php?page=eorb-task' ) {
	if ( ! task?.id || ! [ 'write', 'details' ].includes( result?.fix ) ) {
		return '';
	}
	// The featured image rules open Details at Featured image (M1-T133, R214).
	const hash =
		result.fix === 'details' &&
		String( result.rule || '' ).startsWith( 'featured_image' )
			? '#eo-detail-featured'
			: '';
	return `${ base }&id=${ task.id }&tab=${ result.fix }${ hash }`;
}

/**
 * One result as a Checklist row: passing (`done`), skipped (`open`, "Not available on this
 * site": it never blocks, TC-WF-015f), failing blocking (`blocking`) or failing advisory
 * (`missing`, "Warning only: you can still …").
 *
 * @param {Object}  result         Result.
 * @param {Object}  [options]
 * @param {boolean} [options.when] Add when it's checked to the description.
 * @param {string}  [options.href] Fix link.
 * @return {{id: string, label: string, description?: string, status: string, href?: string}} Row
 *         (`href` is the Fix link; screens turn it into the row's action).
 */
export function checklistItem( result, { when = false, href = '' } = {} ) {
	const parts = [];
	if ( result.detail ) {
		parts.push( result.detail );
	}
	let status = 'done';
	if ( result.status === 'skipped' ) {
		status = 'open';
	} else if ( result.passed === false ) {
		status = result.mode === 'advisory' ? 'missing' : 'blocking';
		if ( result.mode === 'advisory' ) {
			parts.push(
				result.when === 'before_publish'
					? __(
							'Warning only: you can still publish.',
							'editorialorbit'
					  )
					: __(
							'Warning only: it can still be approved.',
							'editorialorbit'
					  )
			);
		}
	}
	if ( when ) {
		parts.push( whenText( result.when ) );
	}
	return {
		id: `checklist-${ result.rule }-${ result.when }-${ result.label }`,
		label: result.label || result.rule,
		description: parts.length ? parts.join( ' · ' ) : undefined,
		status,
		...( href && ( status === 'blocking' || status === 'missing' )
			? { href }
			: {} ),
	};
}

/**
 * Rows for a list of results, failing first.
 *
 * @param {Object[]} list               Results.
 * @param {Object}   [options]
 * @param {string}   [options.when]     Only rules checked at this moment.
 * @param {boolean}  [options.showWhen] Say when each is checked.
 * @param {Function} [options.href]     `( result ) => string` fix link.
 * @return {Object[]} Checklist rows.
 */
export function checklistItems(
	list,
	{ when = '', showWhen = false, href } = {}
) {
	const rank = { blocking: 0, missing: 1, open: 2, done: 3 };
	return results( list )
		.filter( ( item ) => ! when || item.when === when )
		.map( ( item ) =>
			checklistItem( item, {
				when: showWhen,
				href: href ? href( item ) : '',
			} )
		)
		.sort( ( a, b ) => rank[ a.status ] - rank[ b.status ] );
}

/**
 * Whether a blocking rule fails at a moment.
 *
 * @param {Object[]} list Results.
 * @param {string}   when `before_approval` or `before_publish`.
 * @return {Object|null} The first failing blocking result, or null.
 */
export function firstBlocking( list, when ) {
	return (
		results( list ).find(
			( item ) =>
				item.passed === false &&
				item.mode !== 'advisory' &&
				item.when === when
		) || null
	);
}

/**
 * Plain words for a step's due date and escalation (SCR-WF-01 step summary; EO-WF-013).
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { DUE_BEFORE_PLANNED } from './utils';

/**
 * "2 days after the step starts".
 *
 * @param {Object} step Step.
 * @return {string} Text.
 */
export function dueText( step ) {
	if ( step.due_offset_days === null || step.due_offset_days === undefined ) {
		return __( 'No due date', 'editorialorbit' );
	}
	const days = step.due_offset_days;
	if ( step.due_mode === DUE_BEFORE_PLANNED ) {
		return days === 0
			? __( 'On the planned date', 'editorialorbit' )
			: sprintf(
					/* translators: %d: number of days. */
					_n(
						'%d day before the planned date',
						'%d days before the planned date',
						days,
						'editorialorbit'
					),
					days
			  );
	}
	return days === 0
		? __( 'The day the step starts', 'editorialorbit' )
		: sprintf(
				/* translators: %d: number of days. */
				_n(
					'%d day after the step starts',
					'%d days after the step starts',
					days,
					'editorialorbit'
				),
				days
		  );
}

/**
 * "If 1 day late, tell Maya Chen and Legal" (EO-WF-013), or '' without escalation.
 *
 * @param {Object} step Step.
 * @return {string} Text.
 */
export function escalationText( step ) {
	if (
		step.due_offset_days === null ||
		step.due_offset_days === undefined ||
		! step.escalate_to?.length
	) {
		return '';
	}
	const names = step.escalate_to
		.map( ( item ) => item.name || __( 'Unknown', 'editorialorbit' ) )
		.join( ', ' );
	const days = Number( step.escalation_delay_days ) || 0;
	if ( days === 0 ) {
		return sprintf(
			/* translators: %s: names of the people and teams told. */
			__( 'Once it’s late, tell %s', 'editorialorbit' ),
			names
		);
	}
	return sprintf(
		/* translators: 1: number of days, 2: names of the people and teams told. */
		_n(
			'If %1$d day late, tell %2$s',
			'If %1$d days late, tell %2$s',
			days,
			'editorialorbit'
		),
		days,
		names
	);
}

/**
 * WaitingOnBadge (EO-PLAN-037 AC2): "Waiting on TSK-40" while a task depends on one that isn't
 * Published, completed or archived (the Task shape's `waiting_on: [{id, ref}]`), with "+N"
 * for more. A reminder only: nothing is blocked (Plan rule 14). The List view's Depends on
 * column draws the same words.
 *
 *   <WaitingOnBadge waiting={ task.waiting_on } />
 */
import { __, sprintf } from '@wordpress/i18n';
import { Badge } from '@editorialorbit/ui';

/**
 * The badge text, or '' when the task waits on nothing.
 *
 * @param {Array<{ref: string}>|undefined} waiting `waiting_on`.
 * @return {string} "Waiting on TSK-40" or "Waiting on TSK-40 +2".
 */
export function waitingOnText( waiting ) {
	const list = Array.isArray( waiting ) ? waiting.filter( Boolean ) : [];
	if ( ! list.length ) {
		return '';
	}
	const first = sprintf(
		/* translators: %s: reference ID of the task this one waits for, e.g. TSK-40. */
		__( 'Waiting on %s', 'editorialorbit' ),
		list[ 0 ].ref
	);
	return list.length > 1
		? sprintf(
				/* translators: 1: "Waiting on TSK-40"; 2: number of other tasks. */
				__( '%1$s +%2$d', 'editorialorbit' ),
				first,
				list.length - 1
		  )
		: first;
}

/**
 * @param {Object} props
 * @param {Array}  props.waiting     `waiting_on`.
 * @param {string} [props.className] Extra class.
 */
export function WaitingOnBadge( { waiting, className, ...rest } ) {
	const text = waitingOnText( waiting );
	if ( ! text ) {
		return null;
	}
	return (
		<Badge
			variant="result"
			tone="warn"
			size="sm"
			className={ className }
			title={ ( waiting || [] ).map( ( item ) => item.ref ).join( ', ' ) }
			{ ...rest }
		>
			{ text }
		</Badge>
	);
}

export default WaitingOnBadge;

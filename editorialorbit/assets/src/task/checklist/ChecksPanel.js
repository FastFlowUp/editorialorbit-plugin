/**
 * The Checks button's count and the Checks panel on the Write tab (EO-WF-015, M1-T45). The
 * count also runs the re-check while the writer types, since the strip is always there.
 */
import { __, sprintf } from '@wordpress/i18n';
import ChecklistRows from './ChecklistRows';
import {
	checklistItems,
	fixHref,
	results,
	summaryText,
	taskResults,
} from './model';
import { useChecklistState } from './store';
import useRecheck from './useRecheck';

/**
 * The latest results: the live re-check once there is one, else the Run's.
 *
 * @param {Object} task Task.
 * @return {{list: Object[], busy: boolean}} Results.
 */
function useResults( task ) {
	const state = useChecklistState( task?.id );
	return {
		list: state.list ? results( state.list ) : taskResults( task ),
		busy: state.busy,
	};
}

/**
 * The count on the Checks button; it also runs the re-check, since the strip is always there.
 *
 * @param {Object}   props
 * @param {Object}   props.task Task.
 * @param {Function} props.api  Fetcher.
 * @param {Object}   props.doc  The editor's current doc.
 * @return {Element|null} Indicator.
 */
export function ChecklistIndicator( { task, api, doc } ) {
	useRecheck( {
		task,
		api,
		doc,
		enabled: taskResults( task ).length > 0,
	} );
	const { list } = useResults( task );
	if ( ! list.length ) {
		return null;
	}
	const passing = list.filter( ( item ) => item.passed !== false ).length;
	const blocking = list.some(
		( item ) => item.passed === false && item.mode !== 'advisory'
	);
	let state = 'advisory';
	if ( passing === list.length ) {
		state = 'pass';
	} else if ( blocking ) {
		state = 'blocking';
	}
	return (
		<span className="eo-checks-count" data-state={ state }>
			<span aria-hidden="true">{ ` ${ passing }/${ list.length }` }</span>
			<span className="eo-visually-hidden">
				{ sprintf(
					/* translators: %s: e.g. "3 of 4 checks pass". */
					__( ', %s', 'editorialorbit' ),
					summaryText( list )
				) }
			</span>
		</span>
	);
}

/**
 * The panel body.
 *
 * @param {Object} props
 * @param {Object} props.task Task.
 * @param {Object} props.boot Boot data (`adminUrl`).
 * @return {Element} Panel.
 */
export function ChecklistPanel( { task, boot } ) {
	const { list, busy } = useResults( task );
	const admin = String( boot?.adminUrl || '' );
	const base = `${
		admin ? admin.replace( /\/?$/, '/' ) : ''
	}admin.php?page=eorb-task`;
	const items = checklistItems( list, {
		showWhen: true,
		href: ( result ) => fixHref( result, task, base ),
	} );
	return (
		<div className="eo-checks" aria-busy={ busy || undefined }>
			<p className="eo-checks__summary" role="status">
				{ busy
					? __( 'Checking…', 'editorialorbit' )
					: summaryText( list ) }
			</p>
			<p className="eo-checks__help">
				{ __(
					'Blocking checks must pass before approval or publishing. Warnings don’t stop anything.',
					'editorialorbit'
				) }
			</p>
			<ChecklistRows items={ items } />
		</div>
	);
}

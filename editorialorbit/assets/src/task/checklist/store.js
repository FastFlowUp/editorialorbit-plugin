/**
 * The latest checklist results per task, shared by the Checks button on the Write strip (which
 * re-checks as the text changes) and the Checks panel (EO-WF-015 AC4).
 *
 *   const list = useChecklistResults( taskId, fallback );
 */
import { useSyncExternalStore } from '@wordpress/element';

const entries = new Map();

function entry( taskId ) {
	if ( ! entries.has( taskId ) ) {
		entries.set( taskId, {
			state: { list: null, busy: false },
			listeners: new Set(),
		} );
	}
	return entries.get( taskId );
}

/**
 * Store the results of a task (or `busy` while a re-check runs).
 *
 * @param {number} taskId Task.
 * @param {Object} patch  `{list?, busy?}`.
 */
export function setChecklist( taskId, patch ) {
	const item = entry( taskId );
	item.state = { ...item.state, ...patch };
	item.listeners.forEach( ( listener ) => listener() );
}

/**
 * The stored state of a task.
 *
 * @param {number} taskId Task.
 * @return {{list: (Object[]|null), busy: boolean}} State.
 */
export function checklistState( taskId ) {
	return entry( taskId ).state;
}

/**
 * Subscribe to a task's results.
 *
 * @param {number} taskId Task.
 * @return {{list: (Object[]|null), busy: boolean}} State.
 */
export function useChecklistState( taskId ) {
	return useSyncExternalStore(
		( listener ) => {
			const item = entry( taskId );
			item.listeners.add( listener );
			return () => item.listeners.delete( listener );
		},
		() => entry( taskId ).state
	);
}

/** Forget every task (tests). */
export function resetChecklist() {
	entries.clear();
}

/**
 * Which templates dialog is open, page-wide (M1-T110). The bundle's own root renders the
 * dialog, so the free task page, the campaign page, "+ New" and Settings can all open it:
 *
 *   window.editorialOrbit.templates.openSave( { type: 'campaign', id: 2, title: '…', tasks: 8 } )
 *   window.editorialOrbit.templates.openStart( { templateId?: 1, type?: 'task' } )
 *   window.editorialOrbit.templates.subscribe( ( event ) => … )   // 'saved' | 'created'
 */

/**
 * @return {{open: Function, close: Function, get: Function, subscribe: Function, emit: Function, onEvent: Function}} Store.
 */
export function createHost() {
	let current = null;
	const listeners = new Set();
	const watchers = new Set();
	const notify = () => listeners.forEach( ( listener ) => listener() );
	return {
		/**
		 * @param {'save'|'start'|'edit'} kind  Dialog.
		 * @param {Object}                props Its props.
		 */
		open( kind, props = {} ) {
			current = { kind, props, key: Date.now() };
			notify();
		},
		close() {
			current = null;
			notify();
		},
		get: () => current,
		subscribe( listener ) {
			listeners.add( listener );
			return () => listeners.delete( listener );
		},
		/**
		 * Tell other parts of the page what happened (the Settings list refreshes).
		 *
		 * @param {string} type    `saved` or `created`.
		 * @param {Object} payload What.
		 */
		emit( type, payload ) {
			watchers.forEach( ( watcher ) => watcher( { type, payload } ) );
		},
		onEvent( watcher ) {
			watchers.add( watcher );
			return () => watchers.delete( watcher );
		},
	};
}

/** The page's host. */
export const host = createHost();

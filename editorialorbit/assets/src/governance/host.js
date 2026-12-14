/**
 * Which governance dialog is open, page-wide: the approval record (task page), the
 * missing-disclosure warning (after submit or approve) and the bulk approval record export
 * (Settings › Activity log).
 */
export function createHost() {
	let current = null;
	const listeners = new Set();
	const notify = () => listeners.forEach( ( listener ) => listener() );
	return {
		/**
		 * @param {'record'|'warning'|'export'} kind  Dialog.
		 * @param {Object}                      props Its props.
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
	};
}

export const host = createHost();

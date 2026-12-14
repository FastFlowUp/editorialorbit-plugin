/**
 * The task page's REST calls against `editorialorbit/v1` (rest-api.md §3, §4), on top of the
 * shared client (`common/api.js`). The page loads with one `GET /tasks/{id}?include[]=…`
 * call (EO-PLAN-033).
 */

/** What the page needs in its one load call. */
export const TASK_INCLUDES = [ 'run', 'watchers' ];

/**
 * The task page calls, on top of a fetcher.
 *
 * @param {Function} fetcher From common/api.js createApi().
 * @return {Object} Calls.
 */
export function taskCalls( fetcher ) {
	return {
		task: ( id, signal ) =>
			fetcher( `/tasks/${ id }`, {
				query: { include: TASK_INCLUDES },
				signal,
			} ),
		rename: ( id, title ) =>
			fetcher( `/tasks/${ id }`, {
				method: 'PATCH',
				data: { title },
			} ),
		watch: ( id, on ) =>
			fetcher( `/tasks/${ id }/watch`, {
				method: on ? 'PUT' : 'DELETE',
			} ),
		watchers: ( id ) => fetcher( `/tasks/${ id }/watchers` ),
		run: ( id, action, data ) =>
			fetcher( `/tasks/${ id }/run/${ action }`, {
				method: 'POST',
				data,
			} ),
		// Sets of steps that are turned on, for Change steps (EO-WF-023).
		workflows: () => fetcher( '/workflows', { query: { active: 1 } } ),
		history: ( id, page ) =>
			fetcher.list( '/activity', {
				query: {
					object_type: 'task',
					object_id: id,
					page,
					per_page: 20,
				},
			} ),
		savePrefs: ( prefs ) =>
			fetcher( '/me/preferences', {
				method: 'PATCH',
				data: { task_page: prefs },
			} ),
		recent: ( id ) =>
			fetcher( '/me/recent', {
				method: 'POST',
				data: { type: 'task', id },
			} ),
	};
}

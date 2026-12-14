/**
 * The Brief panel's REST calls (rest-api.md §5, R83): `GET|PUT|DELETE /tasks/{id}/brief`,
 * `POST /tasks/{id}/brief/seen`, `POST /tasks/{id}/brief/start-drafting` and the brief's history from
 * `GET /activity?object_type=brief&object_id={brief id}`. Brief comments go through the
 * Comments panel with `tag: brief`.
 *
 * @param {Function} fetcher From common/api.js createApi().
 * @return {Object} Calls.
 */
export function briefCalls( fetcher ) {
	return {
		get: ( taskId, signal ) =>
			fetcher( `/tasks/${ taskId }/brief`, { signal } ),
		save: ( taskId, data ) =>
			fetcher( `/tasks/${ taskId }/brief`, { method: 'PUT', data } ),
		remove: ( taskId ) =>
			fetcher( `/tasks/${ taskId }/brief`, { method: 'DELETE' } ),
		// An AI-drafted section saved as written (EO-AI-003); fails quietly.
		decide: ( taskId, key, text ) =>
			fetcher( '/ai/decisions', {
				method: 'POST',
				data: {
					feature: 'brief',
					decision: 'accepted',
					task_id: taskId,
					part: 'brief',
					chars: String( text || '' ).length,
					detail: key,
				},
			} ).catch( () => {} ),
		seen: ( taskId ) =>
			fetcher( `/tasks/${ taskId }/brief/seen`, { method: 'POST' } ),
		startDrafting: ( taskId ) =>
			fetcher( `/tasks/${ taskId }/brief/start-drafting`, {
				method: 'POST',
			} ),
		history: ( briefId, page = 1 ) =>
			fetcher.list( '/activity', {
				query: {
					object_type: 'brief',
					object_id: briefId,
					page,
					per_page: 20,
				},
			} ),
	};
}

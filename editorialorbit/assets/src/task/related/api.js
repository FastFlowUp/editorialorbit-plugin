/**
 * More › Related tasks calls (rest-api.md §3: `GET|POST /tasks/{id}/links`,
 * `DELETE /tasks/{id}/links/{link_id}`; the picker searches `GET /tasks`).
 */
import { pickerQuery } from './model';

/**
 * @param {Function} fetcher From common/api.js createApi().
 * @return {Object} Calls.
 */
export function relatedCalls( fetcher ) {
	return {
		links: ( id ) => fetcher( `/tasks/${ id }/links` ),
		add: ( id, linkedTaskId, type ) =>
			fetcher( `/tasks/${ id }/links`, {
				method: 'POST',
				data: { linked_task_id: linkedTaskId, type },
			} ),
		remove: ( id, linkId ) =>
			fetcher( `/tasks/${ id }/links/${ linkId }`, {
				method: 'DELETE',
			} ),
		search: ( text, signal ) =>
			fetcher( '/tasks', { query: pickerQuery( text ), signal } ),
	};
}

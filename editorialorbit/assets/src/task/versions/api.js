/**
 * Version history calls (rest-api.md content routes, R105): the list, one version with its
 * doc, the current content, and restore.
 *
 * @param {Function} fetcher From common/api.js createApi().
 * @return {Object} Calls.
 */
export function versionCalls( fetcher ) {
	return {
		list: ( id, page = 1 ) =>
			fetcher.list( `/tasks/${ id }/content/versions`, {
				query: { page, per_page: 50 },
			} ),
		get: ( id, version ) =>
			fetcher( `/tasks/${ id }/content/versions/${ version }` ),
		current: ( id ) => fetcher( `/tasks/${ id }/content` ),
		restore: ( id, version ) =>
			fetcher( `/tasks/${ id }/content/versions/${ version }/restore`, {
				method: 'POST',
				data: { confirm: true },
			} ),
	};
}

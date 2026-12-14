/**
 * The Details tab's REST calls (rest-api.md §2–3): label types and their labels, custom
 * fields, task writes and the field order.
 */

/**
 * @param {Function} fetcher From common/api.js createApi().
 * @return {Object} Calls.
 */
export function detailsCalls( fetcher ) {
	return {
		// Every label type; the tab keeps those for tasks or the task's post type.
		labelTypes: () => fetcher( '/label-types' ),
		// Every label type's labels, and the campaigns, for the pickers.
		filters: () => fetcher( '/tasks/filters' ),
		// Custom fields for this kind of task.
		fields: ( postType ) =>
			fetcher( '/fields', {
				query: { object_type: 'task', post_type: postType },
			} ),
		patch: ( id, data ) =>
			fetcher( `/tasks/${ id }`, { method: 'PATCH', data } ),
		sharedOrder: ( postType ) =>
			fetcher( '/field-order', { query: { post_type: postType } } ),
		saveSharedOrder: ( postType, order ) =>
			fetcher( '/field-order', {
				method: 'PUT',
				data: { post_type: postType, order },
			} ),
		saveMyOrder: ( postType, order ) =>
			fetcher( '/me/preferences', {
				method: 'PATCH',
				data: { task_page: { field_order: { [ postType ]: order } } },
			} ),
	};
}

/**
 * The Write tab's REST calls (rest-api.md content routes, M1-T78, M1-T86):
 * `GET /tasks/{id}/content`, `PUT /tasks/{id}/content` with `{doc, expected_version, seo?, excerpt?}`
 * (`409 eorb_conflict` when someone else saved first) and `POST /tasks/{id}/content/sync`
 * (write the post again after "Couldn't update the post"). M9-T02 (EO-WF-047, EO-WF-048):
 * `GET /editor/shortcodes`, `GET /editor/blocks` and `POST /tasks/{id}/content/render`.
 *
 * @param {Function} fetcher From common/api.js createApi().
 * @return {{get: Function, save: Function, sync: Function, shortcodes: Function, blocks: Function, render: Function}} Calls.
 */
export function contentCalls( fetcher ) {
	return {
		get: ( id, signal ) => fetcher( `/tasks/${ id }/content`, { signal } ),
		// `{doc, expected_version}` plus `seo` / `excerpt` from the SEO panel.
		save: ( id, body ) =>
			fetcher( `/tasks/${ id }/content`, { method: 'PUT', data: body } ),
		sync: ( id ) =>
			fetcher( `/tasks/${ id }/content/sync`, { method: 'POST' } ),
		shortcodes: () => fetcher( '/editor/shortcodes' ),
		blocks: () => fetcher( '/editor/blocks' ),
		render: ( id, markup ) =>
			fetcher( `/tasks/${ id }/content/render`, {
				method: 'POST',
				data: { markup },
			} ),
	};
}

/**
 * The editor's `elements` prop (Editor.js): both lists, each allowed to fail on its own (cards
 * then fall back to plain names), and the preview of one shortcode or block.
 *
 * @param {Object} calls  contentCalls().
 * @param {number} taskId Task ID.
 * @return {{load: Function, render: Function}} Elements.
 */
export function elementCalls( calls, taskId ) {
	return {
		load: () =>
			Promise.all( [
				calls.shortcodes().catch( () => null ),
				calls.blocks().catch( () => null ),
			] ).then( ( [ shortcodes, blocks ] ) => {
				if ( ! shortcodes && ! blocks ) {
					throw new Error( 'elements' );
				}
				return { shortcodes, blocks };
			} ),
		render: ( markup ) => calls.render( taskId, markup ),
	};
}

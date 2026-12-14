/**
 * Home's REST calls against `editorialorbit/v1` (rest-api.md): `GET /home`, the approval
 * actions on a run, and dismissing the setup checklist, on top of the shared client
 * (`common/api.js`).
 */

/**
 * The Home calls, on top of a fetcher.
 *
 * @param {Function} fetcher From common/api.js createApi().
 * @return {Object} Calls.
 */
export function homeCalls( fetcher ) {
	return {
		home: ( tab ) => fetcher( '/home', { query: { tab, per_page: 100 } } ),
		approve: ( id ) =>
			fetcher( `/tasks/${ id }/run/approve`, { method: 'POST' } ),
		undoApprove: ( id, token ) =>
			fetcher( `/tasks/${ id }/run/undo-approve`, {
				method: 'POST',
				data: { undo_token: token },
			} ),
		requestChanges: ( id, comment ) =>
			fetcher( `/tasks/${ id }/run/request-changes`, {
				method: 'POST',
				data: { comment },
			} ),
		dismissSetup: () =>
			fetcher( '/onboarding/complete', {
				method: 'POST',
				data: { dismiss_checklist: true },
			} ),
	};
}

export { errorMessage } from '../common/api';

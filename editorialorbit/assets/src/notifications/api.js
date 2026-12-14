/**
 * The drawer's calls that aren't in the shared notifications store
 * (`common/stores/notifications.js`): the bell's live count and the inline Approve with its
 * Undo (rest-api.md `POST /tasks/{id}/run/approve`, `…/run/undo-approve`, R51e). All go
 * through the shared client (`common/api.js`), which uses apiFetch's root and nonce on
 * pages without boot data.
 */
import { apiFromBoot, intHeader } from '../common/api';

/**
 * The unread count only: one unread row and the `X-EO-Unread` header.
 *
 * @param {Function} [api] Client from createApi().
 * @return {Promise<number>} Unread notifications.
 */
export async function fetchUnreadCount( api = apiFromBoot() ) {
	const result = await api.list( '/notifications', {
		query: { status: 'unread', per_page: 1 },
	} );
	return intHeader( result.headers, 'X-EO-Unread', 0 );
}

/**
 * Approves the task's current step (EO-WF-003): `{task, run, undo_token, undo_expires_at}`.
 *
 * @param {number}   taskId Task ID.
 * @param {Function} [api]  Client from createApi().
 * @return {Promise<Object>} The run after approval.
 */
export function approveTask( taskId, api = apiFromBoot() ) {
	return api( `/tasks/${ taskId }/run/approve`, {
		method: 'POST',
		data: {},
	} );
}

/**
 * Undoes an approval inside its 8-second window (R51e).
 *
 * @param {number}   taskId Task ID.
 * @param {string}   token  `undo_token` from the approval.
 * @param {Function} [api]  Client from createApi().
 * @return {Promise<Object>} The reopened run.
 */
export function undoApprove( taskId, token, api = apiFromBoot() ) {
	return api( `/tasks/${ taskId }/run/undo-approve`, {
		method: 'POST',
		data: { undo_token: token },
	} );
}

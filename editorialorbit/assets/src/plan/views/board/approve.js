/**
 * Approving by drag (R135, amends R121): a card dropped from In review onto Approved goes
 * through `POST /tasks/{id}/run/approve`, like the Approve button, so the toast offers the
 * same 8-second Undo (`POST /tasks/{id}/run/undo-approve` with the `undo_token`, R51e).
 * Every other move stays a `PATCH /tasks/{id}` `{status}` (columns.js `moveRequest`).
 */
import { apiFromBoot } from '../../../common/api';
import { broadcastTask, TASK_UPDATED_EVENT } from '../../../common/stores/plan';

/**
 * Whether a move is an approval: In review → Approved. Other moves onto Approved (back
 * from Scheduled, say) aren't approvals and keep the status PATCH.
 *
 * @param {string} from Column the card left.
 * @param {string} to   Column it landed in.
 * @return {boolean} True when the drop approves the current step.
 */
export function isApproveMove( from, to ) {
	return to === 'approved' && from === 'in-review';
}

/**
 * Put the server's task in the Plan store and tell the page's other stores.
 *
 * @param {Object} store  Plan store.
 * @param {Object} before The task as it was on screen.
 * @param {Object} task   The task from the response.
 */
function settle( store, before, task ) {
	if ( task?.id ) {
		const merged = { ...( before || {} ), ...task };
		store.upsertTask( merged );
		broadcastTask( TASK_UPDATED_EVENT, merged );
	}
	store.refresh();
}

/**
 * Approve the task's current step from the board. The card shows Approved at once and goes
 * back when the server refuses (the error is re-thrown for the board's snap-back message).
 *
 * @param {Object}   store Plan store (`getState`, `upsertTask`, `refresh`).
 * @param {Object}   task  The dropped task.
 * @param {Function} [api] Client from createApi().
 * @return {Promise<Object>} `{task, run, undo_token, undo_expires_at}`.
 */
export async function approveByDrop( store, task, api = apiFromBoot() ) {
	const before = store.getState().tasks[ task.id ] || task;
	store.upsertTask( { ...before, status: 'approved', is_sent_back: false } );
	let result;
	try {
		result = await api( `/tasks/${ task.id }/run/approve`, {
			method: 'POST',
			data: {},
		} );
	} catch ( error ) {
		store.upsertTask( before );
		throw error;
	}
	settle( store, before, result?.task );
	return result;
}

/**
 * Undo a board approval inside its 8-second window: the step reopens and the task is back
 * In review.
 *
 * @param {Object}   store Plan store.
 * @param {Object}   task  The task as it was before the drop.
 * @param {string}   token `undo_token` from the approval.
 * @param {Function} [api] Client from createApi().
 * @return {Promise<Object>} `{task, run}`.
 */
export async function undoApproveByDrop(
	store,
	task,
	token,
	api = apiFromBoot()
) {
	const result = await api( `/tasks/${ task.id }/run/undo-approve`, {
		method: 'POST',
		data: { undo_token: token },
	} );
	settle( store, store.getState().tasks[ task.id ] || task, result?.task );
	return result;
}

/**
 * Re-check the checklist while the writer types (EO-WF-015 AC4: within 2 seconds). The
 * unsaved doc goes to `POST /editor/{post_id}/checklist` with `task_id` 1.5 s after the last
 * change (hooks.md §3.3); a newer change cancels the request in flight. Results land in the
 * shared store, so the strip button and the Checks panel show the same thing.
 */
import { useEffect, useRef } from '@wordpress/element';
import { results } from './model';
import { setChecklist } from './store';

export const RECHECK_DELAY = 1500;

/**
 * `POST /editor/{post_id}/checklist` for a task's unsaved doc.
 *
 * @param {Function}    api    Fetcher (common/api.js).
 * @param {Object}      task   Task (`id`, `post_id`).
 * @param {Object}      doc    Editor doc.
 * @param {AbortSignal} signal Cancels it.
 * @return {Promise<Object[]>} Results.
 */
export function recheck( api, task, doc, signal ) {
	return api( `/editor/${ Number( task.post_id ) || 0 }/checklist`, {
		method: 'POST',
		data: { task_id: task.id, doc },
		signal,
	} ).then( ( body ) => results( body?.rules ) );
}

/**
 * @param {Object}      options
 * @param {Object}      options.task    Task.
 * @param {Function}    options.api     Fetcher.
 * @param {Object|null} options.doc     The editor's current doc (null until it changes).
 * @param {boolean}     options.enabled Whether the task has rules to check.
 * @param {number}      [options.delay] Debounce in ms.
 */
export default function useRecheck( {
	task,
	api,
	doc,
	enabled,
	delay = RECHECK_DELAY,
} ) {
	const controller = useRef( null );
	const taskId = task?.id;

	useEffect( () => {
		if ( ! enabled || ! doc || ! api || ! taskId ) {
			return undefined;
		}
		const timer = setTimeout( () => {
			controller.current?.abort();
			const current = new AbortController();
			controller.current = current;
			setChecklist( taskId, { busy: true } );
			recheck( api, task, doc, current.signal ).then(
				( list ) => {
					if ( controller.current === current ) {
						setChecklist( taskId, { list, busy: false } );
					}
				},
				() => {
					// Keep the last results; the server checks again on approve and publish.
					if ( controller.current === current ) {
						setChecklist( taskId, { busy: false } );
					}
				}
			);
		}, delay );
		return () => clearTimeout( timer );
		// `task` is read for its ID and post ID only.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ doc, enabled, api, taskId, delay ] );

	useEffect( () => () => controller.current?.abort(), [] );
}

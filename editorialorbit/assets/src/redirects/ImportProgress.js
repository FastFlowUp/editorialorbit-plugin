/**
 * A large redirect import's progress (EO-CORE-022, R948): an import of more than a few
 * hundred rows answers `202 {job_id, state, total, done}` and goes on in the background;
 * `GET /redirects/import/{job_id}` is read every 1.5 s until it ends, then the final report
 * (the same shape as a small import's) is handed on.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Banner, ProgressBar } from '@editorialorbit/ui';
import { errorMessage } from '../common/api';

export const POLL_MS = 1500;

/**
 * Failed reads in a row before the screen stops following the import.
 */
const MAX_MISSES = 3;

/**
 * Whether an answer is a background import's progress rather than a report.
 *
 * @param {Object|null} answer Answer of `POST /redirects/import…` or the overview's `import`.
 * @return {boolean} Whether it's queued or running.
 */
export function isRunning( answer ) {
	return (
		!! answer?.job_id &&
		( answer.state === 'queued' || answer.state === 'running' )
	);
}

/**
 * Follow a background import.
 *
 * @param {Function}    api               REST client.
 * @param {Object|null} job               Progress to start from (null: nothing to follow).
 * @param {Object}      handlers
 * @param {Function}    handlers.onDone   Called with the final report.
 * @param {Function}    handlers.onFailed Called with a message (and the report so far).
 * @return {Object|null} The latest progress.
 */
export function useImportProgress( api, job, { onDone, onFailed } ) {
	const [ progress, setProgress ] = useState( job );
	const handlers = useRef( { onDone, onFailed } );
	handlers.current = { onDone, onFailed };
	const jobId = job?.job_id;

	useEffect( () => {
		setProgress( job );
		if ( ! isRunning( job ) ) {
			return undefined;
		}
		let live = true;
		let misses = 0;
		let timer;
		const tick = async () => {
			try {
				const next = await api( `/redirects/import/${ jobId }` );
				if ( ! live ) {
					return;
				}
				misses = 0;
				setProgress( next );
				if ( next.state === 'done' ) {
					handlers.current.onDone( next.report );
					return;
				}
				if ( next.state === 'failed' ) {
					handlers.current.onFailed(
						next.message ||
							__(
								'The import stopped before the end.',
								'editorialorbit'
							),
						next.report
					);
					return;
				}
			} catch ( error ) {
				if ( ! live ) {
					return;
				}
				misses += 1;
				if ( misses >= MAX_MISSES ) {
					handlers.current.onFailed(
						errorMessage(
							error,
							__(
								'Couldn’t check how the import is going.',
								'editorialorbit'
							)
						)
					);
					return;
				}
			}
			timer = setTimeout( tick, POLL_MS );
		};
		timer = setTimeout( tick, POLL_MS );

		return () => {
			live = false;
			clearTimeout( timer );
		};
		// `jobId` stands for `job`: a new answer for the same import doesn't restart it.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ api, jobId ] );

	return progress;
}

/**
 * The bar: "Importing redirects 1,200 of 5,000".
 *
 * @param {Object}  props
 * @param {Object}  props.progress `{total, done}`.
 * @param {boolean} props.stopped  The import stopped before the end.
 */
export function ImportProgressBar( { progress, stopped = false } ) {
	return (
		<ProgressBar
			className="eo-redirects__import-progress"
			label={ __( 'Importing redirects', 'editorialorbit' ) }
			value={ progress?.done || 0 }
			max={ progress?.total || 0 }
			tone={ stopped ? 'error' : 'default' }
			showLabel
		/>
	);
}

/**
 * Above the Redirects table while an import goes on after its dialog was closed, or when
 * the screen opens during one (the overview's `import`).
 *
 * @param {Object}   props
 * @param {Function} props.api      REST client.
 * @param {Object}   props.job      The import's progress.
 * @param {Function} props.onDone   Called with the final report.
 * @param {Function} props.onFailed Called with a message.
 */
export function BackgroundImport( { api, job, onDone, onFailed } ) {
	const progress = useImportProgress( api, job, { onDone, onFailed } );

	return (
		<Banner kind="info">
			<ImportProgressBar progress={ progress } />
		</Banner>
	);
}

/**
 * Schedule, Publish, Unschedule and the publish time for this site (M1-T95, EO-WF-006,
 * ux-guidelines §5.1), shared by the header and the Publish tab, plus the post's address
 * from WordPress's own REST API.
 *
 * Every change is a `PATCH /tasks/{id}`: `planned_at` moves the publish time (a Scheduled
 * post moves with it), `status: scheduled|published` goes through the Approval check on the
 * server, `status: approved` unschedules. A refusal by the check opens the Approval check
 * dialog (SCR-WF-03) instead of a toast. "Publish without approval" (SCR-WF-04, M1-T39) first
 * asks `POST /tasks/{id}/gate/override` for a one-time pass, then publishes or schedules.
 */
import {
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { createApi, errorMessage } from '../../common/api';
import { isFuture, postPermalink, refusalItems } from './model';

/**
 * A client for WordPress's own routes (`wp/v2`) from the page's boot data.
 *
 * @param {Object} boot Boot data (`restRoot`, `restNonce`).
 * @return {Function|null} Client, or null without a REST root.
 */
export function wpClient( boot ) {
	const root = String( boot?.restRoot || '' );
	if ( ! root ) {
		return null;
	}
	return createApi( {
		restRoot: root.replace( /\/?editorialorbit\/v1\/?$/, '' ),
		restNonce: boot.restNonce,
	} );
}

/**
 * The linked post's address, or '' when this user can't read it.
 *
 * Only people who may edit the post ask for `context=edit` (the draft's pretty permalink);
 * others get the public link of a published post and no request at all before then, so
 * opening a task never logs a 403 (R305).
 *
 * @param {Function} wp   Client from wpClient().
 * @param {Object}   task Task (`post_type`, `post_id`, `post_status`, `can.edit_post`).
 * @return {Promise<string>} URL.
 */
export async function fetchPermalink( wp, task ) {
	const canEdit = Boolean( task?.can?.edit_post );
	if ( ! task?.post_id || ( ! canEdit && task.post_status !== 'publish' ) ) {
		return '';
	}
	const bases = { post: 'posts', page: 'pages' };
	let base = bases[ task.post_type ];
	if ( ! base ) {
		const type = await wp( `/wp/v2/types/${ task.post_type }` );
		base = type?.rest_base || task.post_type;
	}
	const post = await wp( `/wp/v2/${ base }/${ task.post_id }`, {
		query: canEdit
			? {
					context: 'edit',
					_fields:
						'link,status,slug,generated_slug,permalink_template',
			  }
			: { _fields: 'link,status' },
	} );
	return postPermalink( post );
}

/**
 * @param {Object}   props
 * @param {Object}   props.task      Task (null while loading).
 * @param {Function} props.api       Client for `editorialorbit/v1`.
 * @param {Object}   props.boot      Boot data.
 * @param {Object}   props.dates     Orbit UI date adapter.
 * @param {Object}   props.toast     `useToast()`.
 * @param {Function} props.fetchTask `( {quiet} ) => Promise`: reload the task with its run.
 * @return {Object} State and actions.
 */
export function usePublish( { task, api, boot, dates, toast, fetchTask } ) {
	const [ busy, setBusy ] = useState( '' );
	const [ check, setCheck ] = useState( null );
	const [ permalink, setPermalink ] = useState( '' );
	const [ overriding, setOverriding ] = useState( false );
	// When the pass this page was given runs out (ms): a failed publish retries without a new one.
	const passUntil = useRef( 0 );
	const wp = useMemo( () => wpClient( boot ), [ boot ] );
	const taskId = task?.id;
	const alive = useRef( true );

	useEffect( () => {
		alive.current = true;
		return () => {
			alive.current = false;
		};
	}, [] );

	// The address changes with the slug and on publishing: reload it when the post does.
	const postKey = task?.post_id
		? `${ task.post_type }:${ task.post_id }:${ task.post_status }:${
				task.updated_at
		  }:${ Boolean( task.can?.edit_post ) }`
		: '';
	useEffect( () => {
		if ( ! postKey || ! wp ) {
			setPermalink( '' );
			return;
		}
		let current = true;
		fetchPermalink( wp, task )
			.then( ( url ) => current && setPermalink( url ) )
			.catch( () => current && setPermalink( '' ) );
		return () => {
			current = false;
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps -- postKey covers the post fields.
	}, [ postKey, wp ] );

	const when = useCallback(
		( iso ) =>
			iso && dates?.format ? dates.format( iso, 'datetime' ) : '',
		[ dates ]
	);

	const patch = useCallback(
		( data ) => api( `/tasks/${ taskId }`, { method: 'PATCH', data } ),
		[ api, taskId ]
	);

	/**
	 * Run one change; a refusal by the Approval check opens the check, others toast.
	 *
	 * @param {string}   key      Busy key.
	 * @param {Function} work     The request.
	 * @param {string}   fallback Sentence when the server gives none.
	 * @return {Promise<boolean>} Whether it worked.
	 */
	const run = useCallback(
		async ( key, work, fallback ) => {
			setBusy( key );
			try {
				await work();
				await fetchTask( { quiet: true } );
				return true;
			} catch ( error ) {
				const items = refusalItems( error, task );
				if ( items ) {
					setCheck( { action: key, items } );
					// The check may have changed (approval reset): show it as it is now.
					fetchTask( { quiet: true } );
				} else {
					toast.show( {
						variant: 'error',
						message: errorMessage( error, fallback ),
					} );
				}
				return false;
			} finally {
				if ( alive.current ) {
					setBusy( '' );
				}
			}
		},
		[ fetchTask, task, toast ]
	);

	const unschedule = useCallback(
		async ( { quiet = false } = {} ) => {
			// Without a run (Workflows off) nothing was approved: back to Draft.
			const steps = Boolean( task?.run );
			const done = await run(
				'unschedule',
				() => patch( { status: steps ? 'approved' : 'draft' } ),
				__( 'Couldn’t unschedule the task.', 'editorialorbit' )
			);
			if ( done && ! quiet ) {
				toast.show( {
					variant: 'success',
					message: steps
						? __(
								'Unscheduled. It stays approved.',
								'editorialorbit'
						  )
						: __( 'Unscheduled', 'editorialorbit' ),
				} );
			}
			return done;
		},
		[ run, patch, toast, task ]
	);

	const schedule = useCallback( async () => {
		const done = await run(
			'schedule',
			() => patch( { status: 'scheduled' } ),
			__( 'Couldn’t schedule the task.', 'editorialorbit' )
		);
		if ( done ) {
			toast.show( {
				message: sprintf(
					/* translators: %s: date and time it publishes. */
					__( 'Scheduled for %s', 'editorialorbit' ),
					when( task?.planned_at )
				),
				onUndo: () => unschedule( { quiet: true } ),
			} );
		}
		return done;
	}, [ run, patch, toast, when, task, unschedule ] );

	const publish = useCallback( async () => {
		const done = await run(
			'publish',
			() => patch( { status: 'published' } ),
			__( 'Couldn’t publish the task.', 'editorialorbit' )
		);
		if ( done ) {
			toast.show( {
				variant: 'success',
				message: __( 'Published on this site', 'editorialorbit' ),
			} );
		}
		return done;
	}, [ run, patch, toast ] );

	const changeTime = useCallback(
		async ( iso ) => {
			const done = await run(
				'time',
				() => patch( { planned_at: iso } ),
				__( 'Couldn’t change the publish time.', 'editorialorbit' )
			);
			if ( done ) {
				toast.show( {
					variant: 'success',
					message: iso
						? sprintf(
								/* translators: %s: date and time. */
								__(
									'Publish time set to %s',
									'editorialorbit'
								),
								when( iso )
						  )
						: __( 'Publish time cleared', 'editorialorbit' ),
				} );
			}
			return done;
		},
		[ run, patch, toast, when ]
	);

	/**
	 * Publish (or, with a future publish time, schedule) without approval. Rejects with the
	 * sentence the dialog shows; the post is unchanged then.
	 *
	 * @param {string} reason Why it can't wait (10–5,000 characters).
	 * @return {Promise<void>} Settles when done.
	 */
	const publishWithoutApproval = useCallback(
		async ( reason ) => {
			const scheduling = isFuture( task?.planned_at );
			setBusy( scheduling ? 'schedule' : 'publish' );
			try {
				if ( passUntil.current <= Date.now() ) {
					const granted = await api(
						`/tasks/${ taskId }/gate/override`,
						{ method: 'POST', data: { reason } }
					);
					passUntil.current =
						Date.parse( granted?.override_expires_at || '' ) || 0;
				}
				await patch( {
					status: scheduling ? 'scheduled' : 'published',
				} );
				passUntil.current = 0;
			} catch ( error ) {
				fetchTask( { quiet: true } );
				const fallback = __(
					'Couldn’t publish. The post is unchanged.',
					'editorialorbit'
				);
				const detail = errorMessage( error, '' );
				throw new Error(
					detail && detail !== fallback
						? `${ fallback } ${ detail }`
						: fallback
				);
			} finally {
				if ( alive.current ) {
					setBusy( '' );
				}
			}
			await fetchTask( { quiet: true } );
			toast.show( {
				variant: 'success',
				message: scheduling
					? sprintf(
							/* translators: %s: date and time it publishes. */
							__(
								'Scheduled without approval for %s',
								'editorialorbit'
							),
							when( task?.planned_at )
					  )
					: __( 'Published without approval', 'editorialorbit' ),
			} );
		},
		[ api, taskId, task, patch, fetchTask, toast, when ]
	);

	return {
		busy,
		permalink,
		check,
		closeCheck: () => setCheck( null ),
		overriding,
		openOverride: () => {
			setCheck( null );
			setOverriding( true );
		},
		closeOverride: () => setOverriding( false ),
		publishWithoutApproval,
		schedule,
		publish,
		unschedule,
		changeTime,
		when,
	};
}

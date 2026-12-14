/**
 * The task page (M1-T70, EO-PLAN-033, task-page.md, SCR-WF-05): one page with everything
 * about a task. Header with one primary action; work tabs Write · Details · Publish (Related
 * and History under More, R48); the right panel Steps · Comments · Files beside them,
 * collapsible and remembered per user (`eorb_task_page_prefs.rail_collapsed`). The open tab
 * and panel section live in the URL (`tab=…&rail=…`), so reloading or sharing it opens the
 * same view. The page loads with one `GET /tasks/{id}?include[]=…` call.
 */
import {
	Suspense,
	lazy,
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	EmptyState,
	IconBack,
	IconComments,
	IconFile,
	IconSteps,
	PageHeader,
	SidePanel,
	Skeleton,
	Tab,
	TabList,
	TabPanel,
	Tabs,
	breakpoints,
	useDateAdapter,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage } from '../common/api';
import { openPreview, sharePreviewLink } from '../common/previews';
import { taskCalls } from './api';
import { Deferred, LoadingBlock } from './Deferred';
import { OverrideDialog, canOverride } from './publish/OverrideDialog';
import { usePublish } from './publish/usePublish';
import { ComingNext } from './Slots';
import { StepsPanel } from './StepsPanel';
import { TaskHeader } from './TaskHeader';
import { approvedMessage, currentReviews, stepAssignee } from './model';
import { MORE_TABS, WORK_TABS, readTaskUrl, taskUrl } from './url';
import { briefsOn } from './brief/model';
import { WriteTab } from './write/WriteTab';
import { useMoveToWordPress } from './write/MoveToWordPress';
import { useSubmitSuggestionsCheck } from './write/Suggestions';
import { useMoreItems } from './more-items';
// The More views' "← Back to task" head (`eo-task-history__head`), shared by History,
// Related and the slot fallback below, so it stays in task.css.
import './history.scss';

/** `TASK_UPDATED_EVENT` of common/stores/plan.js (not imported: it would pull in the store). */
const TASK_UPDATED = 'editorialorbit:task-updated';

// The Comments panel (M1-T38) loads with its CommentThread chunk the first time it opens.
const CommentsPanel = lazy( () =>
	import( '../common/comments/CommentsPanel' ).then( ( module ) => ( {
		default: module.CommentsPanel,
	} ) )
);
// More › Version history (M1-T83, SCR-WF-06) loads with its diff the first time it opens.
// "No post yet" with Create / Link existing post (TC-PLAN-008e), only for tasks without one.
const NoPost = lazy( () =>
	import( /* webpackChunkName: "task-no-post" */ './write/NoPost' )
);
const VersionsView = lazy( () =>
	import( /* webpackChunkName: "task-versions" */ './versions/VersionsView' )
);
// The tabs, views, panels and dialogs not needed on first paint load with their own chunk
// the first time they're shown (design-system.md §5). `featured/store.js` and the other
// shared stores stay in task.js, so every chunk uses the same instance.
const DetailsTab = lazy( () =>
	import(
		/* webpackChunkName: "task-details" */ './details/DetailsTab'
	).then( ( module ) => ( { default: module.DetailsTab } ) )
);
const PublishTab = lazy( () =>
	import(
		/* webpackChunkName: "task-publish" */ './publish/PublishTab'
	).then( ( module ) => ( { default: module.PublishTab } ) )
);
const ApprovalCheckDialog = lazy( () =>
	import(
		/* webpackChunkName: "task-publish" */ './publish/PublishTab'
	).then( ( module ) => ( { default: module.ApprovalCheckDialog } ) )
);
const RelatedView = lazy( () =>
	import( /* webpackChunkName: "task-related" */ './related/RelatedView' )
);
const HistoryView = lazy( () =>
	import( /* webpackChunkName: "task-history" */ './HistoryView' ).then(
		( module ) => ( { default: module.HistoryView } )
	)
);
const FilesPanel = lazy( () =>
	import( /* webpackChunkName: "task-files" */ './files/FilesPanel' )
);
const AskForChangesDialog = lazy( () =>
	import(
		/* webpackChunkName: "task-step-dialogs" */ './StepActionDialogs'
	).then( ( module ) => ( { default: module.AskForChangesDialog } ) )
);
const SkipStepDialog = lazy( () =>
	import(
		/* webpackChunkName: "task-step-dialogs" */ './StepActionDialogs'
	).then( ( module ) => ( { default: module.SkipStepDialog } ) )
);
// The campaign breadcrumb as a picker (EO-PLAN-033) loads the first time it is shown.
const CampaignPicker = lazy( () =>
	import(
		/* webpackChunkName: "task-campaign" */ './campaign/CampaignPicker'
	)
);
const DOCKED_QUERY = `(min-width: ${ breakpoints.xl }px)`;

/**
 * The page's tabs: from the server (`eorb_task_page_tabs`), else the R48 defaults.
 *
 * @param {Array|undefined} fromServer `window.eorbTaskPageTabs`.
 * @return {{key: string, label: string, more: boolean}[]} Tabs.
 */
export function pageTabs( fromServer ) {
	if ( Array.isArray( fromServer ) && fromServer.length ) {
		return fromServer.filter(
			( tab ) => tab && typeof tab.key === 'string' && tab.label
		);
	}
	return [
		{ key: 'write', label: __( 'Write', 'editorialorbit' ), more: false },
		{
			key: 'details',
			label: __( 'Details', 'editorialorbit' ),
			more: false,
		},
		{
			key: 'publish',
			label: __( 'Publish', 'editorialorbit' ),
			more: false,
		},
		{
			key: 'related',
			label: __( 'Related tasks', 'editorialorbit' ),
			more: true,
		},
		{
			key: 'history',
			label: __( 'History', 'editorialorbit' ),
			more: true,
		},
		{
			key: 'versions',
			label: __( 'Version history', 'editorialorbit' ),
			more: true,
		},
	];
}

/**
 * Whether the right panel sits beside the content (≥ 1280px), where its collapsed state is
 * the remembered choice; narrower, it opens over the content and starts closed.
 *
 * @return {boolean} Docked.
 */
function isDocked() {
	return typeof window !== 'undefined' && window.matchMedia
		? window.matchMedia( DOCKED_QUERY ).matches
		: true;
}

/**
 * Whether a failed load means "not found or not yours" (`404 eorb_not_found`; the route
 * answers both the same way so nothing leaks, TC-PLAN-033d).
 *
 * @param {any} error The rejection.
 * @return {boolean} Not found.
 */
export function isNotFound( error ) {
	const status = error?.data?.status;
	return (
		status === 404 ||
		status === 403 ||
		error?.code === 'eorb_not_found' ||
		error?.code === 'rest_forbidden'
	);
}

/**
 * Loading: the header and panel shapes, no spinner (SCR-WF-05 States).
 */
function LoadingPage() {
	return (
		<div className="eo-task-page eo-task-page--loading" aria-busy="true">
			<span className="eo-visually-hidden">
				{ __( 'Loading the task…', 'editorialorbit' ) }
			</span>
			<div className="eo-task-page__skeleton-head">
				<Skeleton width="12%" />
				<Skeleton width="45%" height={ 32 } />
				<Skeleton width="18%" />
			</div>
			<div className="eo-task-page__body">
				<div className="eo-task-page__main eo-task-page__skeleton-main">
					<Skeleton width="28%" height={ 20 } />
					<Skeleton variant="block" width="100%" height={ 440 } />
				</div>
				<div className="eo-task-page__skeleton-rail">
					<Skeleton width="50%" height={ 20 } />
					<Skeleton width="100%" />
					<Skeleton width="80%" />
					<Skeleton width="65%" />
				</div>
			</div>
		</div>
	);
}

/**
 * @param {Object}   props
 * @param {Object}   props.boot   Boot data (`adminUrl`, `task.prefs`, …).
 * @param {Function} props.api    Fetcher from createApi().
 * @param {Array}    [props.tabs] Tabs from `eorb_task_page_tabs`.
 */
export function TaskPageApp( { boot, api, tabs: serverTabs } ) {
	const calls = useMemo( () => taskCalls( api ), [ api ] );
	const toast = useToast();
	const dates = useDateAdapter();
	const tabs = useMemo( () => pageTabs( serverTabs ), [ serverTabs ] );
	const tabKeys = useMemo( () => tabs.map( ( tab ) => tab.key ), [ tabs ] );
	const workTabs = tabs.filter( ( tab ) => ! tab.more );
	const moreTabs = tabs.filter( ( tab ) => tab.more );
	const adminBase = String( boot.adminUrl || '' ).replace( /\/?$/, '/' );

	const [ url, setUrl ] = useState( () =>
		readTaskUrl( window.location.search, tabKeys )
	);
	const [ load, setLoad ] = useState( { status: 'loading', task: null } );
	const [ busy, setBusy ] = useState( '' );
	const [ watchBusy, setWatchBusy ] = useState( false );
	const [ asking, setAsking ] = useState( false );
	const [ skipping, setSkipping ] = useState( false );
	const [ collapsed, setCollapsed ] = useState( () =>
		isDocked() ? Boolean( boot.task?.prefs?.rail_collapsed ) : true
	);
	const recorded = useRef( false );
	const taskId = url.id;
	// EO-WF-026 AC3: "N suggestions are still open" before Submit.
	const suggestionCheck = useSubmitSuggestionsCheck( { api, taskId } );
	const confirmSuggestions = suggestionCheck.confirm;
	const task = load.task;

	const fetchTask = useCallback(
		async ( { quiet = false } = {} ) => {
			if ( ! taskId ) {
				setLoad( { status: 'not-found', task: null } );
				return;
			}
			if ( ! quiet ) {
				setLoad( ( previous ) => ( {
					...previous,
					status: 'loading',
				} ) );
			}
			try {
				const data = await calls.task( taskId );
				setLoad( { status: 'ready', task: data } );
			} catch ( error ) {
				if ( isNotFound( error ) ) {
					setLoad( { status: 'not-found', task: null } );
				} else if ( quiet ) {
					toast.show( {
						variant: 'error',
						message: errorMessage(
							error,
							__( 'Couldn’t refresh the task.', 'editorialorbit' )
						),
					} );
				} else {
					setLoad( { status: 'error', task: null, error } );
				}
			}
		},
		[ calls, taskId, toast ]
	);

	useEffect( () => {
		fetchTask();
	}, [ fetchTask ] );

	// Opening a task counts as viewing it (Home › Recently viewed, EO-PLAN-039).
	useEffect( () => {
		if ( load.status === 'ready' && ! recorded.current ) {
			recorded.current = true;
			calls.recent( taskId ).catch( () => {} );
		}
	}, [ load.status, calls, taskId ] );

	// Back and forward restore the tab and panel.
	useEffect( () => {
		const onPop = () =>
			setUrl( readTaskUrl( window.location.search, tabKeys ) );
		window.addEventListener( 'popstate', onPop );
		return () => window.removeEventListener( 'popstate', onPop );
	}, [ tabKeys ] );

	// Panels that change the task (Start drafting, M1-T49) announce it; reload it quietly.
	useEffect( () => {
		const onUpdated = ( event ) => {
			if ( Number( event?.detail?.task?.id ) === taskId ) {
				fetchTask( { quiet: true } );
			}
		};
		window.addEventListener( TASK_UPDATED, onUpdated );
		return () => window.removeEventListener( TASK_UPDATED, onUpdated );
	}, [ taskId, fetchTask ] );

	// Someone else may have acted on the task meanwhile (approved it from Home, asked for
	// changes): read it again when the Publish tab opens and when the person comes back to
	// the page, so Publish unlocks without a reload (M1 key flow 2, R164, R261).
	const lastRefresh = useRef( Date.now() );
	const previousTab = useRef( url.tab );
	const refreshIfStale = useCallback( () => {
		if ( Date.now() - lastRefresh.current < 2000 ) {
			return;
		}
		lastRefresh.current = Date.now();
		fetchTask( { quiet: true } );
	}, [ fetchTask ] );
	useEffect( () => {
		const opened = url.tab !== previousTab.current && 'publish' === url.tab;
		previousTab.current = url.tab;
		if ( opened ) {
			refreshIfStale();
		}
	}, [ url.tab, refreshIfStale ] );
	useEffect( () => {
		const onVisible = () => {
			if ( 'visible' === document.visibilityState ) {
				refreshIfStale();
			}
		};
		document.addEventListener( 'visibilitychange', onVisible );
		return () =>
			document.removeEventListener( 'visibilitychange', onVisible );
	}, [ refreshIfStale ] );

	// Narrow windows open the panel over the content, closed until asked for.
	useEffect( () => {
		if ( ! window.matchMedia ) {
			return;
		}
		const list = window.matchMedia( DOCKED_QUERY );
		const onChange = () =>
			setCollapsed(
				list.matches
					? Boolean( boot.task?.prefs?.rail_collapsed )
					: true
			);
		list.addEventListener?.( 'change', onChange );
		return () => list.removeEventListener?.( 'change', onChange );
	}, [ boot.task ] );

	const navigate = useCallback( ( next ) => {
		setUrl( ( previous ) => {
			const state = { ...previous, ...next };
			window.history.replaceState(
				null,
				'',
				taskUrl( window.location.href, state )
			);
			return state;
		} );
	}, [] );

	const changeCollapsed = useCallback(
		( next ) => {
			setCollapsed( next );
			if ( isDocked() ) {
				if ( boot.task?.prefs ) {
					boot.task.prefs.rail_collapsed = next;
				}
				calls.savePrefs( { rail_collapsed: next } ).catch( () => {} );
			}
		},
		[ boot, calls ]
	);

	// A comment anchored to text opens its thread in the Comments panel (M1-T81); "Show in
	// text" there goes back to the Write tab.
	const showComments = useCallback( () => {
		navigate( { rail: 'comments' } );
		if ( collapsed ) {
			changeCollapsed( false );
		}
	}, [ navigate, collapsed, changeCollapsed ] );
	const showText = useCallback(
		() => navigate( { tab: 'write' } ),
		[ navigate ]
	);

	const refreshQuietly = useCallback(
		() => fetchTask( { quiet: true } ),
		[ fetchTask ]
	);

	const rename = useCallback(
		async ( title ) => {
			const data = await calls.rename( taskId, title );
			setLoad( ( previous ) => ( {
				...previous,
				task: { ...previous.task, ...data, run: previous.task.run },
			} ) );
			toast.show( {
				variant: 'success',
				message: __( 'Saved', 'editorialorbit' ),
			} );
		},
		[ calls, taskId, toast ]
	);

	const toggleWatch = useCallback( async () => {
		if ( ! task ) {
			return;
		}
		const next = ! task.watching;
		setWatchBusy( true );
		try {
			const result = await calls.watch( taskId, next );
			let watchers = task.watchers;
			try {
				watchers = await calls.watchers( taskId );
			} catch {
				// Keep the old list; the count below is still right.
			}
			setLoad( ( previous ) => ( {
				...previous,
				task: {
					...previous.task,
					watching: Boolean( result?.watching ),
					watcher_count:
						result?.watcher_count ?? previous.task.watcher_count,
					watchers,
				},
			} ) );
			toast.show( {
				variant: 'success',
				message: next
					? __( 'You’re following this task', 'editorialorbit' )
					: __( 'You stopped following this task', 'editorialorbit' ),
			} );
		} catch ( error ) {
			toast.show( {
				variant: 'error',
				message: errorMessage(
					error,
					__( 'Couldn’t change Follow. Try again.', 'editorialorbit' )
				),
			} );
		} finally {
			setWatchBusy( false );
		}
	}, [ calls, task, taskId, toast ] );

	const failed = useCallback(
		( error, fallback ) => {
			const missing = error?.data?.missing;
			const message =
				Array.isArray( missing ) && missing.length
					? sprintf(
							/* translators: %s: list of missing things, e.g. "Featured image, Category". */
							__( 'Fill these in first: %s', 'editorialorbit' ),
							missing
								.map( ( item ) => item.label || item.key )
								.join( ', ' )
					  )
					: errorMessage( error, fallback );
			toast.show( { variant: 'error', message } );
		},
		[ toast ]
	);

	const undoApproval = useCallback(
		async ( token ) => {
			await calls.run( taskId, 'undo-approve', { undo_token: token } );
			await fetchTask( { quiet: true } );
		},
		[ calls, taskId, fetchTask ]
	);

	// `extra.reviewer_key`: the reviewer row acted for (EO-WF-036, M1-T115).
	const runAction = useCallback(
		async ( key, extra = {} ) => {
			const reviewer = extra?.reviewer_key;
			if ( key === 'request_changes' ) {
				setAsking( reviewer ? extra : true );
				return;
			}
			if ( key === 'skip' ) {
				setSkipping( true );
				return;
			}
			setBusy( reviewer ? `${ key }:${ reviewer }` : key );
			try {
				if ( key === 'approve' ) {
					const result = await calls.run(
						taskId,
						'approve',
						reviewer ? { reviewer_key: reviewer } : undefined
					);
					await fetchTask( { quiet: true } );
					// R170: "Approved · scheduled for …" when its publish time schedules it.
					const message = approvedMessage( result, ( iso ) =>
						dates?.format ? dates.format( iso, 'datetime' ) : iso
					);
					if ( result?.undo_token ) {
						toast.show( {
							message,
							onUndo: async () => {
								try {
									await undoApproval( result.undo_token );
								} catch ( error ) {
									failed(
										error,
										__(
											'Couldn’t undo the approval.',
											'editorialorbit'
										)
									);
								}
							},
							onExpire: () => fetchTask( { quiet: true } ),
						} );
					} else {
						toast.show( { variant: 'success', message } );
					}
				} else if ( key === 'undo_approve' ) {
					await undoApproval( task?.run?.undo?.undo_token );
					toast.show( {
						variant: 'success',
						message: __( 'Approval undone', 'editorialorbit' ),
					} );
				} else if ( key === 'submit' ) {
					if ( ! ( await confirmSuggestions() ) ) {
						return;
					}
					await calls.run( taskId, 'submit' );
					await fetchTask( { quiet: true } );
					toast.show( {
						variant: 'success',
						message: __( 'Submitted for review', 'editorialorbit' ),
					} );
				} else if ( key === 'complete' ) {
					await calls.run( taskId, 'complete' );
					await fetchTask( { quiet: true } );
					toast.show( {
						variant: 'success',
						message: __( 'Step completed', 'editorialorbit' ),
					} );
				} else if ( key === 'withdraw' ) {
					await calls.run( taskId, 'withdraw' );
					await fetchTask( { quiet: true } );
					toast.show( {
						variant: 'success',
						message: __(
							'Withdrawn from review',
							'editorialorbit'
						),
					} );
				}
			} catch ( error ) {
				if ( error?.code === 'eorb_reviewer_key_required' ) {
					// Listed for several reviewers: each row has its own Approve.
					navigate( { rail: 'steps' } );
					changeCollapsed( false );
					toast.show( {
						message: __(
							'You review for more than one reviewer here. Approve each one in Steps.',
							'editorialorbit'
						),
					} );
					return;
				}
				failed(
					error,
					__( 'That didn’t work. Try again.', 'editorialorbit' )
				);
			} finally {
				setBusy( '' );
			}
		},
		[
			calls,
			taskId,
			fetchTask,
			toast,
			undoApproval,
			failed,
			task,
			dates,
			confirmSuggestions,
			navigate,
			changeCollapsed,
		]
	);

	// Ask for changes (SCR-WF-14): back to the first step (`request-changes`)
	// or back to the chosen step (`send-back`, EO-WF-011).
	const askForChanges = useCallback(
		async ( comment, toStepId ) => {
			const reviewer = asking?.reviewer_key;
			if ( reviewer || currentReviews( task?.run ) ) {
				// Several reviewers: the row asks, and the whole step goes back (EO-WF-036).
				await calls.run(
					taskId,
					'request-changes',
					reviewer ? { comment, reviewer_key: reviewer } : { comment }
				);
			} else if ( toStepId ) {
				await calls.run( taskId, 'send-back', {
					to_step_id: toStepId,
					comment,
				} );
			} else {
				await calls.run( taskId, 'request-changes', { comment } );
			}
			setAsking( false );
			await fetchTask( { quiet: true } );
			const target = toStepId
				? ( task?.run?.steps || [] ).find(
						( step ) => step.id === toStepId
				  )
				: null;
			const who = target
				? stepAssignee( target )?.name
				: task?.author?.name;
			toast.show( {
				variant: 'success',
				message: who
					? sprintf(
							/* translators: %s: who the task goes back to. */
							__( 'Changes asked of %s', 'editorialorbit' ),
							who
					  )
					: __( 'Sent back', 'editorialorbit' ),
			} );
		},
		[ calls, taskId, fetchTask, task, toast, asking ]
	);

	// Skip step (EO-WF-012).
	const skipStep = useCallback(
		async ( comment ) => {
			await calls.run( taskId, 'skip', comment ? { comment } : {} );
			setSkipping( false );
			await fetchTask( { quiet: true } );
			toast.show( {
				variant: 'success',
				message: __( 'Step skipped', 'editorialorbit' ),
			} );
		},
		[ calls, taskId, fetchTask, toast ]
	);

	// Preview ▾ (SCR-WF-05, SCR-WF-17): open this site's preview copy, or copy a link to it.
	const preview = useCallback(
		async ( share ) => {
			try {
				if ( share ) {
					const result = await sharePreviewLink( api, taskId, dates );
					toast.show( {
						variant: result.copied ? 'success' : 'error',
						message: result.message,
					} );
				} else {
					await openPreview( api, taskId );
				}
			} catch ( error ) {
				toast.show( {
					variant: 'error',
					message: errorMessage(
						error,
						__( 'Couldn’t make the preview.', 'editorialorbit' )
					),
				} );
			}
		},
		[ api, taskId, dates, toast ]
	);

	// Schedule, Publish, Unschedule and the publish time (M1-T95), for the header and the
	// Publish tab.
	const publish = usePublish( {
		task,
		api,
		boot,
		dates,
		toast,
		fetchTask,
	} );

	const copyLink = useCallback( async () => {
		try {
			await window.navigator.clipboard.writeText(
				task?.page_url || window.location.href
			);
			toast.show( {
				variant: 'success',
				message: __( 'Link copied', 'editorialorbit' ),
			} );
		} catch {
			toast.show( {
				variant: 'error',
				message: __( 'Couldn’t copy the link.', 'editorialorbit' ),
			} );
		}
	}, [ task, toast ] );

	// More › Edit in WordPress instead / Edit in EditorialOrbit again (M1-T90, SCR-WF-07).
	const move = useMoveToWordPress( { task, api, toast, fetchTask } );
	// Add-on items such as the Save as template… (more-items.js).
	const extraMore = useMoreItems( task );

	if ( load.status === 'loading' && ! task ) {
		return <LoadingPage />;
	}

	if ( load.status === 'not-found' ) {
		return (
			<div className="eo-task-page eo-task-page--empty">
				<PageHeader
					title={ __( 'Task not found', 'editorialorbit' ) }
				/>
				<EmptyState
					size="page"
					illustration="no-results"
					message={ __(
						'This task doesn’t exist, was archived, or you don’t have access to it.',
						'editorialorbit'
					) }
					action={
						<Button
							variant="primary"
							render={
								// eslint-disable-next-line jsx-a11y/anchor-has-content -- Button supplies the text.
								<a
									href={ `${ adminBase }admin.php?page=eorb-plan` }
								/>
							}
						>
							{ __( 'Go to Plan', 'editorialorbit' ) }
						</Button>
					}
				/>
			</div>
		);
	}

	if ( load.status === 'error' || ! task ) {
		return (
			<div className="eo-task-page eo-task-page--empty">
				<PageHeader title={ __( 'Task', 'editorialorbit' ) } />
				<Banner
					kind="error"
					actions={
						<Button
							size="sm"
							variant="secondary"
							onClick={ () => fetchTask() }
						>
							{ __( 'Try again', 'editorialorbit' ) }
						</Button>
					}
				>
					{ errorMessage(
						load.error,
						__( 'Couldn’t load the task.', 'editorialorbit' )
					) }
				</Banner>
			</div>
		);
	}

	const inMore =
		MORE_TABS.includes( url.tab ) ||
		moreTabs.some( ( tab ) => tab.key === url.tab );
	const workTab = workTabs.some( ( tab ) => tab.key === url.tab )
		? url.tab
		: workTabs[ 0 ]?.key || WORK_TABS[ 0 ];

	// More › Related tasks (M1-T74).
	const relatedView =
		url.tab === 'related' ? (
			<Suspense
				fallback={
					<LoadingBlock
						label={ __(
							'Loading related tasks…',
							'editorialorbit'
						) }
					/>
				}
			>
				<RelatedView
					taskId={ taskId }
					task={ task }
					api={ api }
					onBack={ () => navigate( { tab: workTab } ) }
					onChanged={ () => fetchTask( { quiet: true } ) }
				/>
			</Suspense>
		) : null;

	// More › Version history (M1-T83, M1-T84).
	const versionsView =
		url.tab === 'versions' ? (
			<Suspense
				fallback={
					<LoadingBlock
						label={ __(
							'Loading the versions…',
							'editorialorbit'
						) }
					/>
				}
			>
				<VersionsView
					taskId={ taskId }
					task={ task }
					api={ api }
					boot={ boot }
					onBack={ () => navigate( { tab: workTab } ) }
					onRestored={ () => fetchTask( { quiet: true } ) }
				/>
			</Suspense>
		) : null;

	// Workflows off: no Steps panel (EO-WF-005, TC-WF-005h).
	const withSteps = boot?.task?.workflows !== false;
	const panels = [
		withSteps && {
			id: 'steps',
			label: __( 'Steps', 'editorialorbit' ),
			icon: IconSteps,
			panel: (
				<StepsPanel
					task={ task }
					busy={ busy }
					onAction={ runAction }
					api={ api }
					onChanged={ () => fetchTask( { quiet: true } ) }
				/>
			),
		},
		{
			id: 'comments',
			label: __( 'Comments', 'editorialorbit' ),
			icon: IconComments,
			panel: (
				<Suspense
					fallback={
						<Skeleton
							width="100%"
							height={ 120 }
							aria-label={ __(
								'Loading comments…',
								'editorialorbit'
							) }
						/>
					}
				>
					<CommentsPanel
						taskId={ taskId }
						boot={ boot }
						briefOption={ briefsOn( task ) }
						onShowText={ showText }
					/>
				</Suspense>
			),
		},
		{
			id: 'files',
			label: __( 'Files', 'editorialorbit' ),
			icon: IconFile,
			panel: (
				<Suspense
					fallback={
						<LoadingBlock
							height={ 120 }
							label={ __( 'Loading files…', 'editorialorbit' ) }
						/>
					}
				>
					<FilesPanel
						taskId={ taskId }
						task={ task }
						boot={ boot }
						api={ api }
					/>
				</Suspense>
			),
		},
	].filter( Boolean );

	return (
		<div className="eo-task-page">
			<TaskHeader
				task={ task }
				moreTabs={ moreTabs }
				busy={ busy }
				watchBusy={ watchBusy }
				onAction={ runAction }
				onRename={ rename }
				onWatch={ toggleWatch }
				onOpenTab={ ( key ) => navigate( { tab: key } ) }
				onCopyLink={ copyLink }
				onPreview={ preview }
				publish={ publish }
				moveItems={ [ ...extraMore, ...move.items ] }
				campaignControl={
					// `campaign` is null when the task has none.
					task.can?.edit && task.campaign !== undefined ? (
						<Suspense
							fallback={
								<span className="eo-breadcrumb__text">
									{ task.campaign?.title ||
										__( 'No campaign', 'editorialorbit' ) }
								</span>
							}
						>
							<CampaignPicker
								task={ task }
								api={ api }
								onChanged={ refreshQuietly }
							/>
						</Suspense>
					) : undefined
				}
			/>
			<div
				className="eo-task-page__body"
				data-collapsed={ collapsed || undefined }
			>
				<div className="eo-task-page__main">
					{ inMore ? (
						<div className="eo-task-page__more-view">
							{ relatedView ||
								versionsView ||
								( url.tab === 'history' ? (
									<Suspense
										fallback={
											<LoadingBlock
												label={ __(
													'Loading the history…',
													'editorialorbit'
												) }
											/>
										}
									>
										<HistoryView
											taskId={ taskId }
											calls={ calls }
											onBack={ () =>
												navigate( { tab: workTab } )
											}
										/>
									</Suspense>
								) : (
									<section aria-labelledby="eo-task-more-title">
										<div className="eo-task-history__head">
											<Button
												variant="tertiary"
												size="sm"
												icon={ IconBack }
												onClick={ () =>
													navigate( { tab: workTab } )
												}
											>
												{ __(
													'Back to task',
													'editorialorbit'
												) }
											</Button>
											<h2
												id="eo-task-more-title"
												className="eo-task-page__section-title"
											>
												{ moreTabs.find(
													( tab ) =>
														tab.key === url.tab
												)?.label || '' }
											</h2>
										</div>
										<ComingNext slot={ url.tab } />
									</section>
								) ) }
						</div>
					) : (
						<Tabs
							selectedId={ workTab }
							onSelect={ ( key ) => navigate( { tab: key } ) }
						>
							<TabList
								aria-label={ __(
									'Task sections',
									'editorialorbit'
								) }
								className="eo-task-page__tabs"
							>
								{ workTabs.map( ( tab ) => (
									<Tab key={ tab.key } id={ tab.key }>
										{ tab.label }
									</Tab>
								) ) }
							</TabList>
							{ workTabs.map( ( tab ) => (
								<TabPanel
									key={ tab.key }
									tabId={ tab.key }
									className="eo-task-page__panel"
									keepMounted={ tab.key === 'write' }
								>
									{ tab.key === 'write' && ! task.post_id && (
										<Suspense fallback={ null }>
											<NoPost
												task={ task }
												boot={ boot }
												api={ api }
												onLinked={ ( linked ) => {
													toast.show( {
														message: __(
															'Post linked',
															'editorialorbit'
														),
													} );
													setLoad( ( previous ) => ( {
														...previous,
														task: {
															...previous.task,
															...linked,
														},
													} ) );
													fetchTask( {
														quiet: true,
													} );
												} }
											/>
										</Suspense>
									) }
									{ tab.key === 'write' && (
										<WriteTab
											// Moving the post to WordPress and back, or linking a
											// post (its text arrives, R229), reloads the text.
											key={ `${
												task.detached ? 'wp' : 'eo'
											}-${ task.post_id || 0 }` }
											taskId={ taskId }
											task={ task }
											boot={ boot }
											api={ api }
											onShowComments={ showComments }
											onRename={ rename }
										/>
									) }
									{ tab.key === 'details' && (
										<Suspense
											fallback={
												<LoadingBlock
													label={ __(
														'Loading the details…',
														'editorialorbit'
													) }
												/>
											}
										>
											<DetailsTab
												task={ task }
												boot={ boot }
												api={ api }
												onChanged={ () =>
													fetchTask( { quiet: true } )
												}
											/>
										</Suspense>
									) }
									{ tab.key === 'publish' ? (
										<Suspense
											fallback={
												<LoadingBlock
													label={ __(
														'Loading Publish…',
														'editorialorbit'
													) }
												/>
											}
										>
											<PublishTab
												task={ task }
												boot={ boot }
												api={ api }
												publish={ publish }
												onPreview={ preview }
												onError={ ( message ) =>
													toast.show( {
														variant: 'error',
														message,
													} )
												}
												onChanged={ () =>
													fetchTask( { quiet: true } )
												}
											/>
										</Suspense>
									) : (
										tab.key !== 'write' &&
										tab.key !== 'details' && (
											<ComingNext slot={ tab.key } />
										)
									) }
								</TabPanel>
							) ) }
						</Tabs>
					) }
				</div>
				<SidePanel
					className="eo-task-page__rail"
					label={ __( 'Task panel', 'editorialorbit' ) }
					tabs={ panels }
					selected={
						panels.some( ( item ) => item.id === url.rail )
							? url.rail
							: panels[ 0 ]?.id
					}
					onSelectedChange={ ( rail ) => navigate( { rail } ) }
					collapsed={ collapsed }
					onCollapsedChange={ changeCollapsed }
				/>
			</div>
			<Deferred when={ Boolean( asking ) }>
				<AskForChangesDialog
					open={ Boolean( asking ) }
					onOpenChange={ setAsking }
					reviewer={ asking?.name }
					run={ task?.run }
					onSend={ askForChanges }
				/>
			</Deferred>
			<Deferred when={ skipping }>
				<SkipStepDialog
					open={ skipping }
					onOpenChange={ setSkipping }
					run={ task?.run }
					onSkip={ skipStep }
				/>
			</Deferred>
			<Deferred when={ Boolean( publish.check ) }>
				<ApprovalCheckDialog
					check={ publish.check }
					onClose={ publish.closeCheck }
					onOverride={
						canOverride( task ) ? publish.openOverride : undefined
					}
				/>
			</Deferred>
			<OverrideDialog
				task={ task }
				open={ publish.overriding }
				onOpenChange={ ( open ) => ! open && publish.closeOverride() }
				onConfirm={ publish.publishWithoutApproval }
			/>
			{ move.dialogs }
			{ suggestionCheck.dialog }
		</div>
	);
}

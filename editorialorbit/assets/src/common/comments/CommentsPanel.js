/**
 * The Comments panel of a task (M1-T38, EO-WF-007; SCR-WF-02 "Comments", SCR-WF-05 right
 * panel) or a campaign (M1-T105, EO-PLAN-028; SCR-PLAN-08 right panel).
 *
 *   <CommentsPanel taskId={ 42 } boot={ boot } onCountChange={ setCount } />
 *   <CommentsPanel objectType="campaign" objectId={ 3 } boot={ boot } />
 *
 * A campaign uses `/campaigns/{id}/comments`, mentions people who can view the campaign
 * (`GET /users?can=view_campaign&campaign_id=`) and links to the campaign page.
 *
 * - Reads every page of `GET /tasks/{id}/comments` (threads oldest first, replies one level)
 *   and shows them in the Orbit UI CommentThread `feed` variant, composer at the bottom.
 * - Posts with `POST /tasks/{id}/comments` `{body, parent_id?}`, edits with
 *   `PATCH /comments/{id}` (author, 15 minutes), deletes with `DELETE /comments/{id}`
 *   (author or `eorb_delete_comments`); the ⋯ menu follows each comment's `can`.
 * - @mentions search `GET /users?can=view_task&task_id=` so only people who can view the
 *   task are offered; the server drops and doesn't notify anyone else.
 * - `onCountChange( count )` reports the visible comment count (replies included) after
 *   each load and change, for the panel tab.
 * - `?comment={id}` in the page URL scrolls to and focuses that comment (Copy link).
 * - `tag="brief"` shows only comments about the brief and tags new ones (the Brief panel,
 *   EO-BRF-007); `briefOption` adds an "About the brief" checkbox under the composer that
 *   tags the next comment (replies take their thread's tag on the server).
 *
 * - Comments anchored to text (M1-T81, EO-WF-025; task panel only): each open one is a
 *   thread with its quote, Reply and (with `can.resolve`) Resolve, above the other comments;
 *   "Show in text" selects the passage in the Write tab. When its text was deleted the thread
 *   says "Text removed" over the quote. Open | Resolved switches to the resolved ones, folded,
 *   with Reopen. The panel and the editor share anchors.js: open anchors are highlighted in the
 *   text, a comment anchored in the editor shows up here, and clicking a highlight rings its
 *   thread.
 *
 * CommentThread comes from the lazy `@editorialorbit/ui/comments` chunk (R101), loaded with
 * `lazy()` so tests of this file can stand it in.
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
import {
	Banner,
	Button,
	Checkbox,
	SegmentedControl,
	useToast,
} from '@editorialorbit/ui';
import { __, _x, sprintf } from '@wordpress/i18n';
import { createApi, errorMessage } from '../api';
import { anchorStore, openAnchorsOf } from './anchors';
import {
	COMMENTS_PER_PAGE,
	MAX_PAGES,
	MENTION_MIN_SEARCH,
	addComment,
	commentLink,
	countComments,
	mentionOptions,
	removeComment,
	replaceComment,
	withEditWindow,
} from './comments-state';

const CommentThread = lazy( () =>
	import( /* webpackChunkName: "comments-thread" */ './CommentThreadChunk' )
);

/** How often the edit windows are re-checked. */
const TICK_MS = 30 * 1000;

/**
 * The comment ID asked for in the page URL (`&comment=`), or null.
 *
 * @return {string|null} ID.
 */
function linkedCommentId() {
	try {
		return (
			new URLSearchParams( window.location.search ).get( 'comment' ) ||
			null
		);
	} catch {
		return null;
	}
}

/**
 * Scrolls to and focuses a linked comment once the thread has rendered it.
 *
 * @param {Object}      props
 * @param {string|null} props.id Comment ID.
 * @return {null} Nothing.
 */
function FocusLinkedComment( { id } ) {
	const done = useRef( false );
	useEffect( () => {
		if ( ! id || done.current ) {
			return;
		}
		const node = document.querySelector(
			`[data-comment-id="${ String( id ).replace( /[^\w-]/g, '' ) }"]`
		);
		if ( node ) {
			done.current = true;
			node.scrollIntoView?.( { block: 'center' } );
			if ( ! node.hasAttribute( 'tabindex' ) ) {
				node.setAttribute( 'tabindex', '-1' );
			}
			node.focus?.( { preventScroll: true } );
		}
	} );
	return null;
}

/**
 * The store state of a task's anchors, or null off tasks.
 *
 * @param {Object|null} store anchorStore() or null.
 * @return {Object|null} `{present, open, active}`.
 */
function useAnchorState( store ) {
	const [ state, setState ] = useState( () => store?.getState() ?? null );
	useEffect( () => {
		if ( ! store ) {
			return;
		}
		setState( store.getState() );
		return store.subscribe( ( next ) => setState( next ) );
	}, [ store ] );
	return state;
}

/**
 * One comment anchored to text: "Show in text" (or "Text removed"), then the thread.
 *
 * @param {Object}   props
 * @param {Object}   props.thread      The top-level comment with `anchor` and `replies`.
 * @param {boolean}  props.orphan      Its text was deleted.
 * @param {boolean}  props.active      Focused from the editor.
 * @param {Function} props.onShow      Select the passage in the text.
 * @param {Function} props.onResolve   Resolve (undefined without `can.resolve`).
 * @param {Object}   props.threadProps Shared CommentThread props.
 * @return {Element} The thread.
 */
function AnchoredThread( {
	thread,
	orphan,
	active,
	onShow,
	onResolve,
	threadProps,
} ) {
	const markId = thread.anchor.mark_id;
	return (
		<div
			className={ `eo-comments-panel__anchored${
				orphan ? ' eo-comments-panel__anchored--orphan' : ''
			}` }
			data-mark-id={ markId }
		>
			<div className="eo-comments-panel__anchor-head">
				{ orphan ? (
					<span className="eo-comments-panel__orphan">
						{ __( 'Text removed', 'editorialorbit' ) }
					</span>
				) : (
					<Button variant="link" size="sm" onClick={ onShow }>
						{ __( 'Show in text', 'editorialorbit' ) }
					</Button>
				) }
			</div>
			<CommentThread
				{ ...threadProps }
				variant="thread"
				comments={ [ thread ] }
				quote={ thread.anchor.quote }
				active={ active }
				onSubmit={ ( body, mentions ) =>
					threadProps.onSubmit( body, mentions, thread.id )
				}
				onResolve={ onResolve }
			/>
		</div>
	);
}

/**
 * @param {Object}   props
 * @param {number}   [props.taskId]        Task (same as `objectId` with `objectType` task).
 * @param {string}   [props.objectType]    `task` (default) or `campaign`.
 * @param {number}   [props.objectId]      Task or campaign ID.
 * @param {Object}   [props.boot]          Screen boot data (`restRoot`, `restNonce`, `adminUrl`).
 * @param {Function} [props.onCountChange] Called with the visible comment count.
 * @param {Function} [props.fetcher]       apiFetch stand-in (tests).
 * @param {string}   [props.tag]           Only comments with this tag (`brief`), and tag new ones.
 * @param {boolean}  [props.briefOption]   Offer "About the brief" (Briefs module on).
 * @param {Function} [props.onShowText]    Open the Write tab ("Show in text").
 * @return {Element} The panel.
 */
export function CommentsPanel( {
	taskId,
	objectType = 'task',
	objectId,
	boot,
	onCountChange,
	fetcher,
	tag = '',
	briefOption = false,
	onShowText,
} ) {
	const api = useMemo(
		() => ( fetcher ? createApi( boot, fetcher ) : createApi( boot ) ),
		[ boot, fetcher ]
	);
	const toast = useToast();
	const [ threads, setThreads ] = useState( [] );
	const [ status, setStatus ] = useState( 'loading' );
	const [ error, setError ] = useState( null );
	const [ now, setNow ] = useState( () => Date.now() );
	const [ attempt, setAttempt ] = useState( 0 );
	const [ aboutBrief, setAboutBrief ] = useState( false );
	const linked = useMemo( linkedCommentId, [] );
	const isCampaign = objectType === 'campaign';
	const id = objectId ?? taskId;
	const path = `/${ isCampaign ? 'campaigns' : 'tasks' }/${ id }/comments`;
	// Anchored comments live on the task panel that lists everything (not the brief's).
	const anchors = useMemo(
		() => ( ! isCampaign && ! tag && id ? anchorStore( id ) : null ),
		[ isCampaign, tag, id ]
	);
	const anchorState = useAnchorState( anchors );
	const [ view, setView ] = useState( 'open' );
	const rootRef = useRef( null );

	// Load every page of threads.
	useEffect( () => {
		const controller = new AbortController();
		setStatus( 'loading' );
		setError( null );
		( async () => {
			try {
				let all = [];
				for ( let page = 1; page <= MAX_PAGES; page++ ) {
					const result = await api.list( path, {
						query: {
							page,
							per_page: COMMENTS_PER_PAGE,
							tag: tag || undefined,
						},
						signal: controller.signal,
					} );
					all = all.concat( result.data );
					if ( page >= result.totalPages ) {
						break;
					}
				}
				if ( ! controller.signal.aborted ) {
					setThreads( all );
					setStatus( 'ready' );
				}
			} catch ( caught ) {
				if ( ! controller.signal.aborted ) {
					setError(
						errorMessage(
							caught,
							__( 'Couldn’t load comments.', 'editorialorbit' )
						)
					);
					setStatus( 'error' );
				}
			}
		} )();
		return () => controller.abort();
	}, [ api, path, attempt, tag ] );

	// Close edit windows as time passes.
	useEffect( () => {
		const timer = setInterval( () => setNow( Date.now() ), TICK_MS );
		return () => clearInterval( timer );
	}, [] );

	const count = countComments( threads );
	const report = useRef( onCountChange );
	report.current = onCountChange;
	useEffect( () => {
		if ( status === 'ready' ) {
			report.current?.( count );
		}
	}, [ count, status ] );

	const shown = useMemo(
		() => withEditWindow( threads, now ),
		[ threads, now ]
	);

	// Tell the editor which anchors are open (highlighted).
	useEffect( () => {
		if ( anchors && status === 'ready' ) {
			anchors.setOpen( openAnchorsOf( threads ) );
		}
	}, [ anchors, threads, status ] );

	// A comment anchored in the editor shows up here; a focused anchor rings its thread.
	useEffect( () => {
		if ( ! anchors ) {
			return;
		}
		const scrollTo = ( markId ) => {
			window.requestAnimationFrame?.( () => {
				const node = rootRef.current?.querySelector(
					`[data-mark-id="${ String( markId ).replace(
						/[^\w-]/g,
						''
					) }"]`
				);
				node?.scrollIntoView?.( { block: 'nearest' } );
			} );
		};
		return anchors.subscribe( ( state, event ) => {
			if ( event.type === 'added' && event.comment ) {
				setThreads( ( current ) =>
					current.some( ( item ) => item.id === event.comment.id )
						? current
						: addComment( current, event.comment )
				);
				setView( 'open' );
				scrollTo( event.markId );
			} else if ( event.type === 'focus' && event.from === 'editor' ) {
				setView( 'open' );
				scrollTo( event.markId );
			}
		} );
	}, [ anchors ] );

	const fail = useCallback(
		( caught, fallback ) => {
			toast.show( {
				variant: 'error',
				message: errorMessage( caught, fallback ),
			} );
		},
		[ toast ]
	);

	const onSubmit = useCallback(
		async ( body, mentions, parentId ) => {
			try {
				const data = parentId
					? { body, parent_id: parentId }
					: { body };
				const sendTag =
					tag || ( aboutBrief && ! parentId ? 'brief' : '' );
				if ( sendTag ) {
					data.tag = sendTag;
				}
				const saved = await api( path, { method: 'POST', data } );
				setThreads( ( current ) => addComment( current, saved ) );
				if ( ! parentId ) {
					setAboutBrief( false );
				}
				// Said aloud too (principles §4.1.3 status messages, TC-WF-007).
				toast.show( {
					variant: 'success',
					message: parentId
						? __( 'Reply added', 'editorialorbit' )
						: __( 'Comment added', 'editorialorbit' ),
				} );
			} catch ( caught ) {
				fail(
					caught,
					__( 'Couldn’t send your comment.', 'editorialorbit' )
				);
				// CommentThread keeps the text and shows "Couldn't send".
				throw caught;
			}
		},
		[ api, path, fail, tag, aboutBrief, toast ]
	);

	const onEdit = useCallback(
		async ( comment, body ) => {
			try {
				const saved = await api( `/comments/${ comment.id }`, {
					method: 'PATCH',
					data: { body },
				} );
				setThreads( ( current ) => replaceComment( current, saved ) );
			} catch ( caught ) {
				fail(
					caught,
					__( 'Couldn’t save your comment.', 'editorialorbit' )
				);
				throw caught;
			}
		},
		[ api, fail ]
	);

	const onDelete = useCallback(
		async ( comment ) => {
			try {
				await api( `/comments/${ comment.id }`, { method: 'DELETE' } );
				setThreads( ( current ) =>
					removeComment( current, comment.id )
				);
				toast.show( {
					variant: 'success',
					message: __( 'Comment deleted.', 'editorialorbit' ),
				} );
			} catch ( caught ) {
				fail(
					caught,
					__( 'Couldn’t delete the comment.', 'editorialorbit' )
				);
			}
		},
		[ api, fail, toast ]
	);

	const changeResolved = useCallback(
		async ( thread, resolve ) => {
			try {
				const saved = await api(
					`/comments/${ thread.id }/${
						resolve ? 'resolve' : 'reopen'
					}`,
					{ method: 'POST' }
				);
				setThreads( ( current ) =>
					current.map( ( item ) =>
						item.id === thread.id
							? {
									...item,
									resolved_at: saved.resolved_at,
									resolved_by: saved.resolved_by,
							  }
							: item
					)
				);
				toast.show( {
					variant: 'success',
					message: resolve
						? __(
								'Resolved. It’s listed under Resolved.',
								'editorialorbit'
						  )
						: __(
								'Reopened. It’s highlighted in the text again.',
								'editorialorbit'
						  ),
				} );
			} catch ( caught ) {
				fail(
					caught,
					resolve
						? __(
								'Couldn’t resolve the comment.',
								'editorialorbit'
						  )
						: __( 'Couldn’t reopen the comment.', 'editorialorbit' )
				);
			}
		},
		[ api, fail, toast ]
	);

	const showInText = useCallback(
		( markId ) => {
			onShowText?.();
			anchors?.focus( markId, 'panel' );
		},
		[ anchors, onShowText ]
	);

	const onCopyLink = useCallback(
		async ( comment ) => {
			const url = commentLink(
				id,
				comment.id,
				boot?.adminUrl || `${ window.location.origin }/wp-admin/`,
				objectType
			);
			try {
				await window.navigator.clipboard.writeText( url );
				toast.show( {
					variant: 'success',
					message: __( 'Link copied.', 'editorialorbit' ),
				} );
			} catch {
				toast.show( {
					variant: 'error',
					message: __( 'Couldn’t copy the link.', 'editorialorbit' ),
				} );
			}
		},
		[ id, objectType, boot, toast ]
	);

	const mentionSource = useCallback(
		async ( query, signal ) => {
			const search = String( query || '' ).trim();
			if ( search.length < MENTION_MIN_SEARCH ) {
				return [];
			}
			const people = await api( '/users', {
				query: isCampaign
					? {
							search,
							can: 'view_campaign',
							campaign_id: id,
							per_page: 20,
					  }
					: { search, can: 'view_task', task_id: id, per_page: 20 },
				signal,
			} );
			return mentionOptions( people );
		},
		[ api, id, isCampaign ]
	);

	if ( status === 'error' ) {
		return (
			<div className="eo-comments-panel">
				<Banner
					kind="error"
					actions={
						<Button
							variant="secondary"
							size="sm"
							onClick={ () => setAttempt( ( n ) => n + 1 ) }
						>
							{ __( 'Try again', 'editorialorbit' ) }
						</Button>
					}
				>
					{ error }
				</Banner>
			</div>
		);
	}

	const threadProps = {
		onSubmit,
		onEdit,
		onDelete,
		onCopyLink,
		mentionSource,
		maxLength: 5000,
	};
	const ready = status === 'ready';
	const anchored = anchors ? shown.filter( ( item ) => item.anchor ) : [];
	const openAnchored = anchored.filter( ( item ) => ! item.resolved_at );
	const resolvedAnchored = anchored.filter( ( item ) => item.resolved_at );
	const plain = anchors ? shown.filter( ( item ) => ! item.anchor ) : shown;
	const present = anchorState?.present ?? null;
	const showResolved = view === 'resolved' && anchored.length > 0;

	const thread = (
		<CommentThread
			variant="feed"
			comments={ ready ? plain : [] }
			busy={ status === 'loading' }
			{ ...threadProps }
		/>
	);

	const anchoredList = ready && anchored.length > 0 && (
		<>
			<SegmentedControl
				className="eo-comments-panel__filter"
				size="sm"
				label={ __( 'Comments on the text', 'editorialorbit' ) }
				value={ showResolved ? 'resolved' : 'open' }
				onChange={ setView }
				options={ [
					{
						value: 'open',
						label: sprintf(
							/* translators: %d: number of open comments on the text. */
							_x( 'Open %d', 'comments', 'editorialorbit' ),
							openAnchored.length
						),
					},
					{
						value: 'resolved',
						label: sprintf(
							/* translators: %d: number of resolved comments. */
							_x( 'Resolved %d', 'comments', 'editorialorbit' ),
							resolvedAnchored.length
						),
					},
				] }
			/>
			{ showResolved ? (
				<div className="eo-comments-panel__resolved">
					{ resolvedAnchored.length === 0 && (
						<p className="eo-comments-panel__none">
							{ __( 'Nothing resolved yet.', 'editorialorbit' ) }
						</p>
					) }
					{ resolvedAnchored.map( ( item ) => (
						<div
							key={ item.id }
							className="eo-comments-panel__anchored"
							data-mark-id={ item.anchor.mark_id }
						>
							<CommentThread
								{ ...threadProps }
								variant="resolved"
								comments={ [ item ] }
								quote={ item.anchor.quote }
								resolvedBy={ item.resolved_by?.name }
								onReopen={
									item.can?.resolve
										? () => changeResolved( item, false )
										: undefined
								}
							/>
						</div>
					) ) }
				</div>
			) : (
				openAnchored.map( ( item ) => (
					<AnchoredThread
						key={ item.id }
						thread={ item }
						orphan={
							present !== null &&
							! present.has( item.anchor.mark_id )
						}
						active={ anchorState?.active === item.anchor.mark_id }
						onShow={ () => showInText( item.anchor.mark_id ) }
						onResolve={
							item.can?.resolve
								? () => changeResolved( item, true )
								: undefined
						}
						threadProps={ threadProps }
					/>
				) )
			) }
		</>
	);

	return (
		<div className="eo-comments-panel" ref={ rootRef }>
			<Suspense
				fallback={
					<p className="eo-comments-panel__loading">
						{ __( 'Loading comments…', 'editorialorbit' ) }
					</p>
				}
			>
				{ anchoredList }
				{ ! showResolved && thread }
				{ briefOption && ! tag && ready && ! showResolved && (
					<Checkbox
						className="eo-comments-panel__about"
						label={ __( 'About the brief', 'editorialorbit' ) }
						checked={ aboutBrief }
						onChange={ setAboutBrief }
					/>
				) }
				{ status === 'ready' && <FocusLinkedComment id={ linked } /> }
			</Suspense>
		</div>
	);
}

export default CommentsPanel;

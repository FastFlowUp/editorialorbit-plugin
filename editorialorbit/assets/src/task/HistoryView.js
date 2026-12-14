/**
 * More › History (SCR-WF-12, EO-CORE-008): everything that happened to the task, grouped by
 * day, newest first, with who did it, what, and when (relative, exact time on hover). The
 * next 20 load when the end of the list scrolls into view (or with "Show older").
 *
 * A campaign's History (SCR-PLAN-08, EO-PLAN-028) is the same view with
 * `objectType="campaign"`; `describe( entry )` may return `{label, detail}` to word entries
 * the generic labels don't say enough about.
 */
import { humanTimeDiff } from '@wordpress/date';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	Avatar,
	Banner,
	Button,
	EmptyState,
	IconBack,
	List,
	ListGroup,
	ListItem,
	Skeleton,
	useDateAdapter,
} from '@editorialorbit/ui';
import { errorMessage } from '../common/api';
import './history.scss';

/**
 * Entries grouped by their day in the site time zone, newest day first.
 *
 * @param {Object[]} entries Activity entries, newest first.
 * @param {Object}   dates   Orbit UI date adapter.
 * @return {{day: string, entries: Object[]}[]} Groups.
 */
export function groupByDay( entries, dates ) {
	const groups = [];
	for ( const entry of entries ) {
		const day = dates.toLocalDate( entry.created_at );
		const last = groups[ groups.length - 1 ];
		if ( last && last.day === day ) {
			last.entries.push( entry );
		} else {
			groups.push( { day, entries: [ entry ] } );
		}
	}
	return groups;
}

/**
 * "Today", "Yesterday" or the date.
 *
 * @param {string} day   `YYYY-MM-DD`.
 * @param {Object} dates Orbit UI date adapter.
 * @return {string} Heading.
 */
export function dayHeading( day, dates ) {
	const today = dates.today();
	const yesterday = new Date( `${ today }T12:00:00Z` );
	yesterday.setUTCDate( yesterday.getUTCDate() - 1 );
	if ( day === today ) {
		return __( 'Today', 'editorialorbit' );
	}
	if ( day === yesterday.toISOString().slice( 0, 10 ) ) {
		return __( 'Yesterday', 'editorialorbit' );
	}
	return dates.format( `${ day }T12:00:00Z` );
}

/**
 * The detail line of an entry, when the label alone isn't enough ("In review").
 *
 * @param {Object} entry Activity entry.
 * @return {string} Text, or ''.
 */
export function entryDetail( entry ) {
	const meta = entry?.meta || {};
	const after = entry?.after || {};
	if ( meta.status_label ) {
		return meta.status_label;
	}
	// The override reason is part of the record (EO-WF-019 AC3).
	if (
		entry?.action === 'gate.overridden' &&
		typeof meta.reason === 'string' &&
		meta.reason
	) {
		return meta.reason;
	}
	if ( typeof after.title === 'string' && after.title ) {
		return after.title;
	}
	if ( typeof after.step === 'string' && after.step ) {
		return after.step;
	}
	return '';
}

/**
 * Whether an entry shows in History. The `gate.passed` entry that follows "Published without
 * approval" (`meta.override`) is left out: the override entry already says it (EO-WF-019).
 *
 * @param {Object} entry Activity entry.
 * @return {boolean} Shown.
 */
export function isShownEntry( entry ) {
	return ! ( entry?.action === 'gate.passed' && entry?.meta?.override );
}

/**
 * The words that name the object.
 *
 * @param {string} objectType `task` or `campaign`.
 * @return {Object} Words.
 */
function wordsFor( objectType ) {
	if ( objectType === 'campaign' ) {
		return {
			back: __( 'Back to campaign', 'editorialorbit' ),
			list: __( 'Campaign history', 'editorialorbit' ),
			forbidden: __(
				'You can’t see this campaign’s history.',
				'editorialorbit'
			),
		};
	}
	return {
		back: __( 'Back to task', 'editorialorbit' ),
		list: __( 'Task history', 'editorialorbit' ),
		forbidden: __(
			'You can’t see this task’s history. People who can edit the task can.',
			'editorialorbit'
		),
	};
}

/**
 * @param {Object}   props
 * @param {number}   [props.taskId]     Task ID (same as `objectId` for a task).
 * @param {string}   [props.objectType] `task` (default) or `campaign`.
 * @param {number}   [props.objectId]   Task or campaign ID.
 * @param {Object}   props.calls        `{history( id, page )}`, e.g. taskCalls().
 * @param {Function} props.onBack       Back to the page's tabs.
 * @param {Function} [props.describe]   `( entry ) => {label?, detail?}|null`.
 */
export function HistoryView( {
	taskId,
	objectType = 'task',
	objectId,
	calls,
	onBack,
	describe,
} ) {
	const id = objectId ?? taskId;
	const words = wordsFor( objectType );
	const dates = useDateAdapter();
	const [ state, setState ] = useState( {
		status: 'loading',
		entries: [],
		page: 0,
		totalPages: 1,
		error: null,
	} );
	const loading = useRef( false );
	const sentinel = useRef( null );

	const loadPage = useCallback(
		async ( page ) => {
			if ( loading.current ) {
				return;
			}
			loading.current = true;
			setState( ( previous ) => ( {
				...previous,
				status: page === 1 ? 'loading' : 'more',
				error: null,
			} ) );
			try {
				const result = await calls.history( id, page );
				const shown = result.data.filter( isShownEntry );
				setState( ( previous ) => {
					const seen = new Set(
						previous.entries.map( ( entry ) => entry.id )
					);
					const fresh = shown.filter(
						( entry ) => ! seen.has( entry.id )
					);
					return {
						status: 'ready',
						entries:
							page === 1
								? shown
								: [ ...previous.entries, ...fresh ],
						page,
						totalPages: result.totalPages,
						error: null,
					};
				} );
			} catch ( error ) {
				setState( ( previous ) => ( {
					...previous,
					status: 'error',
					error,
				} ) );
			} finally {
				loading.current = false;
			}
		},
		[ calls, id ]
	);

	useEffect( () => {
		loadPage( 1 );
	}, [ loadPage ] );

	const hasMore = state.page < state.totalPages;

	// The next 20 load when the end of the list comes into view (EO-CORE-008).
	useEffect( () => {
		const node = sentinel.current;
		if (
			! node ||
			! hasMore ||
			state.status !== 'ready' ||
			typeof window.IntersectionObserver === 'undefined'
		) {
			return;
		}
		const observer = new window.IntersectionObserver( ( [ entry ] ) => {
			if ( entry.isIntersecting ) {
				loadPage( state.page + 1 );
			}
		} );
		observer.observe( node );
		return () => observer.disconnect();
	}, [ hasMore, state.status, state.page, loadPage ] );

	const forbidden =
		state.error?.data?.status === 403 ||
		state.error?.code === 'rest_forbidden';
	const now = new Date();

	return (
		<section className="eo-task-history" aria-labelledby="eo-task-history">
			<div className="eo-task-history__head">
				<Button
					variant="tertiary"
					size="sm"
					icon={ IconBack }
					onClick={ onBack }
				>
					{ words.back }
				</Button>
				<h2
					id="eo-task-history"
					className="eo-task-page__section-title"
				>
					{ __( 'History', 'editorialorbit' ) }
				</h2>
			</div>

			{ state.status === 'loading' && (
				<div className="eo-task-history__surface" aria-busy="true">
					{ [ 0, 1, 2, 3 ].map( ( row ) => (
						<div className="eo-task-history__skeleton" key={ row }>
							<Skeleton variant="circle" width={ 24 } />
							<Skeleton width={ `${ 70 - row * 10 }%` } />
						</div>
					) ) }
				</div>
			) }

			{ state.status === 'error' &&
				! state.entries.length &&
				( forbidden ? (
					<EmptyState size="inline" message={ words.forbidden } />
				) : (
					<Banner
						kind="error"
						actions={
							<Button
								size="sm"
								variant="secondary"
								onClick={ () => loadPage( 1 ) }
							>
								{ __( 'Try again', 'editorialorbit' ) }
							</Button>
						}
					>
						{ errorMessage(
							state.error,
							__( 'Couldn’t load the history.', 'editorialorbit' )
						) }
					</Banner>
				) ) }

			{ state.entries.length > 0 && (
				<div className="eo-task-history__surface">
					<List variant="flush" label={ words.list }>
						{ groupByDay( state.entries, dates ).map( ( group ) => (
							<ListGroup
								key={ group.day }
								label={ dayHeading( group.day, dates ) }
							>
								{ group.entries.map( ( entry ) => {
									const actor =
										entry.actor?.name ||
										entry.actor?.label ||
										__( 'System', 'editorialorbit' );
									const custom = describe?.( entry ) || {};
									const label = custom.label || entry.label;
									const detail =
										custom.detail ?? entryDetail( entry );
									return (
										<ListItem
											key={ entry.id }
											leading={
												<Avatar
													name={ actor }
													id={ entry.actor?.id }
													src={ entry.actor?.avatar }
													size="sm"
													decorative
												/>
											}
											title={ `${ actor } · ${ label }` }
											secondary={ detail || undefined }
											trailing={
												<time
													className="eo-task-history__time"
													dateTime={
														entry.created_at
													}
													title={ dates.format(
														entry.created_at,
														'datetime'
													) }
												>
													{ humanTimeDiff(
														entry.created_at,
														now
													) }
												</time>
											}
										/>
									);
								} ) }
							</ListGroup>
						) ) }
					</List>
				</div>
			) }

			{ state.status === 'ready' && ! state.entries.length && (
				<EmptyState
					size="inline"
					message={ __(
						'Nothing has happened yet.',
						'editorialorbit'
					) }
				/>
			) }

			{ hasMore && state.entries.length > 0 && (
				<div ref={ sentinel } className="eo-task-history__more">
					<Button
						variant="secondary"
						size="sm"
						loading={ state.status === 'more' }
						onClick={ () => loadPage( state.page + 1 ) }
					>
						{ __( 'Show older', 'editorialorbit' ) }
					</Button>
				</div>
			) }
		</section>
	);
}

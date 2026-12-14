/**
 * More › Version history (SCR-WF-06, EO-WF-027, M1-T83/T84): the content's versions grouped
 * by day, newest first, with the current text on top. Picking a version shows it against
 * the one it is compared with (the current text unless changed in Compare), inline or side
 * by side, with its author, time and the step it was kept at. Restore (edit rights only)
 * asks first, then makes that version the content as a new version; the server keeps the
 * text before it as a version too and the approval reset rule applies (R18, R105, R106).
 *
 * URL: `tab=versions&versions=<selected>..<compared>`, e.g. `versions=3..current`.
 */
import {
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Avatar,
	Badge,
	Banner,
	Button,
	Dialog,
	EmptyState,
	IconBack,
	List,
	ListGroup,
	ListItem,
	Select,
	Skeleton,
	useDateAdapter,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage } from '../../common/api';
import { diffDocs } from '../../editor/versions/diff';
import { dayHeading, groupByDay } from '../HistoryView';
import { versionCalls } from './api';
import { DiffView } from './DiffView';
import {
	CURRENT,
	initialSelection,
	keyName,
	parseVersionsParam,
	pick,
	restoredMessage,
	sides,
	versionNote,
	versionsParam,
	versionsUrl,
} from './model';
import './versions.scss';

/**
 * Whether a failed call means "you can't see this".
 *
 * @param {any} error Rejection.
 * @return {boolean} Forbidden.
 */
function isForbidden( error ) {
	return (
		error?.data?.status === 403 ||
		error?.data?.status === 401 ||
		error?.code === 'rest_forbidden'
	);
}

/**
 * @param {Object}   props
 * @param {number}   props.taskId       Task ID.
 * @param {Object}   props.task         The task (`GET /tasks/{id}`, with its run).
 * @param {Function} props.api          Fetcher from createApi().
 * @param {Object}   props.boot         Boot data (`user.id`).
 * @param {Function} props.onBack       Back to the task's tabs.
 * @param {Function} [props.onRestored] After a restore (the task's step may have changed).
 */
export default function VersionsView( {
	taskId,
	task,
	api,
	boot,
	onBack,
	onRestored,
} ) {
	const calls = useMemo( () => versionCalls( api ), [ api ] );
	const dates = useDateAdapter();
	const toast = useToast();
	const userId = boot?.user?.id ?? boot?.userId ?? 0;

	const [ state, setState ] = useState( {
		status: 'loading',
		versions: [],
		page: 0,
		totalPages: 1,
		current: null,
		error: null,
	} );
	const [ selection, setSelection ] = useState( null );
	const [ docs, setDocs ] = useState( {} );
	const [ mode, setMode ] = useState( 'inline' );
	const [ confirming, setConfirming ] = useState( false );
	const requested = useRef( new Set() );
	const wanted = useRef(
		parseVersionsParam(
			new URLSearchParams( window.location.search ).get( 'versions' )
		)
	);

	const load = useCallback(
		async ( page = 1 ) => {
			setState( ( previous ) => ( {
				...previous,
				status: page === 1 ? 'loading' : 'more',
				error: null,
			} ) );
			try {
				const [ list, current ] = await Promise.all( [
					calls.list( taskId, page ),
					page === 1 ? calls.current( taskId ) : null,
				] );
				setState( ( previous ) => {
					const versions =
						page === 1
							? list.data
							: [
									...previous.versions,
									...list.data.filter(
										( item ) =>
											! previous.versions.some(
												( known ) =>
													known.version ===
													item.version
											)
									),
							  ];
					return {
						status: 'ready',
						versions,
						page,
						totalPages: list.totalPages,
						current: current || previous.current,
						error: null,
					};
				} );
				if ( page === 1 ) {
					requested.current.delete( CURRENT );
					setDocs( ( previous ) => {
						const next = { ...previous };
						delete next[ CURRENT ];
						return next;
					} );
					setSelection(
						( previous ) =>
							previous ||
							initialSelection( wanted.current, list.data )
					);
				}
			} catch ( error ) {
				setState( ( previous ) => ( {
					...previous,
					status: 'error',
					error,
				} ) );
			}
		},
		[ calls, taskId ]
	);

	useEffect( () => {
		load( 1 );
	}, [ load ] );

	const { versions, current } = state;

	// Keep the URL on the comparison shown, so it can be shared.
	useEffect( () => {
		if ( selection ) {
			window.history.replaceState(
				null,
				'',
				versionsUrl(
					window.location.href,
					versionsParam( selection.selected, selection.against )
				)
			);
		}
	}, [ selection ] );

	// Fetch the docs of both sides once.
	const { older, newer } = selection
		? sides( selection.selected, selection.against )
		: {};
	useEffect( () => {
		for ( const key of [ older, newer ] ) {
			if ( key === undefined || requested.current.has( key ) ) {
				continue;
			}
			if ( key === CURRENT ) {
				if ( current ) {
					requested.current.add( key );
					setDocs( ( previous ) => ( {
						...previous,
						[ key ]: {
							status: 'ready',
							doc: current.doc,
							title: current.title,
						},
					} ) );
				}
				continue;
			}
			requested.current.add( key );
			setDocs( ( previous ) => ( {
				...previous,
				[ key ]: { status: 'loading' },
			} ) );
			calls
				.get( taskId, key )
				.then( ( data ) =>
					setDocs( ( previous ) => ( {
						...previous,
						[ key ]: {
							status: 'ready',
							doc: data.doc,
							title: data.title,
						},
					} ) )
				)
				.catch( ( error ) => {
					requested.current.delete( key );
					setDocs( ( previous ) => ( {
						...previous,
						[ key ]: { status: 'error', error },
					} ) );
				} );
		}
	}, [ older, newer, current, calls, taskId ] );

	const olderDoc = docs[ older ];
	const newerDoc = docs[ newer ];
	const diff = useMemo( () => {
		if ( olderDoc?.status !== 'ready' || newerDoc?.status !== 'ready' ) {
			return null;
		}
		const titled = Boolean( olderDoc.title && newerDoc.title );
		return diffDocs(
			olderDoc.doc,
			newerDoc.doc,
			titled ? { before: olderDoc.title, after: newerDoc.title } : {}
		);
	}, [ olderDoc, newerDoc ] );

	const retryDocs = () => {
		setDocs( ( previous ) => {
			const next = { ...previous };
			for ( const key of [ older, newer ] ) {
				if ( next[ key ]?.status === 'error' ) {
					delete next[ key ];
				}
			}
			return next;
		} );
	};

	const choose = ( key ) =>
		setSelection( ( previous ) => pick( previous, key, versions ) );

	const find = ( key ) =>
		versions.find( ( version ) => version.version === key );
	const selectedVersion =
		selection && selection.selected !== CURRENT
			? find( selection.selected )
			: null;
	const canRestore = Boolean(
		current?.can_edit && ! current?.detached && selectedVersion
	);
	const editingOther =
		current?.editing?.user &&
		Number( current.editing.user.id ) !== Number( userId )
			? current.editing.user
			: null;

	const restore = async () => {
		const number = selectedVersion.version;
		try {
			const result = await calls.restore( taskId, number );
			setConfirming( false );
			toast.show( {
				variant: 'success',
				message: restoredMessage( result ),
			} );
			// Show what the restore changed: the text kept before it, against the restored.
			const keptAs = Number( result?.kept_as ) || 0;
			setSelection(
				keptAs > 1 ? { selected: keptAs, against: keptAs - 1 } : null
			);
			wanted.current = {};
			await load( 1 );
			onRestored?.( result );
		} catch ( error ) {
			setConfirming( false );
			toast.show( {
				variant: 'error',
				message: errorMessage(
					error,
					__( 'Couldn’t restore this version.', 'editorialorbit' )
				),
			} );
		}
	};

	// The rows: the current text, then the versions, grouped by day.
	const rows = useMemo( () => {
		const list = versions.map( ( version ) => ( {
			key: version.version,
			created_at: version.created_at,
			version,
		} ) );
		if ( current ) {
			list.unshift( {
				key: CURRENT,
				created_at: current.updated_at || new Date().toISOString(),
				version: null,
			} );
		}
		return list;
	}, [ versions, current ] );

	const rowHref = ( key ) =>
		versionsUrl(
			window.location.href,
			versionsParam(
				key,
				selection && key !== selection.against
					? selection.against
					: CURRENT
			)
		);

	const header = (
		<div className="eo-versions__head">
			<Button
				variant="tertiary"
				size="sm"
				icon={ IconBack }
				onClick={ onBack }
			>
				{ __( 'Back to task', 'editorialorbit' ) }
			</Button>
			<h2 id="eo-versions-title" className="eo-task-page__section-title">
				{ __( 'Version history', 'editorialorbit' ) }
			</h2>
			{ task?.title && (
				<span className="eo-versions__task">{ task.title }</span>
			) }
			<span className="eo-versions__grow" />
			{ selection && rows.length > 1 && (
				<Select
					variant="compact"
					size="sm"
					inlineLabel={ __( 'Compare with', 'editorialorbit' ) }
					value={ String( selection.against ) }
					onChange={ ( value ) =>
						setSelection( ( previous ) => ( {
							...previous,
							against:
								value === CURRENT ? CURRENT : Number( value ),
						} ) )
					}
					options={ rows
						.filter( ( row ) => row.key !== selection.selected )
						.map( ( row ) => ( {
							value: String( row.key ),
							label: keyName( row.key ),
						} ) ) }
				/>
			) }
			{ canRestore && (
				<Button
					variant="primary"
					onClick={ () => setConfirming( true ) }
				>
					{ sprintf(
						/* translators: %s: version name, e.g. "v13". */
						__( 'Restore %s', 'editorialorbit' ),
						keyName( selectedVersion.version )
					) }
				</Button>
			) }
		</div>
	);

	if ( state.status === 'loading' && ! versions.length ) {
		return (
			<section
				className="eo-versions"
				aria-labelledby="eo-versions-title"
			>
				{ header }
				<div className="eo-versions__body" aria-busy="true">
					<div className="eo-versions__list">
						{ [ 0, 1, 2 ].map( ( row ) => (
							<div className="eo-versions__skeleton" key={ row }>
								<Skeleton variant="circle" width={ 24 } />
								<Skeleton width={ `${ 70 - row * 10 }%` } />
							</div>
						) ) }
					</div>
					<div className="eo-versions__diff">
						<Skeleton width="40%" />
						<Skeleton width="100%" height={ 240 } />
					</div>
				</div>
			</section>
		);
	}

	if ( state.status === 'error' && ! versions.length ) {
		return (
			<section
				className="eo-versions"
				aria-labelledby="eo-versions-title"
			>
				{ header }
				{ isForbidden( state.error ) ? (
					<EmptyState
						size="inline"
						message={ __(
							'You can’t see this task’s versions.',
							'editorialorbit'
						) }
					/>
				) : (
					<Banner
						kind="error"
						actions={
							<Button
								size="sm"
								variant="secondary"
								onClick={ () => load( 1 ) }
							>
								{ __( 'Try again', 'editorialorbit' ) }
							</Button>
						}
					>
						{ errorMessage(
							state.error,
							__(
								'Couldn’t load the versions.',
								'editorialorbit'
							)
						) }
					</Banner>
				) }
			</section>
		);
	}

	if ( ! versions.length ) {
		return (
			<section
				className="eo-versions"
				aria-labelledby="eo-versions-title"
			>
				{ header }
				<EmptyState
					size="inline"
					message={ __(
						'No earlier versions yet.',
						'editorialorbit'
					) }
				/>
			</section>
		);
	}

	const selectedRow = rows.find( ( row ) => row.key === selection?.selected );
	const docError = [ olderDoc, newerDoc ].find(
		( item ) => item?.status === 'error'
	);

	return (
		<section className="eo-versions" aria-labelledby="eo-versions-title">
			{ header }
			<div className="eo-versions__body">
				<div className="eo-versions__list">
					{ groupByDay( rows, dates ).map( ( group ) => (
						<ListGroup
							key={ group.day }
							label={ dayHeading( group.day, dates ) }
							headingLevel={ 3 }
						>
							<List variant="selectable">
								{ group.entries.map( ( row ) => {
									const author = row.version?.author;
									const note = row.version
										? versionNote( row.version, task?.run )
										: '';
									const compared =
										row.key === selection?.against;
									return (
										<ListItem
											key={ row.key }
											href={ rowHref( row.key ) }
											current={
												row.key === selection?.selected
											}
											className={
												compared
													? 'eo-versions__row--compared'
													: undefined
											}
											onClick={ ( event ) => {
												if (
													event.metaKey ||
													event.ctrlKey ||
													event.shiftKey
												) {
													return;
												}
												event.preventDefault();
												choose( row.key );
											} }
											leading={
												author ? (
													<Avatar
														name={ author.name }
														id={ author.id }
														src={ author.avatar }
														size="sm"
														decorative
													/>
												) : undefined
											}
											title={ keyName( row.key ) }
											meta={
												<>
													{ row.key === CURRENT && (
														<Badge
															tone="accent"
															size="sm"
														>
															{ __(
																'Current',
																'editorialorbit'
															) }
														</Badge>
													) }
													{ compared && (
														<Badge
															tone="neutral"
															size="sm"
														>
															{ __(
																'Compared',
																'editorialorbit'
															) }
														</Badge>
													) }
												</>
											}
											secondary={
												[ author?.name, note ]
													.filter( Boolean )
													.join( ' · ' ) || undefined
											}
											trailing={
												<time
													className="eo-versions__time"
													dateTime={ row.created_at }
													title={ dates.format(
														row.created_at,
														'datetime'
													) }
												>
													{ dates.format(
														row.created_at,
														'time'
													) }
												</time>
											}
										/>
									);
								} ) }
							</List>
						</ListGroup>
					) ) }
					{ state.page < state.totalPages && (
						<div className="eo-versions__more">
							<Button
								variant="secondary"
								size="sm"
								loading={ state.status === 'more' }
								onClick={ () => load( state.page + 1 ) }
							>
								{ __( 'Show older', 'editorialorbit' ) }
							</Button>
						</div>
					) }
				</div>

				<div className="eo-versions__diff">
					{ selectedRow && (
						<div className="eo-versions__about">
							<p className="eo-versions__about-title">
								{ selectedRow.version
									? sprintf(
											/* translators: 1: version name, 2: author, 3: date and time. */
											__(
												'%1$s · %2$s · %3$s',
												'editorialorbit'
											),
											keyName( selectedRow.key ),
											selectedRow.version.author?.name ||
												__(
													'Someone',
													'editorialorbit'
												),
											dates.format(
												selectedRow.created_at,
												'datetime'
											)
									  )
									: sprintf(
											/* translators: %s: date and time. */
											__(
												'Current text · last saved %s',
												'editorialorbit'
											),
											dates.format(
												selectedRow.created_at,
												'datetime'
											)
									  ) }
							</p>
							{ selectedRow.version &&
								versionNote(
									selectedRow.version,
									task?.run
								) && (
									<p className="eo-versions__about-note">
										{ sprintf(
											/* translators: %s: step event and step, e.g. "Approved · Review". */
											__(
												'Kept at: %s',
												'editorialorbit'
											),
											versionNote(
												selectedRow.version,
												task?.run
											)
										) }
									</p>
								) }
							<p className="eo-versions__about-note">
								{ sprintf(
									/* translators: 1: older version name, 2: newer version name. */
									__(
										'Changes from %1$s to %2$s',
										'editorialorbit'
									),
									keyName( older ),
									keyName( newer )
								) }
							</p>
						</div>
					) }
					{ docError && (
						<Banner
							kind="error"
							actions={
								<Button
									size="sm"
									variant="secondary"
									onClick={ retryDocs }
								>
									{ __( 'Try again', 'editorialorbit' ) }
								</Button>
							}
						>
							{ errorMessage(
								docError.error,
								__(
									'Couldn’t load this version.',
									'editorialorbit'
								)
							) }
						</Banner>
					) }
					{ ! docError && ! diff && (
						<div
							className="eo-versions__diff-loading"
							aria-busy="true"
						>
							<span className="eo-visually-hidden">
								{ __(
									'Loading the changes…',
									'editorialorbit'
								) }
							</span>
							<Skeleton width="100%" />
							<Skeleton width="90%" />
							<Skeleton width="95%" />
							<Skeleton width="60%" />
						</div>
					) }
					{ diff && (
						<DiffView
							diff={ diff }
							mode={ mode }
							onModeChange={ setMode }
							olderName={ keyName( older ) }
							newerName={ keyName( newer ) }
						/>
					) }
				</div>
			</div>

			{ selectedVersion && (
				<Dialog
					open={ confirming }
					onOpenChange={ setConfirming }
					title={ sprintf(
						/* translators: %s: version name, e.g. "v13". */
						__( 'Restore %s?', 'editorialorbit' ),
						keyName( selectedVersion.version )
					) }
					description={ __(
						'The text and title become what they were in this version, saved as a new version. The current text is kept as a version first, so nothing is lost.',
						'editorialorbit'
					) }
					primaryAction={ {
						label: sprintf(
							/* translators: %s: version name, e.g. "v13". */
							__( 'Restore %s', 'editorialorbit' ),
							keyName( selectedVersion.version )
						),
						onAction: restore,
					} }
				>
					<p className="eo-versions__dialog-note">
						{ __(
							'If this task was approved, it needs approval again.',
							'editorialorbit'
						) }
					</p>
					{ editingOther && (
						<Banner kind="warning">
							{ sprintf(
								/* translators: %s: person editing now. */
								__(
									'%s is editing now. What they haven’t saved yet will clash with the restored text, and they’ll be asked which to keep.',
									'editorialorbit'
								),
								editingOther.name
							) }
						</Banner>
					) }
				</Dialog>
			) }
		</section>
	);
}

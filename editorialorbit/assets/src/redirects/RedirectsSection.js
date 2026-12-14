/**
 * Settings › Publishing › Redirects (SCR-SET-19; EO-CORE-022, M9-T04).
 *
 * One table of redirects, newest first, 50 a page: where from, where to, the type, hits and
 * an on/off switch, with a ⋯ menu to edit or delete. Filters (status, type, who added it)
 * and the search live in the URL. Selecting rows offers Turn on, Turn off and Delete. Above
 * the table: a notice for other redirect plugins (with their import) and one for redirects
 * whose post isn't published any more. Under it: the settings.
 */
import {
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { dateI18n } from '@wordpress/date';
import {
	Badge,
	Banner,
	Button,
	Dialog,
	EmptyState,
	IconButton,
	IconMore,
	IconPlus,
	IconRedirect,
	IconTile,
	Menu,
	SkeletonRows,
	Toggle,
	Tooltip,
	useToast,
} from '@editorialorbit/ui';
import { DataTable } from '@editorialorbit/ui/table';
import { FilterBar } from '@editorialorbit/ui/filters';
import { apiFromBoot, errorMessage } from '../common/api';
import RedirectDialog from './RedirectDialog';
import ImportDialog from './ImportDialog';
import { BackgroundImport, isRunning } from './ImportProgress';
import SettingsCard from './SettingsCard';
import {
	PER_PAGE,
	download,
	isFiltered,
	listQuery,
	originLabel,
	reportSummary,
	stateFromSearch,
	targetText,
	typeLabel,
	urlWithState,
} from './utils';

/**
 * The where-to cell.
 *
 * @param {Object} props
 * @param {Object} props.redirect Redirect.
 */
function TargetCell( { redirect } ) {
	const text = targetText( redirect );
	const target = redirect.target || {};
	return (
		<span className="eo-redirects__target">
			{ target.url && Number( redirect.status_code ) !== 410 ? (
				<a href={ target.url } target="_blank" rel="noreferrer">
					{ text }
				</a>
			) : (
				<span>{ text }</span>
			) }
			{ redirect.target_missing && (
				<Badge variant="result" tone="warn" size="sm">
					{ __( 'Target not found', 'editorialorbit' ) }
				</Badge>
			) }
		</span>
	);
}

/**
 * The section.
 */
export default function RedirectsSection() {
	const api = useMemo( () => apiFromBoot(), [] );
	const toast = useToast();
	const initial = useMemo(
		() => stateFromSearch( window.location.search ),
		[]
	);
	const [ filters, setFilters ] = useState( initial.filters );
	const [ search, setSearch ] = useState( initial.search );
	const [ page, setPage ] = useState( 1 );
	const [ sorting, setSorting ] = useState( [] );
	const [ rows, setRows ] = useState( [] );
	const [ total, setTotal ] = useState( 0 );
	const [ status, setStatus ] = useState( 'loading' );
	const [ error, setError ] = useState( '' );
	const [ overview, setOverview ] = useState( null );
	const [ selection, setSelection ] = useState( {} );
	const [ editing, setEditing ] = useState( null );
	const [ importing, setImporting ] = useState( null );
	const [ background, setBackground ] = useState( null );
	const [ deleting, setDeleting ] = useState( null );
	const [ exporting, setExporting ] = useState( false );
	const alive = useRef( true );
	const request = useRef( 0 );

	useEffect( () => () => ( alive.current = false ), [] );

	const loadOverview = useCallback( async () => {
		try {
			const next = await api( '/redirects/overview' );
			if ( alive.current ) {
				setOverview( next );
				// An import that goes on in the background shows its progress here.
				setBackground(
					( current ) =>
						current ||
						( isRunning( next?.import ) ? next.import : null )
				);
			}
		} catch {
			// The table shows its own error; the notices just stay away.
		}
	}, [ api ] );

	const load = useCallback( async () => {
		const id = ++request.current;
		setStatus( ( current ) =>
			current === 'ready' ? 'busy' : 'loading'
		);
		try {
			const { data, total: count } = await api.list( '/redirects', {
				query: listQuery( filters, search, page, sorting[ 0 ] ),
			} );
			if ( ! alive.current || id !== request.current ) {
				return;
			}
			setRows( data );
			setTotal( count );
			setStatus( 'ready' );
		} catch ( failure ) {
			if ( alive.current && id === request.current ) {
				setError(
					errorMessage(
						failure,
						__( 'Couldn’t load the redirects.', 'editorialorbit' )
					)
				);
				setStatus( 'error' );
			}
		}
	}, [ api, filters, search, page, sorting ] );

	const refresh = useCallback( () => {
		load();
		loadOverview();
	}, [ load, loadOverview ] );

	useEffect( () => {
		loadOverview();
	}, [ loadOverview ] );

	useEffect( () => {
		const timer = window.setTimeout( load, search ? 250 : 0 );
		return () => window.clearTimeout( timer );
	}, [ load, search ] );

	useEffect( () => {
		const next = urlWithState( window.location.href, filters, search );
		if ( next !== window.location.href ) {
			window.history.replaceState( window.history.state, '', next );
		}
	}, [ filters, search ] );

	const changeFilters = ( next ) => {
		setFilters( next || {} );
		setPage( 1 );
		setSelection( {} );
	};
	const changeSearch = ( next ) => {
		setSearch( next );
		setPage( 1 );
		setSelection( {} );
	};
	const clear = () => {
		changeFilters( {} );
		changeSearch( '' );
	};

	const selectedIds = Object.keys( selection )
		.filter( ( key ) => selection[ key ] )
		.map( Number );

	const bulk = useCallback(
		async ( action, ids, { undo = true } = {} ) => {
			try {
				const result = await api( '/redirects/bulk', {
					method: 'POST',
					data: { ids, action },
				} );
				setSelection( {} );
				refresh();
				const count = result.changed;
				let message;
				if ( action === 'delete' ) {
					message = sprintf(
						/* translators: %d: redirects deleted. */
						_n(
							'%d redirect deleted',
							'%d redirects deleted',
							count,
							'editorialorbit'
						),
						count
					);
				} else if ( action === 'enable' ) {
					message = sprintf(
						/* translators: %d: redirects turned on. */
						_n(
							'%d redirect on',
							'%d redirects on',
							count,
							'editorialorbit'
						),
						count
					);
				} else {
					message = sprintf(
						/* translators: %d: redirects turned off. */
						_n(
							'%d redirect off',
							'%d redirects off',
							count,
							'editorialorbit'
						),
						count
					);
				}
				toast.show( {
					variant: action === 'delete' || ! undo ? 'success' : 'undo',
					message,
					action:
						action !== 'delete' && undo
							? {
									label: __( 'Undo', 'editorialorbit' ),
									onAction: () =>
										bulk(
											action === 'enable'
												? 'disable'
												: 'enable',
											ids,
											{ undo: false }
										),
							  }
							: undefined,
				} );
			} catch ( failure ) {
				toast.show( {
					variant: 'error',
					message: errorMessage( failure ),
				} );
			}
		},
		[ api, refresh, toast ]
	);

	const exportCsv = async () => {
		setExporting( true );
		try {
			const result = await api( '/redirects/export' );
			download( result.file_name, result.csv );
		} catch ( failure ) {
			toast.show( {
				variant: 'error',
				message: errorMessage(
					failure,
					__( 'Couldn’t make the CSV.', 'editorialorbit' )
				),
			} );
		} finally {
			setExporting( false );
		}
	};

	const defs = useMemo(
		() => [
			{
				id: 'status',
				label: __( 'Status', 'editorialorbit' ),
				type: 'single',
				options: [
					{ value: 'enabled', label: __( 'On', 'editorialorbit' ) },
					{ value: 'disabled', label: __( 'Off', 'editorialorbit' ) },
					{
						value: 'attention',
						label: __( 'Target not found', 'editorialorbit' ),
					},
				],
			},
			{
				id: 'type',
				label: __( 'Type', 'editorialorbit' ),
				type: 'single',
				options: [ '301', '302', '307', '410' ].map( ( value ) => ( {
					value,
					label: typeLabel( value ),
				} ) ),
			},
			{
				id: 'origin',
				label: __( 'Added', 'editorialorbit' ),
				type: 'single',
				options: [
					{
						value: 'auto',
						label: __(
							'When an address changed',
							'editorialorbit'
						),
					},
					{
						value: 'manual',
						label: __( 'By hand or imported', 'editorialorbit' ),
					},
				],
			},
		],
		[]
	);

	const columns = useMemo(
		() => [
			{
				id: 'source',
				accessorKey: 'source',
				header: __( 'From', 'editorialorbit' ),
				minWidth: 180,
				wrap: true,
				cell: ( { row } ) => (
					<span className="eo-redirects__from">
						<button
							type="button"
							className="eo-redirects__source"
							onClick={ () => setEditing( row.original ) }
						>
							{ row.original.source }
						</button>
						<span className="eo-redirects__origin">
							{ originLabel( row.original.origin ) }
							{ row.original.note
								? ` · ${ row.original.note }`
								: '' }
						</span>
					</span>
				),
			},
			{
				id: 'target',
				header: __( 'To', 'editorialorbit' ),
				enableSorting: false,
				minWidth: 180,
				wrap: true,
				cell: ( { row } ) => <TargetCell redirect={ row.original } />,
			},
			{
				id: 'type',
				header: __( 'Type', 'editorialorbit' ),
				enableSorting: false,
				hideBelow: 640,
				cell: ( { row } ) => (
					<Tooltip content={ typeLabel( row.original.status_code ) }>
						<Badge size="sm">
							{ String( row.original.status_code ) }
						</Badge>
					</Tooltip>
				),
			},
			{
				id: 'hits',
				accessorKey: 'hits',
				header: __( 'Hits', 'editorialorbit' ),
				align: 'end',
				hideBelow: 560,
				cell: ( { row } ) => (
					<span
						title={
							row.original.last_hit_at
								? sprintf(
										/* translators: %s: date and time. */
										__( 'Last used %s', 'editorialorbit' ),
										dateI18n(
											'j F Y, H:i',
											row.original.last_hit_at
										)
								  )
								: __( 'Not used yet', 'editorialorbit' )
						}
					>
						{ Number( row.original.hits ).toLocaleString() }
					</span>
				),
			},
			{
				id: 'enabled',
				header: __( 'On', 'editorialorbit' ),
				enableSorting: false,
				cell: ( { row } ) => (
					<Toggle
						size="sm"
						checked={ row.original.enabled }
						label={
							<span className="eo-visually-hidden">
								{ sprintf(
									/* translators: %s: source address. */
									__(
										'Use the redirect from %s',
										'editorialorbit'
									),
									row.original.source
								) }
							</span>
						}
						className="eo-redirects__toggle"
						onChange={ () =>
							bulk( row.original.enabled ? 'disable' : 'enable', [
								row.original.id,
							] )
						}
					/>
				),
			},
			{
				id: 'actions',
				header: () => (
					<span className="eo-visually-hidden">
						{ __( 'Actions', 'editorialorbit' ) }
					</span>
				),
				enableSorting: false,
				cell: ( { row } ) => (
					<Menu
						placement="bottom-end"
						trigger={
							<IconButton
								icon={ IconMore }
								size="sm"
								label={ sprintf(
									/* translators: %s: source address. */
									__(
										'More actions for %s',
										'editorialorbit'
									),
									row.original.source
								) }
							/>
						}
						items={ [
							{
								label: __( 'Edit', 'editorialorbit' ),
								onSelect: () => setEditing( row.original ),
							},
							{
								label: __( 'Delete', 'editorialorbit' ),
								tone: 'danger',
								onSelect: () =>
									setDeleting( [ row.original.id ] ),
							},
						] }
					/>
				),
			},
		],
		[ bulk ]
	);

	const others = ( overview?.other_plugins || [] ).filter(
		( plugin ) => plugin.active || plugin.count > 0
	);
	const attention = overview?.counts?.attention || 0;
	const filtered = isFiltered( filters, search );
	// No redirect at all: no search, filters or download to offer yet.
	const nothingYet = status === 'ready' && ! rows.length && ! filtered;
	const first = total ? ( page - 1 ) * PER_PAGE + 1 : 0;
	const last = Math.min( total, page * PER_PAGE );

	let body;
	if ( status === 'loading' ) {
		body = (
			<SkeletonRows
				rows={ 5 }
				rowHeight={ 56 }
				label={ __( 'Loading redirects', 'editorialorbit' ) }
			/>
		);
	} else if ( status === 'error' ) {
		body = (
			<Banner
				kind="error"
				actions={
					<Button variant="secondary" onClick={ load }>
						{ __( 'Try again', 'editorialorbit' ) }
					</Button>
				}
			>
				{ error }
			</Banner>
		);
	} else if ( nothingYet ) {
		// The first-run state: what will appear here, with the page's one
		// primary action beside it (the bar above keeps Import).
		body = (
			<div className="eo-redirects__empty">
				<IconTile icon={ IconRedirect } tint="lime" size="lg" />
				<div className="eo-redirects__empty-text">
					<h3 className="eo-redirects__empty-title">
						{ __( 'No redirects yet', 'editorialorbit' ) }
					</h3>
					<p>
						{ __(
							'When a published post’s address changes, its old address redirects here by itself. Add one by hand for anything else.',
							'editorialorbit'
						) }
					</p>
				</div>
				<Button
					variant="primary"
					icon={ IconPlus }
					onClick={ () => setEditing( {} ) }
				>
					{ __( 'Add redirect', 'editorialorbit' ) }
				</Button>
			</div>
		);
	} else {
		body = (
			<>
				<DataTable
					className="eo-redirects__table"
					caption={ __( 'Redirects', 'editorialorbit' ) }
					columns={ columns }
					data={ rows }
					getRowId={ ( row ) => String( row.id ) }
					sorting={ sorting }
					onSortingChange={ ( next ) => {
						setSorting( next );
						setPage( 1 );
					} }
					selection={ selection }
					onSelectionChange={ setSelection }
					busy={ status === 'busy' }
					virtualize={ false }
					empty={
						<EmptyState
							size="inline"
							kind="filtered"
							message={ __(
								'No redirects match these filters.',
								'editorialorbit'
							) }
							onClearFilters={ clear }
						/>
					}
					bulkActions={
						<>
							<Button
								variant="secondary"
								size="sm"
								onClick={ () => bulk( 'enable', selectedIds ) }
							>
								{ __( 'Turn on', 'editorialorbit' ) }
							</Button>
							<Button
								variant="secondary"
								size="sm"
								onClick={ () => bulk( 'disable', selectedIds ) }
							>
								{ __( 'Turn off', 'editorialorbit' ) }
							</Button>
							<Button
								variant="secondary"
								size="sm"
								onClick={ () => setDeleting( selectedIds ) }
							>
								{ __( 'Delete', 'editorialorbit' ) }
							</Button>
						</>
					}
				/>
				{ total > PER_PAGE && (
					<div className="eo-redirects__footer">
						<span aria-live="polite">
							{ sprintf(
								/* translators: 1: first row, 2: last row, 3: all rows. */
								__(
									'Showing %1$d–%2$d of %3$d',
									'editorialorbit'
								),
								first,
								last,
								total
							) }
						</span>
						<Button
							variant="secondary"
							size="sm"
							disabled={ page <= 1 }
							onClick={ () => setPage( page - 1 ) }
						>
							{ __( 'Previous', 'editorialorbit' ) }
						</Button>
						<Button
							variant="secondary"
							size="sm"
							disabled={ last >= total }
							onClick={ () => setPage( page + 1 ) }
						>
							{ __( 'Next', 'editorialorbit' ) }
						</Button>
					</div>
				) }
			</>
		);
	}

	const importEnded = () => {
		setBackground( null );
		refresh();
	};

	return (
		<div className="eo-redirects">
			{ background && ! importing && (
				<BackgroundImport
					key={ background.job_id }
					api={ api }
					job={ background }
					onDone={ ( report ) => {
						importEnded();
						toast.show( {
							variant: 'success',
							message: reportSummary( report ),
						} );
					} }
					onFailed={ ( message ) => {
						importEnded();
						toast.show( { variant: 'error', message } );
					} }
				/>
			) }
			{ others.map( ( plugin ) => (
				<Banner
					key={ plugin.key }
					kind="info"
					title={ sprintf(
						/* translators: %s: plugin name. */
						__( '%s also has redirects', 'editorialorbit' ),
						plugin.name
					) }
					actions={
						plugin.importable ? (
							<Button
								variant="secondary"
								size="sm"
								onClick={ () => setImporting( plugin.key ) }
							>
								{ sprintf(
									/* translators: %d: redirects in the other plugin. */
									_n(
										'Import %d redirect',
										'Import %d redirects',
										plugin.count,
										'editorialorbit'
									),
									plugin.count
								) }
							</Button>
						) : undefined
					}
				>
					{ plugin.active
						? __(
								'Its redirects can run before these. Keep each address in one list so they don’t disagree.',
								'editorialorbit'
						  )
						: __(
								'The plugin is off, but its redirects are still saved. Import them to keep them working.',
								'editorialorbit'
						  ) }
				</Banner>
			) ) }
			{ attention > 0 && filters.status !== 'attention' && (
				<Banner
					kind="warning"
					actions={
						<Button
							variant="secondary"
							size="sm"
							onClick={ () =>
								changeFilters( { status: 'attention' } )
							}
						>
							{ __( 'Show them', 'editorialorbit' ) }
						</Button>
					}
				>
					{ sprintf(
						/* translators: %d: redirects whose post isn't published. */
						_n(
							'%d redirect points to a post that isn’t published any more. It isn’t used until you choose another target.',
							'%d redirects point to posts that aren’t published any more. They aren’t used until you choose another target.',
							attention,
							'editorialorbit'
						),
						attention
					) }
				</Banner>
			) }
			<div
				className={
					nothingYet
						? 'eo-redirects__bar eo-redirects__bar--empty'
						: 'eo-redirects__bar'
				}
			>
				{ ! nothingYet && (
					<FilterBar
						className="eo-redirects__filters"
						aria-label={ __(
							'Filter redirects',
							'editorialorbit'
						) }
						filters={ defs }
						value={ filters }
						onChange={ changeFilters }
						search={ search }
						onSearchChange={ changeSearch }
						searchPlaceholder={ __(
							'Search addresses and notes',
							'editorialorbit'
						) }
						onClear={ clear }
						resultCount={ status === 'ready' ? total : undefined }
					/>
				) }
				<div className="eo-redirects__actions">
					<Button
						variant="secondary"
						onClick={ () => setImporting( 'csv' ) }
					>
						{ __( 'Import', 'editorialorbit' ) }
					</Button>
					{ ! nothingYet && (
						<Button
							variant="secondary"
							loading={ exporting }
							disabled={ exporting || ! overview?.counts?.all }
							onClick={ exportCsv }
						>
							{ __( 'Download CSV', 'editorialorbit' ) }
						</Button>
					) }
					{ ! nothingYet && (
						<Button
							variant="primary"
							icon={ IconPlus }
							onClick={ () => setEditing( {} ) }
						>
							{ __( 'Add redirect', 'editorialorbit' ) }
						</Button>
					) }
				</div>
			</div>
			{ body }
			{ overview && (
				<SettingsCard
					overview={ overview }
					api={ api }
					onSaved={ setOverview }
				/>
			) }
			{ editing && (
				<RedirectDialog
					open
					redirect={ editing.id ? editing : null }
					api={ api }
					onClose={ () => setEditing( null ) }
					onSaved={ ( saved, wasEditing ) => {
						setEditing( null );
						refresh();
						toast.show( {
							variant: 'success',
							message: wasEditing
								? __( 'Redirect saved', 'editorialorbit' )
								: __( 'Redirect added', 'editorialorbit' ),
						} );
					} }
				/>
			) }
			{ importing && (
				<ImportDialog
					open
					source={ importing }
					api={ api }
					onClose={ ( running, started ) => {
						setImporting( null );
						if ( running ) {
							setBackground( running );
						} else if ( started ) {
							refresh();
						}
					} }
					onDone={ ( report ) => {
						setImporting( null );
						setBackground( null );
						refresh();
						toast.show( {
							variant: 'success',
							message: reportSummary( report ),
						} );
					} }
				/>
			) }
			{ deleting && (
				<Dialog
					open
					onOpenChange={ ( next ) => ! next && setDeleting( null ) }
					size="sm"
					title={ sprintf(
						/* translators: %d: redirects to delete. */
						_n(
							'Delete %d redirect?',
							'Delete %d redirects?',
							deleting.length,
							'editorialorbit'
						),
						deleting.length
					) }
					description={ __(
						'People who follow the old address will see “not found”. To keep a redirect without using it, turn it off instead.',
						'editorialorbit'
					) }
					primaryAction={ {
						label: __( 'Delete', 'editorialorbit' ),
						tone: 'danger',
						onAction: async () => {
							const ids = deleting;
							setDeleting( null );
							await bulk( 'delete', ids );
						},
					} }
				/>
			) }
		</div>
	);
}

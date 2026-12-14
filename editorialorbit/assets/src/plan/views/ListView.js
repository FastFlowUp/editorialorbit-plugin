/**
 * List (SCR-PLAN-03; EO-PLAN-005, EO-PLAN-006, EO-PLAN-007; M1-T29, M1-T68): the densest Plan
 * view. An Orbit UI DataTable of the tasks matching the Plan filters.
 *
 * - Sorting by a column header is done by the server (`orderby`, `order`) and kept in the
 *   URL with the page (`paged`, `per_page`: 25 / 50 / 100, default 50).
 * - Columns: Title always, Status, Step and Due by default; Columns adds Ref ID, Post type,
 *   Assignee, Planned date, Depends on, Labels, every label type, Campaign and Last
 *   updated, reorders them, and remembers the choice per user (`list_columns`, R42).
 * - Selecting rows opens the bulk bar: Change status, Assign, Move dates, Labels and Edit…
 *   (`POST /tasks/bulk`; Edit… opens the Bulk edit dialog for categories, tags, status,
 *   author and custom fields, EO-PLAN-041). The toast offers Undo for 30 seconds
 *   (`POST /tasks/bulk/undo`); tasks that couldn't change are listed with why.
 * - "Show campaign hierarchy" (M1-T103, EO-PLAN-026) nests the tasks under their
 *   campaigns and sub-campaigns as rows that open and shut (list/hierarchy.js; the
 *   `campaign-hierarchy` bundle fills list/hierarchy-slot.js). The choice and the open rows are remembered per user.
 *
 * Keeps the PlanViewProps contract (views/registry.js) and the default export.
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
	Banner,
	Button,
	SegmentedControl,
	Toggle,
	useDateAdapter,
	useToast,
} from '@editorialorbit/ui';
import { DataTable } from '@editorialorbit/ui/table';
import { apiFromBoot, errorMessage } from '../../common/api';
import { useTasks, useStore } from '../../common/stores';
import { ColumnPicker } from '../../common/components/ColumnPicker';
import { ViewEmpty, ViewError } from './ViewStates';
import {
	columnWraps,
	defaultColumns,
	listColumns,
	sortKeys,
	visibleColumns,
} from './list/columns';
import { cellText, renderCell } from './list/cells';
import {
	fromSorting,
	pageRange,
	readListUrl,
	toSorting,
	writeListUrl,
} from './list/listUrl';
import {
	bulkMessage,
	canEditTask,
	failureLine,
	failures,
	selectedIds,
	runBulk,
	undoBulk,
} from './list/bulk';
import { BulkActions } from './list/BulkActions';
import { BulkEditDialog } from './list/BulkEditDialog';
import { Pagination } from './list/Pagination';
import {
	EXPORT_LIMIT,
	csvColumns,
	csvFileName,
	fetchAllTasks,
	listCsv,
	saveFile,
} from './list/csv';
import { useListHierarchy } from './list/hierarchy-slot';
import {
	HIERARCHY_LIMIT,
	expandedState,
	totalText,
	groupKeys,
	hierarchyOn,
	nextExpanded,
	useHierarchyCampaigns,
} from './list/hierarchy';
import './list/list.scss';

/** How long the Undo toast stays: the server keeps the undo for 30 seconds (EO-PLAN-006). */
const UNDO_WINDOW = 30000;

/** Minimum widths per column, so the table scrolls in its box on phones. */
const MIN_WIDTHS = { title: 260, status: 132, step: 160, assignee: 160 };

/**
 * The list's sort and page, mirrored in the URL (replaceState: a sort isn't a new page).
 *
 * @return {[Object, Function]} State and a setter taking a partial change.
 */
function useListUrl() {
	const [ state, setState ] = useState( () =>
		readListUrl( window.location.search )
	);

	useEffect( () => {
		const sync = () => setState( readListUrl( window.location.search ) );
		window.addEventListener( 'popstate', sync );
		return () => window.removeEventListener( 'popstate', sync );
	}, [] );

	const update = useCallback( ( change ) => {
		setState( ( current ) => {
			const next = { ...current, ...change };
			const url = writeListUrl( window.location.href, next );
			if ( url !== window.location.href ) {
				window.history.replaceState( window.history.state, '', url );
			}
			return next;
		} );
	}, [] );

	return [ state, update ];
}

export default function ListView( props ) {
	const { store, query, meta, hasFilters } = props;
	const dates = useDateAdapter();
	const toast = useToast();
	const api = useMemo( () => apiFromBoot(), [] );
	const prefs = useStore( store, ( state ) => state.prefs );
	const [ list, setList ] = useListUrl();
	const [ selection, setSelection ] = useState( {} );
	const [ busy, setBusy ] = useState( false );
	const [ editing, setEditing ] = useState( false );
	const [ editingIds, setEditingIds ] = useState( [] );
	const [ report, setReport ] = useState( null );
	const hierarchyDef = useListHierarchy();
	const tree = hierarchyOn( !! hierarchyDef, list.hierarchy, prefs );
	const hierarchy = useHierarchyCampaigns( hierarchyDef, api, tree );
	const [ pageOnlyOpen, setPageOnlyOpen ] = useState( {} );
	const [ exporting, setExporting ] = useState( false );

	const columns = useMemo( () => listColumns( { meta } ), [ meta ] );
	const keys = useMemo( () => sortKeys( columns ), [ columns ] );
	const visible = visibleColumns( prefs?.list_columns, columns );
	const density =
		prefs?.list_density === 'compact' ? 'compact' : 'comfortable';
	const visibleKey = visible.join( ',' );
	const byId = useMemo(
		() => Object.fromEntries( columns.map( ( c ) => [ c.id, c ] ) ),
		[ columns ]
	);

	// New filters or search start again at page 1.
	const queryKey = JSON.stringify( query );
	const lastQuery = useRef( queryKey );
	useEffect( () => {
		if ( lastQuery.current !== queryKey ) {
			lastQuery.current = queryKey;
			if ( list.paged !== 1 && ! tree ) {
				setList( { paged: 1 } );
			}
		}
	}, [ queryKey, list.paged, setList, tree ] );

	const params = useMemo(
		() => ( {
			...query,
			...( list.orderby
				? { orderby: list.orderby, order: list.order }
				: {} ),
			// Hierarchy rows group every task under its campaign: one page of the most.
			page: tree ? 1 : list.paged,
			per_page: tree ? HIERARCHY_LIMIT : list.perPage,
		} ),
		[ query, list.orderby, list.order, list.paged, list.perPage, tree ]
	);
	const result = useTasks( store, params );
	const { status, reload } = result;

	// While a new sort or page loads, the last rows stay with the busy bar (data-table.md).
	const last = useRef( { tasks: [], total: 0 } );
	if ( status === 'ready' ) {
		last.current = { tasks: result.tasks, total: result.total };
	}
	const fresh = status === 'ready' || result.tasks.length > 0;
	const rows = fresh ? result.tasks : last.current.tasks;
	const total = fresh ? result.total : last.current.total;

	// A page past the end (fewer tasks than before): go to the last one.
	const { pages } = pageRange( list.paged, list.perPage, total );
	useEffect( () => {
		if ( ! tree && status === 'ready' && total > 0 && list.paged > pages ) {
			setList( { paged: pages } );
		}
	}, [ status, total, pages, list.paged, setList, tree ] );

	// Hierarchy rows: the def nests the tasks under the campaign tree.
	const grouped = useMemo(
		() =>
			tree && hierarchy.campaigns
				? hierarchyDef.rows( rows, hierarchy.campaigns, {
						hasFilters: !! hasFilters,
				  } )
				: null,
		[ tree, hierarchy.campaigns, hierarchyDef, rows, hasFilters ]
	);
	const groups = useMemo( () => groupKeys( grouped?.rows ), [ grouped ] );
	const expanded = useMemo(
		() => expandedState( groups, prefs?.list_expanded, pageOnlyOpen ),
		[ groups, prefs?.list_expanded, pageOnlyOpen ]
	);
	const onExpandedChange = useCallback(
		( next ) => {
			const change = nextExpanded(
				groups,
				prefs?.list_expanded,
				next === true ? {} : next
			);
			setPageOnlyOpen( change.pageOnly );
			store.savePrefs( { list_expanded: change.ids } );
		},
		[ groups, prefs?.list_expanded, store ]
	);
	const setTree = useCallback(
		( on ) => {
			setList( { hierarchy: on, paged: 1 } );
			store.savePrefs( { list_hierarchy: on } );
		},
		[ setList, store ]
	);

	// The selection belongs to the rows on screen.
	const paramsKey = JSON.stringify( params );
	useEffect( () => setSelection( {} ), [ paramsKey ] );

	const sorting = useMemo(
		() =>
			toSorting( list.orderby, list.order, keys ).filter( ( entry ) =>
				visible.includes( entry.id )
			),
		// `visibleKey` stands for `visible`.
		// eslint-disable-next-line react-hooks/exhaustive-deps
		[ list.orderby, list.order, keys, visibleKey ]
	);

	const tableColumns = useMemo(
		() =>
			visible.map( ( id ) => ( {
				id,
				header: byId[ id ]?.label || id,
				accessorFn: ( task ) =>
					task.hierarchy
						? task.hierarchy.label
						: cellText( id, task ),
				cell: ( { row } ) =>
					row.original.hierarchy && hierarchyDef ? (
						<hierarchyDef.Cell
							columnId={ id }
							row={ row.original }
							dates={ dates }
						/>
					) : (
						renderCell( id, row.original, {
							dates,
							meta,
							tree,
							showRef: ! visible.includes( 'ref' ),
						} )
					),
				enableSorting: !! keys[ id ],
				// The server sorts; keep its order on the page.
				sortingFn: () => 0,
				minWidth:
					MIN_WIDTHS[ id ] ?? ( columnWraps( id ) ? 120 : undefined ),
				wrap: columnWraps( id ),
			} ) ),
		// `visibleKey` stands for `visible`.
		// eslint-disable-next-line react-hooks/exhaustive-deps
		[ visibleKey, byId, keys, dates, meta, hierarchyDef, tree ]
	);

	const onSortingChange = useCallback(
		( next ) => {
			const sort = fromSorting( next, keys );
			setList( { ...sort, paged: 1 } );
		},
		[ keys, setList ]
	);

	const apply = useCallback(
		async ( changes, { onProgress, rethrow = false } = {} ) => {
			const ids = selectedIds( selection );
			if ( ! ids.length ) {
				return;
			}
			setBusy( true );
			try {
				const outcome = await runBulk( api, ids, changes, onProgress );
				const failed = failures( outcome );
				setReport(
					failed.length
						? {
								failed,
								message: bulkMessage( outcome, ids.length ),
						  }
						: null
				);
				setSelection( {} );
				await store.refresh();
				if ( tree ) {
					hierarchy.reload();
				}
				const token = outcome?.undo_token;
				if ( outcome?.updated?.length ) {
					toast.show( {
						message: bulkMessage( outcome, ids.length ),
						duration: UNDO_WINDOW,
						onUndo: token
							? async () => {
									await undoBulk( api, token );
									setReport( null );
									await store.refresh();
							  }
							: undefined,
					} );
				} else {
					toast.show( {
						variant: 'error',
						message: __( 'No tasks changed', 'editorialorbit' ),
					} );
				}
			} catch ( error ) {
				if ( rethrow ) {
					throw error;
				}
				toast.show( {
					variant: 'error',
					message: errorMessage(
						error,
						__( 'Couldn’t change the tasks.', 'editorialorbit' )
					),
				} );
			} finally {
				setBusy( false );
			}
		},
		[ api, selection, store, toast, tree, hierarchy ]
	);

	const byTaskId = useMemo(
		() => Object.fromEntries( rows.map( ( task ) => [ task.id, task ] ) ),
		[ rows ]
	);

	let error;
	if ( status === 'error' ) {
		error = <ViewError onRetry={ reload } />;
	} else if ( tree && hierarchy.failed ) {
		error = <ViewError onRetry={ hierarchy.reload } />;
	}
	const waiting = tree && ! grouped && ! hierarchy.failed;
	let tableRows = rows;
	if ( grouped ) {
		tableRows = grouped.rows;
	} else if ( tree ) {
		tableRows = [];
	}
	const truncated = tree && status === 'ready' && total > rows.length;

	// Download CSV (EO-AI-015 AC4): every matching task, the columns on screen and AI share.
	const exportCsv = async () => {
		setExporting( true );
		try {
			const { orderby, order } = list;
			const found = await fetchAllTasks( api, {
				...query,
				...( orderby ? { orderby, order } : {} ),
			} );
			saveFile(
				csvFileName(),
				listCsv(
					found.tasks,
					csvColumns( visible, columns, meta ),
					meta
				)
			);
			if ( found.total > EXPORT_LIMIT ) {
				toast.show( {
					variant: 'info',
					message: sprintf(
						/* translators: %d: most tasks in one file. */
						__(
							'The file holds the first %d tasks. Add filters to export the rest.',
							'editorialorbit'
						),
						EXPORT_LIMIT
					),
				} );
			}
		} catch ( failure ) {
			toast.show( {
				variant: 'error',
				message: errorMessage(
					failure,
					__( 'Couldn’t export the tasks.', 'editorialorbit' )
				),
			} );
		} finally {
			setExporting( false );
		}
	};

	return (
		<div className="eo-list-view">
			<div className="eo-list-view__bar">
				{ hierarchyDef && (
					<Toggle
						label={ __(
							'Show campaign hierarchy',
							'editorialorbit'
						) }
						checked={ tree }
						onChange={ setTree }
						className="eo-list-view__hierarchy"
					/>
				) }
				<span className="eo-list-view__total" aria-live="polite">
					{ ( status === 'ready' || rows.length ) && ! waiting
						? totalText( total, grouped ? grouped.campaigns : null )
						: '' }
				</span>
				<Button
					size="sm"
					variant="tertiary"
					loading={ exporting }
					disabled={ total === 0 }
					disabledReason={ __(
						'No tasks to export',
						'editorialorbit'
					) }
					onClick={ exportCsv }
					className="eo-list-view__export"
				>
					{ __( 'Download CSV', 'editorialorbit' ) }
				</Button>
				<SegmentedControl
					size="sm"
					label={ __( 'Row height', 'editorialorbit' ) }
					value={ density }
					onChange={ ( next ) =>
						store.savePrefs( { list_density: next } )
					}
					options={ [
						{
							value: 'comfortable',
							label: __( 'Comfortable', 'editorialorbit' ),
						},
						{
							value: 'compact',
							label: __( 'Compact', 'editorialorbit' ),
						},
					] }
					className="eo-list-view__density"
				/>
				<ColumnPicker
					columns={ columns }
					value={ visible }
					defaultValue={ defaultColumns( columns ) }
					onChange={ ( next ) =>
						store.savePrefs( { list_columns: next } )
					}
				/>
			</div>
			{ report && (
				<Banner
					kind="warning"
					title={ report.message }
					dismissible
					onDismiss={ () => setReport( null ) }
					className="eo-list-view__report"
				>
					<ul className="eo-list-view__failed">
						{ report.failed.map( ( entry ) => (
							<li key={ entry.id }>
								{ failureLine( entry, byTaskId[ entry.id ] ) }
							</li>
						) ) }
					</ul>
				</Banner>
			) }
			{ truncated && (
				<Banner kind="info" className="eo-list-view__report">
					{ sprintf(
						/* translators: 1: tasks shown, 2: tasks in all. */
						__(
							'Showing the first %1$d of %2$d tasks. Add filters to see the rest.',
							'editorialorbit'
						),
						rows.length,
						total
					) }
				</Banner>
			) }
			<DataTable
				className="eo-list-view__table"
				density={ density }
				caption={
					tree
						? __( 'Tasks by campaign', 'editorialorbit' )
						: __( 'Tasks', 'editorialorbit' )
				}
				columns={ tableColumns }
				data={ tableRows }
				getRowId={ ( task ) =>
					task.hierarchy ? task.hierarchy.key : String( task.id )
				}
				getSubRows={
					grouped ? ( row ) => row.children || undefined : undefined
				}
				expanded={ grouped ? expanded : undefined }
				onExpandedChange={ grouped ? onExpandedChange : undefined }
				getExpanderLabel={ ( row, open ) => {
					const name = row.hierarchy?.label || row.title || '';
					return open
						? /* translators: %s: campaign title. */
						  sprintf( __( 'Collapse %s', 'editorialorbit' ), name )
						: /* translators: %s: campaign title. */
						  sprintf( __( 'Expand %s', 'editorialorbit' ), name );
				} }
				sorting={ sorting }
				onSortingChange={ onSortingChange }
				selection={ selection }
				onSelectionChange={ setSelection }
				isRowSelectable={ ( task ) => ! task.hierarchy }
				getRowDisabledReason={ ( task ) => {
					return canEditTask( task )
						? undefined
						: __( 'You can’t edit this task', 'editorialorbit' );
				} }
				bulkActions={
					<BulkActions
						meta={ meta }
						busy={ busy }
						onApply={ apply }
						onEdit={ () => {
							setEditingIds( selectedIds( selection ) );
							setEditing( true );
						} }
					/>
				}
				busy={
					status === 'loading' || status === 'idle' || busy || waiting
				}
				error={ error }
				empty={ <ViewEmpty { ...props } /> }
				virtualize={ false }
			/>
			{ total > 0 && ! tree && (
				<Pagination
					paged={ Math.min( list.paged, pages ) }
					perPage={ list.perPage }
					total={ total }
					onPage={ ( paged ) => setList( { paged } ) }
					onPerPage={ ( perPage ) =>
						setList( { perPage, paged: 1 } )
					}
				/>
			) }
			<BulkEditDialog
				open={ editing }
				onOpenChange={ setEditing }
				api={ api }
				ids={ editingIds }
				onApply={ ( changes, more ) =>
					apply( changes, { ...more, rethrow: true } )
				}
			/>
		</div>
	);
}

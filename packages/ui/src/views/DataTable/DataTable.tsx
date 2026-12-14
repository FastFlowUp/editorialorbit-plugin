/**
 * DataTable (components/data-table.md, patterns/list-page.md): rows people compare across
 * columns, on a native `<table>` driven by TanStack Table (EO-DS-007).
 *
 * - Sorting: one column at a time; the header button sets `aria-sort` on its `<th>` and
 *   a second activation reverses the order (TC-DS-007b).
 * - Selection (`selection` / `onSelectionChange`): a checkbox column, a header checkbox
 *   with the mixed state, `Shift` + `Space` for a range, `Ctrl`/`⌘` + `A` for all, the
 *   bulk bar and a polite "N selected" announcement (TC-DS-007).
 * - Column picker: columns with `hideable` appear under "Columns".
 * - Hierarchy (`getSubRows`): a chevron button per parent row, 20px indent per level, and
 *   `aria-level` on each row, so the table takes `role="treegrid"` (ARIA allows the
 *   level only there). `expanded` / `onExpandedChange` control which rows are open
 *   (so a page can remember them); `getExpanderLabel` names the chevron ("Expand Q4 launch").
 * - Virtual rows (`virtualize`, auto above 200): TanStack Virtual inside the table's own
 *   scroll box with a sticky header (TC-DS-007c).
 * - Busy, error and empty states keep the header so the context stays clear.
 *
 * Lives in the lazy `table` chunk (R81): everything from the core comes through
 * `@editorialorbit/ui`, so the chunk shares the page's one Orbit UI copy and provider.
 */
import {
	flexRender,
	getCoreRowModel,
	getExpandedRowModel,
	getSortedRowModel,
	useReactTable,
} from '@tanstack/react-table';
import type {
	ColumnDef,
	ExpandedState,
	Row,
	RowSelectionState,
	SortingState,
	VisibilityState,
} from '@tanstack/react-table';
import { useVirtualizer } from '@tanstack/react-virtual';
import {
	forwardRef,
	useCallback,
	useEffect,
	useLayoutEffect,
	useRef,
	useState,
} from 'react';
import type {
	CSSProperties,
	ForwardedRef,
	KeyboardEvent,
	MouseEvent,
	ReactElement,
	ReactNode,
	Ref,
} from 'react';
import {
	Button,
	Checkbox,
	IconButton,
	IconChevronDown,
	IconChevronRight,
	IconChevronUp,
	IconColumns,
	Popover,
	Skeleton,
	Tooltip,
	formatMessage,
	iconDefaults,
	tokens,
	useOrbit,
} from '@editorialorbit/ui';
import { cx } from '../../internal/cx';
import './DataTable.css';

export type { RowSelectionState, SortingState, VisibilityState };

/** Orbit UI's additions to a TanStack column definition. */
export interface DataTableColumnOptions {
	/** `end` right-aligns numbers (tabular Inter). */
	align?: 'start' | 'end';
	/** IDs and slugs only (JetBrains Mono). */
	mono?: boolean;
	/** Minimum width in px. */
	minWidth?: number;
	/**
	 * Lists and sentences: the cell wraps instead of staying on one line, so the table
	 * fits its box rather than scrolling sideways. Give it a `minWidth`.
	 */
	wrap?: boolean;
	/**
	 * Low-priority columns: hidden while the table's box is narrower than this many px,
	 * so the table fits instead of scrolling sideways (R307).
	 */
	hideBelow?: number;
	/** Listed in the column picker. */
	hideable?: boolean;
}

// eslint-disable-next-line @typescript-eslint/no-explicit-any
export type DataTableColumn< T > = ColumnDef< T, any > & DataTableColumnOptions;

export interface DataTableProps< T > {
	columns: DataTableColumn< T >[];
	data: T[];
	/** Required for selection. */
	getRowId?: ( row: T ) => string;
	/** Visually hidden caption: the table's accessible name. */
	caption: string;
	sorting?: SortingState;
	onSortingChange?: ( sorting: SortingState ) => void;
	/** Enables the checkbox column and the bulk bar (with `onSelectionChange`). */
	selection?: RowSelectionState;
	onSelectionChange?: ( selection: RowSelectionState ) => void;
	/** Rendered in the bulk bar while rows are selected. */
	bulkActions?: ReactNode;
	columnVisibility?: VisibilityState;
	onColumnVisibilityChange?: ( visibility: VisibilityState ) => void;
	/** Enables expandable parent rows. */
	getSubRows?: ( row: T ) => T[] | undefined;
	/** Open parent rows by row ID (`{ [id]: true }`); uncontrolled without it. */
	expanded?: ExpandedState;
	onExpandedChange?: ( expanded: ExpandedState ) => void;
	/** The chevron's name; defaults to "Expand" / "Collapse". */
	getExpanderLabel?: ( row: T, expanded: boolean ) => string;
	busy?: boolean;
	/** Replaces the body: an inline error Banner with Try again. */
	error?: ReactNode;
	/** Shown in one full-width row when there are no rows: an EmptyState. */
	empty?: ReactNode;
	/** `grid` adds arrow-key cell navigation for editable cells. */
	mode?: 'table' | 'grid';
	virtualize?: boolean | 'auto';
	/** Rows that can't be selected: the reason, shown on the locked checkbox. */
	getRowDisabledReason?: ( row: T ) => string | undefined;
	/** Rows that are never selectable, such as group rows: no checkbox at all (R284). */
	isRowSelectable?: ( row: T ) => boolean;
	/** Row height: `comfortable` 48px (default) or `compact` 40px (R854). */
	density?: 'comfortable' | 'compact';
	/** Appended to `eo-table`; the ref is forwarded to the scroll wrapper. */
	className?: string;
}

const VIRTUAL_THRESHOLD = 200;
const ROW_HEIGHT = parseInt( tokens.size.row.table, 10 );
const SKELETON_ROWS = 6;
const SELECT_ID = 'eo-select';

const textOf = ( value: unknown ) =>
	typeof value === 'string' || typeof value === 'number'
		? String( value )
		: '';

function useControlled< V >(
	value: V | undefined,
	initial: V,
	onChange: ( ( next: V ) => void ) | undefined
): [ V, ( updater: V | ( ( old: V ) => V ) ) => void ] {
	const [ inner, setInner ] = useState< V >( initial );
	const current = value ?? inner;
	const latest = useRef( current );
	latest.current = current;
	const set = useCallback(
		( updater: V | ( ( old: V ) => V ) ) => {
			const next =
				typeof updater === 'function'
					? ( updater as ( old: V ) => V )( latest.current )
					: updater;
			if ( value === undefined ) {
				setInner( next );
			}
			onChange?.( next );
		},
		[ value, onChange ]
	);
	return [ current, set ];
}

function DataTableInner< T >(
	{
		columns,
		data,
		getRowId,
		caption,
		sorting: sortingProp,
		onSortingChange,
		selection: selectionProp,
		onSelectionChange,
		bulkActions,
		columnVisibility: visibilityProp,
		onColumnVisibilityChange,
		getSubRows,
		expanded: expandedProp,
		onExpandedChange,
		getExpanderLabel,
		busy = false,
		error,
		empty,
		mode = 'table',
		virtualize = 'auto',
		getRowDisabledReason,
		isRowSelectable,
		density = 'comfortable',
		className,
	}: DataTableProps< T >,
	ref: ForwardedRef< HTMLDivElement >
) {
	const { messages, announce } = useOrbit();
	const selectable =
		selectionProp !== undefined || onSelectionChange !== undefined;
	const [ sorting, setSorting ] = useControlled(
		sortingProp,
		[],
		onSortingChange
	);
	const [ selection, setSelection ] = useControlled(
		selectionProp,
		{},
		onSelectionChange
	);
	const [ visibility, setVisibility ] = useControlled(
		visibilityProp,
		{},
		onColumnVisibilityChange
	);
	const [ expanded, setExpanded ] = useControlled< ExpandedState >(
		expandedProp,
		{},
		onExpandedChange
	);
	const lastToggled = useRef< number | null >( null );

	// The scroll box's width (0 until measured): `hideBelow` columns give way below theirs.
	const [ boxWidth, setBoxWidth ] = useState( 0 );
	const narrowHidden: VisibilityState = {};
	if ( boxWidth > 0 ) {
		columns.forEach( ( column ) => {
			const id =
				column.id ?? ( column as { accessorKey?: string } ).accessorKey;
			if ( id && column.hideBelow && boxWidth < column.hideBelow ) {
				narrowHidden[ id ] = false;
			}
		} );
	}

	const allColumns: DataTableColumn< T >[] = selectable
		? [
				{
					id: SELECT_ID,
					enableSorting: false,
					enableHiding: false,
					header: () => null,
					cell: () => null,
				},
				...columns,
		  ]
		: columns;

	const table = useReactTable< T >( {
		data,
		columns: allColumns,
		state: {
			sorting,
			rowSelection: selection,
			columnVisibility: { ...visibility, ...narrowHidden },
			expanded,
		},
		getRowId: getRowId ? ( row ) => getRowId( row ) : undefined,
		getSubRows,
		enableRowSelection: ( row ) =>
			isRowSelectable?.( row.original ) !== false &&
			! getRowDisabledReason?.( row.original ),
		enableMultiSort: false,
		enableSortingRemoval: false,
		sortDescFirst: false,
		onSortingChange: setSorting,
		onRowSelectionChange: setSelection,
		onColumnVisibilityChange: setVisibility,
		onExpandedChange: setExpanded,
		getCoreRowModel: getCoreRowModel(),
		getSortedRowModel: getSortedRowModel(),
		getExpandedRowModel: getExpandedRowModel(),
	} );

	const rows = table.getRowModel().rows;
	const visibleColumns = table.getVisibleLeafColumns();
	const firstDataColumn = visibleColumns.find(
		( column ) => column.id !== SELECT_ID
	)?.id;
	const selectedCount = Object.keys( selection ).filter(
		( id ) => selection[ id ]
	).length;

	// "N selected" is announced politely when the selection changes (TC-DS-007).
	const previousCount = useRef( selectedCount );
	useEffect( () => {
		if ( selectable && previousCount.current !== selectedCount ) {
			announce(
				formatMessage( messages.selectedCount, {
					count: selectedCount,
				} ),
				'polite'
			);
		}
		previousCount.current = selectedCount;
	}, [ selectable, selectedCount, announce, messages.selectedCount ] );

	// The scroll box: focusable only when it actually scrolls (WCAG 2.1.1).
	const scrollRef = useRef< HTMLDivElement | null >( null );
	const [ scrolls, setScrolls ] = useState( false );
	const setScrollRef = useCallback(
		( node: HTMLDivElement | null ) => {
			scrollRef.current = node;
			if ( typeof ref === 'function' ) {
				ref( node );
			} else if ( ref ) {
				ref.current = node;
			}
		},
		[ ref ]
	);
	useLayoutEffect( () => {
		const node = scrollRef.current;
		if ( ! node ) {
			return;
		}
		const measure = () => {
			setBoxWidth( node.clientWidth );
			setScrolls(
				node.scrollWidth > node.clientWidth ||
					node.scrollHeight > node.clientHeight
			);
		};
		measure();
		if ( typeof ResizeObserver === 'undefined' ) {
			return;
		}
		const observer = new ResizeObserver( measure );
		observer.observe( node );
		return () => observer.disconnect();
	}, [ rows.length ] );

	const virtual =
		virtualize === true ||
		( virtualize === 'auto' && rows.length > VIRTUAL_THRESHOLD );
	const virtualizer = useVirtualizer( {
		count: virtual ? rows.length : 0,
		getScrollElement: () => scrollRef.current,
		estimateSize: () => ROW_HEIGHT,
		overscan: 8,
		initialRect: { width: 1000, height: ROW_HEIGHT * 12 },
	} );

	const selectRange = ( to: number ) => {
		const from = lastToggled.current ?? to;
		const [ start, end ] = from < to ? [ from, to ] : [ to, from ];
		const next = { ...selection };
		rows.slice( start, end + 1 ).forEach( ( row ) => {
			if ( row.getCanSelect() ) {
				next[ row.id ] = true;
			}
		} );
		setSelection( next );
		lastToggled.current = to;
	};

	const handleRootKeyDown = ( event: KeyboardEvent< HTMLDivElement > ) => {
		const target = event.target as HTMLElement;
		const typing = target.matches(
			'input:not([type="checkbox"]), textarea, [contenteditable="true"]'
		);
		if (
			selectable &&
			! typing &&
			( event.ctrlKey || event.metaKey ) &&
			event.key.toLowerCase() === 'a'
		) {
			event.preventDefault();
			table.toggleAllRowsSelected( true );
			return;
		}
		if ( mode === 'grid' && ! typing ) {
			moveGridFocus( event );
		}
	};

	const moveGridFocus = ( event: KeyboardEvent< HTMLDivElement > ) => {
		const cell = ( event.target as HTMLElement ).closest< HTMLElement >(
			'td, th'
		);
		const row = cell?.parentElement as HTMLTableRowElement | null;
		if ( ! cell || ! row || event.target !== cell ) {
			return;
		}
		const delta = {
			ArrowUp: [ -1, 0 ],
			ArrowDown: [ 1, 0 ],
			ArrowLeft: [ 0, -1 ],
			ArrowRight: [ 0, 1 ],
		}[ event.key ];
		if ( ! delta ) {
			return;
		}
		const allRows = [ ...( row.closest( 'table' )?.rows ?? [] ) ];
		const r = allRows.indexOf( row );
		const c = [ ...row.cells ].indexOf( cell as HTMLTableCellElement );
		const next = allRows[ r + delta[ 0 ] ]?.cells[ c + delta[ 1 ] ];
		if ( next ) {
			event.preventDefault();
			cell.tabIndex = -1;
			next.tabIndex = 0;
			next.focus();
		}
	};

	const cellProps = ( first: boolean ) =>
		mode === 'grid' ? { tabIndex: first ? 0 : -1 } : {};

	const alignClass = ( column: DataTableColumnOptions ) =>
		cx(
			column.align === 'end' && 'eo-table__cell--end',
			column.mono && 'eo-table__cell--mono',
			column.wrap && 'eo-table__cell--wrap'
		);

	const rowLabel = ( row: Row< T > ) =>
		textOf(
			firstDataColumn ? row.getValue( firstDataColumn ) : undefined
		) || row.id;

	const renderSelectCell = ( row: Row< T >, index: number ) => {
		if ( isRowSelectable?.( row.original ) === false ) {
			return null;
		}
		const reason = getRowDisabledReason?.( row.original );
		const box: ReactElement = (
			<Checkbox
				variant="row-select"
				label={ formatMessage( messages.selectRow, {
					label: rowLabel( row ),
				} ) }
				description={ reason }
				checked={ row.getIsSelected() }
				disabled={ ! row.getCanSelect() }
				onChange={ ( checked ) => {
					row.toggleSelected( checked );
					lastToggled.current = index;
				} }
				onKeyDown={ ( event: KeyboardEvent< HTMLInputElement > ) => {
					if ( event.key === ' ' && event.shiftKey ) {
						event.preventDefault();
						selectRange( index );
					}
				} }
				onClick={ ( event: MouseEvent< HTMLInputElement > ) => {
					if ( event.shiftKey && row.getCanSelect() ) {
						event.preventDefault();
						selectRange( index );
					}
				} }
			/>
		);
		return reason ? (
			<Tooltip content={ reason } kind="description">
				{ box }
			</Tooltip>
		) : (
			box
		);
	};

	const renderRow = (
		row: Row< T >,
		index: number,
		style?: CSSProperties
	) => (
		<tr
			key={ row.id }
			className="eo-table__row"
			data-selected={ row.getIsSelected() || undefined }
			data-depth={ row.depth || undefined }
			aria-level={ getSubRows ? row.depth + 1 : undefined }
			data-index={ index }
			style={ style }
		>
			{ row.getVisibleCells().map( ( cell, cellIndex ) => {
				const def = cell.column.columnDef as DataTableColumn< T >;
				if ( cell.column.id === SELECT_ID ) {
					return (
						<td
							key={ cell.id }
							className="eo-table__cell eo-table__cell--select"
							{ ...cellProps( false ) }
						>
							{ renderSelectCell( row, index ) }
						</td>
					);
				}
				const hierarchy =
					getSubRows && cell.column.id === firstDataColumn;
				return (
					<td
						key={ cell.id }
						className={ cx( 'eo-table__cell', alignClass( def ) ) }
						style={ { minWidth: def.minWidth } }
						{ ...cellProps( index === 0 && cellIndex === 0 ) }
					>
						{ hierarchy ? (
							<span
								className="eo-table__tree"
								style={
									{
										'--eo-table-depth': row.depth,
									} as CSSProperties
								}
							>
								{ row.getCanExpand() ? (
									<IconButton
										icon={ IconChevronRight }
										size="sm"
										className="eo-table__expander"
										label={
											getExpanderLabel?.(
												row.original,
												row.getIsExpanded()
											) ||
											( row.getIsExpanded()
												? messages.collapse
												: messages.expand )
										}
										tooltip={ false }
										aria-expanded={ row.getIsExpanded() }
										onClick={ row.getToggleExpandedHandler() }
										onKeyDown={ (
											event: KeyboardEvent< HTMLButtonElement >
										) => {
											const open = {
												ArrowRight: true,
												ArrowLeft: false,
											}[ event.key ];
											if ( open !== undefined ) {
												event.preventDefault();
												row.toggleExpanded( open );
											}
										} }
									/>
								) : (
									<span className="eo-table__expander-space" />
								) }
								{ flexRender(
									cell.column.columnDef.cell,
									cell.getContext()
								) }
							</span>
						) : (
							flexRender(
								cell.column.columnDef.cell,
								cell.getContext()
							)
						) }
					</td>
				);
			} ) }
		</tr>
	);

	const fullRow = ( content: ReactNode, kind: string ) => (
		<tr className={ `eo-table__row eo-table__row--${ kind }` }>
			<td className="eo-table__cell" colSpan={ visibleColumns.length }>
				{ content }
			</td>
		</tr>
	);

	let body: ReactNode;
	if ( error ) {
		body = fullRow( error, 'error' );
	} else if ( busy && rows.length === 0 ) {
		body = Array.from( { length: SKELETON_ROWS }, ( _, i ) => (
			<tr key={ i } className="eo-table__row eo-table__row--skeleton">
				{ visibleColumns.map( ( column ) => (
					<td key={ column.id } className="eo-table__cell">
						<Skeleton
							width={
								column.id === SELECT_ID
									? 18
									: `${ 50 + ( ( i * 17 ) % 40 ) }%`
							}
						/>
					</td>
				) ) }
			</tr>
		) );
	} else if ( rows.length === 0 ) {
		body = empty ? fullRow( empty, 'empty' ) : null;
	} else if ( virtual ) {
		const items = virtualizer.getVirtualItems();
		const before = items[ 0 ]?.start ?? 0;
		const after =
			virtualizer.getTotalSize() -
			( items[ items.length - 1 ]?.end ?? 0 );
		body = (
			<>
				{ before > 0 && (
					<tr aria-hidden="true" className="eo-table__spacer">
						<td
							colSpan={ visibleColumns.length }
							style={ { height: before } }
						/>
					</tr>
				) }
				{ items.map( ( item ) =>
					renderRow( rows[ item.index ], item.index )
				) }
				{ after > 0 && (
					<tr aria-hidden="true" className="eo-table__spacer">
						<td
							colSpan={ visibleColumns.length }
							style={ { height: after } }
						/>
					</tr>
				) }
			</>
		);
	} else {
		body = rows.map( ( row, index ) => renderRow( row, index ) );
	}

	const hideable = table
		.getAllLeafColumns()
		.filter(
			( column ) => ( column.columnDef as DataTableColumn< T > ).hideable
		);
	const showToolbar =
		hideable.length > 0 || ( selectable && selectedCount > 0 );

	return (
		<div
			className={ cx(
				'eo-table',
				virtual && 'eo-table--virtual',
				selectable && 'eo-table--selectable',
				density === 'compact' && 'eo-table--compact',
				className
			) }
		>
			{ showToolbar && (
				<div className="eo-table__toolbar">
					{ selectable && selectedCount > 0 ? (
						<div className="eo-table__bulk">
							<span className="eo-table__count">
								{ formatMessage( messages.selectedCount, {
									count: selectedCount,
								} ) }
							</span>
							{ bulkActions }
							<Button
								variant="tertiary"
								size="sm"
								onClick={ () =>
									table.resetRowSelection( true )
								}
							>
								{ messages.clearSelection }
							</Button>
						</div>
					) : (
						<span />
					) }
					{ hideable.length > 0 && (
						<Popover
							title={ messages.columns }
							size="sm"
							placement="bottom-end"
							trigger={
								<Button
									variant="secondary"
									size="sm"
									icon={ IconColumns }
									trailing={
										<IconChevronDown { ...iconDefaults } />
									}
								>
									{ messages.columns }
								</Button>
							}
						>
							<div className="eo-table__columns">
								{ hideable.map( ( column ) => {
									const header = column.columnDef.header;
									return (
										<Checkbox
											key={ column.id }
											label={
												typeof header === 'string'
													? header
													: column.id
											}
											checked={ column.getIsVisible() }
											onChange={ ( checked ) =>
												column.toggleVisibility(
													checked
												)
											}
										/>
									);
								} ) }
							</div>
						</Popover>
					) }
				</div>
			) }
			{ /* Ctrl/⌘ + A and grid arrows come from the controls inside the region. */ }
			{ /* eslint-disable-next-line jsx-a11y/no-noninteractive-element-interactions */ }
			<div
				ref={ setScrollRef }
				className="eo-table__scroll"
				role="region"
				aria-label={ caption }
				tabIndex={ scrolls ? 0 : undefined }
				onKeyDown={ handleRootKeyDown }
			>
				<table
					className="eo-table__table"
					// ARIA allows `aria-level` on rows only inside a treegrid.
					role={
						// eslint-disable-next-line no-nested-ternary
						getSubRows
							? 'treegrid'
							: mode === 'grid'
							? 'grid'
							: undefined
					}
					aria-busy={ busy || undefined }
					aria-rowcount={ virtual ? rows.length + 1 : undefined }
				>
					<caption className="eo-visually-hidden">
						{ caption }
					</caption>
					<thead
						className="eo-table__head"
						data-busy={ busy || undefined }
					>
						{ table.getHeaderGroups().map( ( group ) => (
							<tr key={ group.id }>
								{ group.headers.map( ( header ) => {
									const def = header.column
										.columnDef as DataTableColumn< T >;
									if ( header.column.id === SELECT_ID ) {
										return (
											<th
												key={ header.id }
												scope="col"
												className="eo-table__header eo-table__cell--select"
											>
												<Checkbox
													variant="row-select"
													label={
														messages.selectAllRows
													}
													checked={
														table.getIsAllRowsSelected() ||
														( table.getIsSomeRowsSelected()
															? 'mixed'
															: false )
													}
													disabled={
														rows.length === 0
													}
													onChange={ ( checked ) =>
														table.toggleAllRowsSelected(
															checked
														)
													}
												/>
											</th>
										);
									}
									const sortable = header.column.getCanSort();
									const sorted = header.column.getIsSorted();
									let ariaSort:
										| 'ascending'
										| 'descending'
										| 'none'
										| undefined;
									if ( sortable ) {
										ariaSort = 'none';
										if ( sorted ) {
											ariaSort =
												sorted === 'asc'
													? 'ascending'
													: 'descending';
										}
									}
									const content = header.isPlaceholder
										? null
										: flexRender(
												def.header,
												header.getContext()
										  );
									return (
										<th
											key={ header.id }
											scope="col"
											className={ cx(
												'eo-table__header',
												def.align === 'end' &&
													'eo-table__cell--end',
												def.wrap &&
													'eo-table__header--wrap'
											) }
											style={ { minWidth: def.minWidth } }
											aria-sort={ ariaSort }
										>
											{ sortable ? (
												<button
													type="button"
													className="eo-table__sort"
													onClick={ header.column.getToggleSortingHandler() }
												>
													{ content }
													<span
														className="eo-table__sort-icon"
														data-sorted={
															sorted || undefined
														}
													>
														{ sorted === 'desc' ? (
															<IconChevronDown
																{ ...iconDefaults }
															/>
														) : (
															<IconChevronUp
																{ ...iconDefaults }
															/>
														) }
													</span>
												</button>
											) : (
												content
											) }
										</th>
									);
								} ) }
							</tr>
						) ) }
					</thead>
					<tbody>{ body }</tbody>
				</table>
			</div>
		</div>
	);
}

export const DataTable = forwardRef( DataTableInner ) as < T >(
	props: DataTableProps< T > & { ref?: Ref< HTMLDivElement > }
) => ReturnType< typeof DataTableInner >;

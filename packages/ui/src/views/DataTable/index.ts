/**
 * The `@editorialorbit/ui/table` entry: the lazy table chunk (R81). DataTable with
 * TanStack Table and TanStack Virtual, built to build/orbit-ui-table.js (handle
 * `editorialorbit-ui-table`, global `window.editorialOrbit.uiTable`), loaded only by
 * screens that show tables. It takes everything else from `@editorialorbit/ui`.
 */
export { DataTable } from './DataTable';
export type {
	DataTableProps,
	DataTableColumn,
	DataTableColumnOptions,
	RowSelectionState,
	SortingState,
	VisibilityState,
} from './DataTable';

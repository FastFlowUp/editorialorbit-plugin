/**
 * The lazy Orbit UI table chunk (R81): build/orbit-ui-table.js and orbit-ui-table.css,
 * handle `editorialorbit-ui-table`, loaded only by screens that import
 * `@editorialorbit/ui/table` (DataTable with TanStack Table and TanStack Virtual).
 */
import * as table from '@editorialorbit/ui/table';

window.editorialOrbit = window.editorialOrbit || {};
window.editorialOrbit.uiTable = { ...table };

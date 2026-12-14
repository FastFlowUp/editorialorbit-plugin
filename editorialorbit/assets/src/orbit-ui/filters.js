/**
 * The lazy Orbit UI filters chunk (M1-T127): build/orbit-ui-filters.js and
 * orbit-ui-filters.css, handle `editorialorbit-ui-filters`, loaded only by screens that
 * import `@editorialorbit/ui/filters` (FilterBar, FilterChip, FilterPanel).
 */
import * as filters from '@editorialorbit/ui/filters';

window.editorialOrbit = window.editorialOrbit || {};
window.editorialOrbit.uiFilters = { ...filters };

/**
 * The lazy Orbit UI date chunk (R81 follow-up): build/orbit-ui-date.js and
 * orbit-ui-date.css, handle `editorialorbit-ui-date`, loaded only by screens that import
 * `@editorialorbit/ui/date` (DatePicker with its calendar grid).
 */
import * as date from '@editorialorbit/ui/date';

window.editorialOrbit = window.editorialOrbit || {};
window.editorialOrbit.uiDate = { ...date };

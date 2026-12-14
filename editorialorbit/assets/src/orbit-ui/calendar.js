/**
 * The lazy Orbit UI calendar chunk: build/orbit-ui-calendar.js and orbit-ui-calendar.css,
 * handle `editorialorbit-ui-calendar`, loaded only by screens that import
 * `@editorialorbit/ui/calendar` (Calendar, CalendarChip). It takes dnd kit from the
 * `editorialorbit-ui-dnd` chunk and everything else from `editorialorbit-ui`.
 */
import * as calendar from '@editorialorbit/ui/calendar';

window.editorialOrbit = window.editorialOrbit || {};
window.editorialOrbit.uiCalendar = { ...calendar };

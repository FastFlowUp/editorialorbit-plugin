/**
 * The `@editorialorbit/ui/calendar` entry: the lazy calendar chunk, built to
 * build/orbit-ui-calendar.js and orbit-ui-calendar.css (handle
 * `editorialorbit-ui-calendar`, global `window.editorialOrbit.uiCalendar`), loaded only
 * by the screens that show a calendar (SCR-PLAN-01, SCR-PLAN-13). It takes dnd kit from
 * `@editorialorbit/ui/dnd` and everything else from `@editorialorbit/ui`.
 */
export { Calendar } from './Calendar';
export type { CalendarProps } from './Calendar';
export { CalendarChip } from './CalendarChip';
export type { CalendarChipProps, CalendarEvent } from './CalendarChip';

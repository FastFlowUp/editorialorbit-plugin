/**
 * The `@editorialorbit/ui/timeline` entry: the lazy timeline chunk (R102), built to
 * build/orbit-ui-timeline.js and orbit-ui-timeline.css (handle `editorialorbit-ui-timeline`,
 * global `window.editorialOrbit.uiTimeline`), loaded only by Plan › Timeline (SCR-PLAN-04).
 * It takes dnd kit from `@editorialorbit/ui/dnd` and everything else from
 * `@editorialorbit/ui`.
 */
export { Timeline } from './Timeline';
export type { TimelineProps, TimelineZoom } from './Timeline';
export { TimelineBar } from './TimelineBar';
export type { TimelineBarProps, TimelineRowData } from './TimelineBar';

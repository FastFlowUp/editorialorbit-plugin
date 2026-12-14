/**
 * The lazy Orbit UI timeline chunk (M1-T129, R102): build/orbit-ui-timeline.js and
 * orbit-ui-timeline.css, handle `editorialorbit-ui-timeline`, loaded only by screens that
 * import `@editorialorbit/ui/timeline` (Timeline, TimelineBar; Plan › Timeline). It takes
 * dnd kit from the `editorialorbit-ui-dnd` chunk and everything else from
 * `editorialorbit-ui`.
 */
import * as timeline from '@editorialorbit/ui/timeline';

window.editorialOrbit = window.editorialOrbit || {};
window.editorialOrbit.uiTimeline = { ...timeline };

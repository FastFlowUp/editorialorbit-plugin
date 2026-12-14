/**
 * The lazy Orbit UI chart chunk: build/orbit-ui-chart.js, handle
 * `editorialorbit-ui-chart`, loaded only by screens that import `@editorialorbit/ui/chart`.
 */
import * as chart from '@editorialorbit/ui/chart';

window.editorialOrbit = window.editorialOrbit || {};
window.editorialOrbit.uiChart = { ...chart };

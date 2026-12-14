/**
 * The lazy Orbit UI drag-and-drop chunk: build/orbit-ui-dnd.js, handle
 * `editorialorbit-ui-dnd`: dnd kit with Orbit UI's keyboard move helpers, loaded by the
 * calendar and board chunks and by screens that import `@editorialorbit/ui/dnd`.
 */
import * as dnd from '@editorialorbit/ui/dnd';

window.editorialOrbit = window.editorialOrbit || {};
window.editorialOrbit.uiDnd = { ...dnd };

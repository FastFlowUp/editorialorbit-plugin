/**
 * The lazy Orbit UI palette chunk (R81 follow-up): build/orbit-ui-palette.js and
 * orbit-ui-palette.css, handle `editorialorbit-ui-palette`, loaded by screens that import
 * `@editorialorbit/ui/palette` (CommandPalette, the admin bar search SCR-CORE-04).
 */
import * as palette from '@editorialorbit/ui/palette';

window.editorialOrbit = window.editorialOrbit || {};
window.editorialOrbit.uiPalette = { ...palette };

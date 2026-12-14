/**
 * The lazy Orbit UI editor chunk (M1-T129, R102): build/orbit-ui-editor.js and
 * orbit-ui-editor.css, handle `editorialorbit-ui-editor`, loaded only by screens that
 * import `@editorialorbit/ui/editor` (EditorToolbar, SelectionToolbar, ToolbarButton,
 * ToolbarGroup and the editor's icons). The Ariakit toolbar comes from `editorialorbit-ui`.
 */
import * as editor from '@editorialorbit/ui/editor';

window.editorialOrbit = window.editorialOrbit || {};
window.editorialOrbit.uiEditor = { ...editor };

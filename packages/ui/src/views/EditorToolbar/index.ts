/**
 * The `@editorialorbit/ui/editor` entry: the lazy editor chunk (R102), built to
 * build/orbit-ui-editor.js and orbit-ui-editor.css (handle `editorialorbit-ui-editor`,
 * global `window.editorialOrbit.uiEditor`), loaded only by the task page's Write tab and
 * the brief panel (SCR-WF-05, SCR-AI-03). The Ariakit toolbar it builds on comes from
 * `@editorialorbit/ui` (`Toolbar`, `ToolbarItem`), so the page keeps one copy.
 */
export {
	EditorToolbar,
	SelectionToolbar,
	ToolbarButton,
	ToolbarGroup,
} from './EditorToolbar';
export type {
	EditorSaveState,
	EditorToolbarProps,
	ToolbarButtonProps,
	ToolbarGroupProps,
	ToolbarItemDef,
} from './EditorToolbar';
export * from './editorIcons';

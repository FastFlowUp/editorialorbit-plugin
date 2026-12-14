/**
 * The `@editorialorbit/ui/palette` entry: the lazy CommandPalette chunk (R81 follow-up),
 * built to build/orbit-ui-palette.js (handle `editorialorbit-ui-palette`, global
 * `window.editorialOrbit.uiPalette`), loaded by the admin bar search (SCR-CORE-04). It
 * takes everything else from `@editorialorbit/ui`.
 */
export { CommandPalette } from './CommandPalette';
export type {
	CommandPaletteProps,
	CommandResult,
	CommandResultGroup,
	CommandAction,
	CommandScope,
} from './CommandPalette';

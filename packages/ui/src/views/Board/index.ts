/**
 * The `@editorialorbit/ui/board` entry: the lazy board chunk, built to
 * build/orbit-ui-board.js and orbit-ui-board.css (handle `editorialorbit-ui-board`,
 * global `window.editorialOrbit.uiBoard`), loaded only by the screens that show a board
 * (SCR-PLAN-02). It takes dnd kit from `@editorialorbit/ui/dnd` and everything else
 * from `@editorialorbit/ui`.
 */
export { Board } from './Board';
export type {
	BoardProps,
	BoardCardData,
	BoardColumnData,
	BoardMoveTarget,
} from './Board';
export { BoardColumn } from './BoardColumn';
export type { BoardColumnProps } from './BoardColumn';
export { BoardCard } from './BoardCard';
export type { BoardCardProps } from './BoardCard';

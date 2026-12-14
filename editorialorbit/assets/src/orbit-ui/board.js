/**
 * The lazy Orbit UI board chunk: build/orbit-ui-board.js and orbit-ui-board.css,
 * handle `editorialorbit-ui-board`, loaded only by screens that import
 * `@editorialorbit/ui/board` (Board, BoardColumn, BoardCard). It takes dnd kit from the
 * `editorialorbit-ui-dnd` chunk and everything else from `editorialorbit-ui`.
 */
import * as board from '@editorialorbit/ui/board';

window.editorialOrbit = window.editorialOrbit || {};
window.editorialOrbit.uiBoard = { ...board };

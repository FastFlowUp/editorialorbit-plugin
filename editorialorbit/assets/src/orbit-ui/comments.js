/**
 * The lazy Orbit UI comments chunk (M1-T127): build/orbit-ui-comments.js and
 * orbit-ui-comments.css, handle `editorialorbit-ui-comments`, loaded only by screens that
 * import `@editorialorbit/ui/comments` (CommentThread, Comment, CommentComposer).
 */
import * as comments from '@editorialorbit/ui/comments';

window.editorialOrbit = window.editorialOrbit || {};
window.editorialOrbit.uiComments = { ...comments };

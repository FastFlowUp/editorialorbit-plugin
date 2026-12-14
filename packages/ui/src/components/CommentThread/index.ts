/**
 * The `@editorialorbit/ui/comments` entry: the lazy CommentThread chunk (M1-T127), built
 * to build/orbit-ui-comments.js (handle `editorialorbit-ui-comments`, global
 * `window.editorialOrbit.uiComments`), loaded by the task page, the campaign page, the
 * brief and the editor sidebar. It takes everything else from `@editorialorbit/ui`.
 */
export {
	CommentThread,
	Comment,
	CommentComposer,
	bodyToText,
	textToBody,
	relativeTime,
} from './CommentThread';
export type {
	CommentThreadProps,
	CommentProps,
	CommentComposerProps,
	CommentData,
	CommentAuthor,
	CommentSubmit,
	CommentThreadVariant,
} from './CommentThread';

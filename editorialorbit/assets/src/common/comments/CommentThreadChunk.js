/**
 * Orbit UI CommentThread (lazy `comments` chunk, R101), loaded on its own by CommentsPanel
 * so the panel's helpers and tests don't need the chunk; CommentComposer too, for the Write
 * tab's "Comment on this text" dialog (M1-T81). The static import puts the
 * `editorialorbit-ui-comments` handle in the mounting screen's dependencies.
 */
import { CommentComposer, CommentThread } from '@editorialorbit/ui/comments';

export { CommentComposer };
export default CommentThread;

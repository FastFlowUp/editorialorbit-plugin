/**
 * Comments anchored to text in the Write tab (M1-T81, EO-WF-025; SCR-WF-05 floating toolbar
 * "Comment", SCR-WF-02 Comments).
 *
 * useInlineComments() gives the editor its `comments` prop and the tab its dialog:
 *
 * - Select text › Comment (or Ctrl/⌘+Alt+M) opens "Comment on this text" with the quote and the
 *   comment composer (@mentions of people who can view the task, 1–5,000 characters).
 * - Send posts `POST /tasks/{id}/comments` with `anchor {mark_id, quote, version}`, then puts
 *   the `eoComment` mark on the passage and saves at once. If the post fails the composer
 *   keeps the text and the text isn't marked.
 * - Open anchors (`GET /tasks/{id}/comments?anchored=1&resolved=0`, then whatever the
 *   Comments panel knows) are highlighted; clicking one opens its thread in the panel.
 * - "Show in text" in the panel selects the passage here.
 * - The mark IDs in the text are shared on every change, so the panel can say "Text removed".
 *
 * Commenting needs an editable canvas: the mark is part of the text, and only the person
 * editing can save it. Readers still see the highlights and open the threads.
 */
import {
	Suspense,
	lazy,
	useCallback,
	useEffect,
	useMemo,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Dialog, Skeleton, useToast } from '@editorialorbit/ui';
import { errorMessage } from '../../common/api';
import {
	anchorIdsOf,
	anchorStore,
	newMarkId,
	openAnchorsOf,
} from '../../common/comments/anchors';
import {
	MENTION_MIN_SEARCH,
	mentionOptions,
} from '../../common/comments/comments-state';

const CommentComposer = lazy( () =>
	import(
		/* webpackChunkName: "comments-thread" */ '../../common/comments/CommentThreadChunk'
	).then( ( module ) => ( { default: module.CommentComposer } ) )
);

/** Pages of anchored comments read for the highlights (100 each). */
const MAX_PAGES = 5;

/**
 * "Comment on this text": the quote and the composer.
 *
 * @param {Object}   props
 * @param {Object}   props.draft         `{from, to, quote}` or null (closed).
 * @param {Function} props.onClose       Close without commenting.
 * @param {Function} props.onSubmit      `( body ) => Promise` (rejects to keep the text).
 * @param {Function} props.mentionSource People who can view the task.
 * @return {Element} The dialog.
 */
export function InlineCommentDialog( {
	draft,
	onClose,
	onSubmit,
	mentionSource,
} ) {
	return (
		<Dialog
			open={ Boolean( draft ) }
			onOpenChange={ ( next ) => ! next && onClose() }
			size="md"
			title={ __( 'Comment on this text', 'editorialorbit' ) }
			className="eo-inline-comment"
		>
			{ draft && (
				<>
					<blockquote className="eo-inline-comment__quote">
						{ draft.quote }
					</blockquote>
					<Suspense
						fallback={
							<Skeleton
								width="100%"
								height={ 80 }
								label={ __(
									'Loading the comment box…',
									'editorialorbit'
								) }
							/>
						}
					>
						<CommentComposer
							focusOnMount
							maxLength={ 5000 }
							mentionSource={ mentionSource }
							placeholder={ __(
								'What do you want to say about this text? Type @ to mention someone.',
								'editorialorbit'
							) }
							submitLabel={ __( 'Comment', 'editorialorbit' ) }
							onSubmit={ ( body ) => onSubmit( body ) }
						/>
					</Suspense>
				</>
			) }
		</Dialog>
	);
}

/**
 * @param {Object}   options
 * @param {number}   options.taskId           Task.
 * @param {Function} options.api              Fetcher from createApi().
 * @param {Object}   options.editorApi        Ref to the editor's onReady() API.
 * @param {Object}   options.saver            Ref to the autosaver.
 * @param {boolean}  options.editable         The canvas can be edited (Comment is offered).
 * @param {boolean}  options.ready            The text is loaded.
 * @param {Function} [options.onShowComments] Open the Comments panel.
 * @return {{comments: Object, dialog: Element, track: Function}} Editor prop, dialog, and
 *         `track( doc )` to call with every doc the canvas shows.
 */
export function useInlineComments( {
	taskId,
	api,
	editorApi,
	saver,
	editable,
	ready,
	onShowComments,
} ) {
	const toast = useToast();
	const store = useMemo( () => anchorStore( taskId ), [ taskId ] );
	const [ anchors, setAnchors ] = useState( () => store.getState() );
	const [ draft, setDraft ] = useState( null );

	useEffect( () => {
		setAnchors( store.getState() );
		return store.subscribe( ( state, event ) => {
			setAnchors( state );
			if (
				event.type === 'focus' &&
				event.from === 'panel' &&
				event.markId
			) {
				const found = editorApi.current?.revealAnchor?.( event.markId );
				if ( found === false ) {
					toast.show( {
						variant: 'info',
						message: __(
							'That text was removed. The comment keeps the quote.',
							'editorialorbit'
						),
					} );
				}
			}
		} );
	}, [ store, editorApi, toast ] );

	// The open anchors, for the highlights, until the Comments panel loads everything.
	useEffect( () => {
		if ( ! ready ) {
			return;
		}
		const controller = new AbortController();
		( async () => {
			try {
				let all = [];
				for ( let page = 1; page <= MAX_PAGES; page++ ) {
					const result = await api.list(
						`/tasks/${ taskId }/comments`,
						{
							query: {
								anchored: 1,
								resolved: 0,
								page,
								per_page: 100,
							},
							signal: controller.signal,
						}
					);
					all = all.concat( result.data );
					if ( page >= result.totalPages ) {
						break;
					}
				}
				if ( ! controller.signal.aborted ) {
					store.setOpen( openAnchorsOf( all ) );
				}
			} catch {
				// No highlights; the Comments panel still lists the comments.
			}
		} )();
		return () => controller.abort();
	}, [ ready, api, taskId, store ] );

	const track = useCallback(
		( doc ) => store.setPresent( anchorIdsOf( doc ) ),
		[ store ]
	);

	const mentionSource = useCallback(
		async ( query, signal ) => {
			const search = String( query || '' ).trim();
			if ( search.length < MENTION_MIN_SEARCH ) {
				return [];
			}
			const people = await api( '/users', {
				query: {
					search,
					can: 'view_task',
					task_id: taskId,
					per_page: 20,
				},
				signal,
			} );
			return mentionOptions( people );
		},
		[ api, taskId ]
	);

	const submit = useCallback(
		async ( body ) => {
			const anchor = draft;
			if ( ! anchor ) {
				return;
			}
			const markId = newMarkId();
			let saved;
			try {
				saved = await api( `/tasks/${ taskId }/comments`, {
					method: 'POST',
					data: {
						body,
						anchor: {
							mark_id: markId,
							quote: anchor.quote,
							version:
								Number( saver.current?.status()?.version ) || 0,
						},
					},
				} );
			} catch ( caught ) {
				toast.show( {
					variant: 'error',
					message: errorMessage(
						caught,
						__( 'Couldn’t send your comment.', 'editorialorbit' )
					),
				} );
				throw caught;
			}
			const marked = editorApi.current?.addCommentMark?.(
				anchor,
				markId
			);
			if ( marked ) {
				saver.current?.saveNow();
			}
			setDraft( null );
			store.added( saved );
			onShowComments?.();
		},
		[ api, taskId, draft, editorApi, saver, store, toast, onShowComments ]
	);

	const comments = useMemo(
		() => ( {
			open: [ ...anchors.open.keys() ],
			active: anchors.active,
			onComment: editable ? ( anchor ) => setDraft( anchor ) : undefined,
			onAnchorClick: ( markId ) => {
				store.focus( markId, 'editor' );
				onShowComments?.();
			},
			onAnchorFocus: ( markId ) => store.focus( markId, 'editor' ),
		} ),
		[ anchors, editable, store, onShowComments ]
	);

	const dialog = (
		<InlineCommentDialog
			draft={ draft }
			onClose={ () => setDraft( null ) }
			onSubmit={ submit }
			mentionSource={ mentionSource }
		/>
	);

	return { comments, dialog, track };
}

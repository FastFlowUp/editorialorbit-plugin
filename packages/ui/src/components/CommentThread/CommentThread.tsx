/**
 * CommentThread, Comment and CommentComposer (components/comment-thread.md): one
 * conversation: task comments in the right panel (`feed`), a comment anchored to text
 * (`thread`, with its quote and Resolve), campaign comments, the comment that comes with
 * "Ask for changes" (`inline-request`), and folded resolved threads (`resolved`).
 *
 * It reads the comment API shape as it comes (rest-api.md `GET /tasks/{id}/comments`,
 * R84): `body` holds `@[user:ID]` mention tokens (for the edit box), `body_html` is the
 * server-sanitised HTML (wp_kses) that is shown, `replies[]` are nested one level,
 * a `deleted` comment with replies is a stub, and `can.edit` / `can.delete` decide the
 * ⋯ menu; Edit also closes 15 minutes after posting (the server's edit window).
 *
 * Typing `@` in the composer opens the mention field: a people Combobox fed by
 * `mentionSource`; the chosen name is inserted as "@Priya Raman" and sent as
 * `@[user:42]`. `Ctrl`/`⌘` + `Enter` sends; sending is optimistic (60% with "Sending…");
 * a failed send keeps the text and says "Couldn't send. Try again" (assertive).
 */
import { forwardRef, useEffect, useRef, useState } from 'react';
import type {
	FormEvent,
	HTMLAttributes,
	KeyboardEvent,
	ReactNode,
} from 'react';
import {
	Avatar,
	Badge,
	Button,
	Combobox,
	IconButton,
	IconMore,
	Menu,
	Skeleton,
	Textarea,
	Tooltip,
	formatMessage,
	useAnnounce,
	useConfirm,
	useDateAdapter,
	useMessages,
} from '@editorialorbit/ui';
import type {
	ComboboxLoader,
	ComboboxOption,
	DateAdapter,
	MenuEntry,
	OrbitMessages,
} from '@editorialorbit/ui';
import { cx } from '../../internal/cx';
import './CommentThread.css';

/** An account (`id`, `name`, `avatar`) or an imported or erased author (`label`). */
export interface CommentAuthor {
	id?: number;
	name?: string;
	avatar?: string;
	label?: string;
}

/** One comment as `GET /tasks/{id}/comments` returns it. */
export interface CommentData {
	id: number | string;
	parent_id?: number | string | null;
	author: CommentAuthor | null;
	/** Stored text with `@[user:ID]` mention tokens. */
	body: string;
	/** Server-sanitised HTML (wp_kses, mention markup); shown when present. */
	body_html?: string;
	/** `comment`, `request_changes`, `send_back`, `skip`, `override`, `reopen`. */
	kind?: string;
	mentions?: number[];
	created_at: string;
	edited_at?: string | null;
	deleted?: boolean;
	can?: { edit?: boolean; delete?: boolean };
	/** Top-level comments only: replies, one level. */
	replies?: CommentData[];
	/** Written through an agent (R54b): shows a "by agent" tag in text. */
	by_agent?: boolean;
}

export type CommentThreadVariant =
	| 'thread'
	| 'feed'
	| 'inline-request'
	| 'resolved';

export type CommentSubmit = (
	body: string,
	mentions: string[],
	parentId?: number | string
) => Promise< void >;

export interface CommentThreadProps
	extends Omit< HTMLAttributes< HTMLDivElement >, 'onSubmit' > {
	comments: CommentData[];
	/** The anchored text of an inline comment. */
	quote?: string;
	variant?: CommentThreadVariant;
	/** Sends a comment (`parentId` for a reply); reject to keep the text with an error. */
	onSubmit?: CommentSubmit;
	/** Saves an edit (author, within 15 minutes). */
	onEdit?: (
		comment: CommentData,
		body: string,
		mentions: string[]
	) => Promise< void >;
	/** Deletes after the person confirms. */
	onDelete?: ( comment: CommentData ) => void | Promise< void >;
	/** Adds "Copy link" to the ⋯ menu. */
	onCopyLink?: ( comment: CommentData ) => void;
	onResolve?: () => void;
	onReopen?: () => void;
	/** `resolved`: who resolved it ("Resolved by Daniel · Show"). */
	resolvedBy?: string;
	/** People (and teams) for @mentions: `(query, signal) => Promise<ComboboxOption[]>`. */
	mentionSource?: ComboboxLoader;
	/** "Ask for changes" needs a comment. */
	required?: boolean;
	minLength?: number;
	maxLength?: number;
	/** No composer and no menus ("Read only"). */
	readOnly?: boolean;
	/** Anchored thread focused from the editor: amber ring. */
	active?: boolean;
	/** Loading: two skeleton comments. */
	busy?: boolean;
	/** Composer placeholder; "Reply…" (or "What needs to change?" for inline-request). */
	placeholder?: string;
	/** The send button; "Send" (inline-request: "Ask for changes"). */
	submitLabel?: string;
	/** Appended to `eo-comment-thread`; the ref is forwarded to the root. */
	className?: string;
}

const EDIT_WINDOW_MS = 15 * 60 * 1000;
const MENTION_TOKEN = /@\[user:(\d+)\]/g;

const authorName = ( author: CommentAuthor | null, messages: OrbitMessages ) =>
	author?.name ?? author?.label ?? messages.commentDeletedUser;

/** "2 hours ago", "Just now"; older than a week: the date. */
export function relativeTime(
	value: string,
	dates: DateAdapter,
	messages: OrbitMessages,
	now = Date.now()
): string {
	const seconds = Math.round( ( new Date( value ).getTime() - now ) / 1000 );
	const abs = Math.abs( seconds );
	if ( abs < 60 ) {
		return messages.justNow;
	}
	if ( abs >= 7 * 86400 ) {
		return dates.format( value );
	}
	const format = new Intl.RelativeTimeFormat( dates.locale, {
		numeric: 'auto',
	} );
	if ( abs < 3600 ) {
		return format.format( Math.round( seconds / 60 ), 'minute' );
	}
	if ( abs < 86400 ) {
		return format.format( Math.round( seconds / 3600 ), 'hour' );
	}
	return format.format( Math.round( seconds / 86400 ), 'day' );
}

/** Mentioned people's names from the server's markup, by user ID. */
function mentionNames( html: string | undefined ): Map< string, string > {
	const names = new Map< string, string >();
	if ( ! html || typeof DOMParser === 'undefined' ) {
		return names;
	}
	new DOMParser()
		.parseFromString( html, 'text/html' )
		.querySelectorAll( '.eo-mention[data-user-id]' )
		.forEach( ( node ) =>
			names.set(
				node.getAttribute( 'data-user-id' ) as string,
				( node.textContent ?? '' ).replace( /^@/, '' )
			)
		);
	return names;
}

/** Stored body → the text in the edit box ("@Priya Raman"), with the names it used. */
export function bodyToText(
	body: string,
	html?: string
): { text: string; people: Map< string, string > } {
	const names = mentionNames( html );
	const people = new Map< string, string >();
	const text = body.replace( MENTION_TOKEN, ( token, id: string ) => {
		const name = names.get( id );
		if ( ! name ) {
			return token;
		}
		people.set( name, id );
		return `@${ name }`;
	} );
	return { text, people };
}

/** The edit box's text → the stored body with `@[user:ID]` tokens, and the IDs. */
export function textToBody(
	text: string,
	people: Map< string, string >
): { body: string; mentions: string[] } {
	let body = text.trim();
	const mentions: string[] = [];
	// Longest names first, so "Priya Raman" wins over "Priya".
	[ ...people.keys() ]
		.sort( ( a, b ) => b.length - a.length )
		.forEach( ( name ) => {
			const id = people.get( name ) as string;
			const token = `@[user:${ id }]`;
			const next = body.split( `@${ name }` ).join( token );
			if ( next !== body && ! mentions.includes( id ) ) {
				mentions.push( id );
			}
			body = next;
		} );
	return { body, mentions };
}

export interface CommentComposerProps {
	onSubmit: ( body: string, mentions: string[] ) => Promise< void >;
	mentionSource?: ComboboxLoader;
	placeholder?: string;
	submitLabel?: string;
	required?: boolean;
	minLength?: number;
	maxLength?: number;
	/** Starting text (editing), with the people it mentions. */
	initialText?: string;
	initialPeople?: Map< string, string >;
	onCancel?: () => void;
	focusOnMount?: boolean;
	/** Optimistic preview while sending (the feed shows it). */
	onSending?: ( text: string | null ) => void;
	className?: string;
}

/** The auto-growing textarea with @mentions, Send and (when editing) Cancel. */
export function CommentComposer( {
	onSubmit,
	mentionSource,
	placeholder,
	submitLabel,
	required = false,
	minLength = 1,
	maxLength = 5000,
	initialText = '',
	initialPeople,
	onCancel,
	focusOnMount = false,
	onSending,
	className,
}: CommentComposerProps ) {
	const messages = useMessages();
	const announce = useAnnounce();
	const [ text, setText ] = useState( initialText );
	const [ sending, setSending ] = useState( false );
	const [ failed, setFailed ] = useState( false );
	const [ mentionAt, setMentionAt ] = useState< number | null >( null );
	const people = useRef( new Map( initialPeople ) );
	const labels = useRef( new Map< string, string >() );
	const textarea = useRef< HTMLTextAreaElement | null >( null );
	const mentionInput = useRef< HTMLInputElement | null >( null );
	const length = text.trim().length;
	const tooShort = length < Math.max( minLength, required ? 1 : 0 );

	useEffect( () => {
		if ( focusOnMount ) {
			textarea.current?.focus();
		}
	}, [ focusOnMount ] );

	const mentioning = mentionAt !== null;
	useEffect( () => {
		if ( mentioning ) {
			mentionInput.current?.focus();
		}
	}, [ mentioning ] );

	const send = ( event?: FormEvent ) => {
		event?.preventDefault();
		if ( sending || tooShort || length > maxLength ) {
			return;
		}
		const { body, mentions } = textToBody( text, people.current );
		setSending( true );
		setFailed( false );
		onSending?.( text.trim() );
		onSubmit( body, mentions ).then(
			() => {
				setSending( false );
				onSending?.( null );
				setText( '' );
				people.current.clear();
			},
			() => {
				setSending( false );
				onSending?.( null );
				setFailed( true );
				announce( messages.commentSendFailed, 'assertive' );
			}
		);
	};

	const handleKeyDown = ( event: KeyboardEvent< HTMLTextAreaElement > ) => {
		if ( event.key === 'Enter' && ( event.ctrlKey || event.metaKey ) ) {
			event.preventDefault();
			send();
		} else if ( event.key === 'Escape' && onCancel ) {
			event.preventDefault();
			onCancel();
		}
	};

	const handleChange = ( next: string ) => {
		const element = textarea.current;
		const caret = element?.selectionStart ?? next.length;
		// "@" typed at the start or after a space opens the mention field.
		if (
			mentionSource &&
			next.length === text.length + 1 &&
			next[ caret - 1 ] === '@' &&
			( caret === 1 || /\s/.test( next[ caret - 2 ] ) )
		) {
			setMentionAt( caret - 1 );
		}
		setText( next );
	};

	const loader: ComboboxLoader | undefined = mentionSource
		? ( query, signal ) =>
				mentionSource( query, signal ).then( ( list ) => {
					list.forEach( ( option: ComboboxOption ) =>
						labels.current.set( option.value, option.label )
					);
					return list;
				} )
		: undefined;

	const closeMention = () => {
		setMentionAt( null );
		textarea.current?.focus();
	};

	const insertMention = ( id: string ) => {
		const name = labels.current.get( id );
		if ( mentionAt === null || ! name ) {
			closeMention();
			return;
		}
		people.current.set( name, id );
		const before = text.slice( 0, mentionAt );
		const after = text.slice( mentionAt + 1 );
		const inserted = `@${ name } `;
		setText( before + inserted + after );
		setMentionAt( null );
		const caret = before.length + inserted.length;
		setTimeout( () => {
			textarea.current?.focus();
			textarea.current?.setSelectionRange( caret, caret );
		}, 0 );
	};

	return (
		<form
			className={ cx( 'eo-comment-composer', className ) }
			onSubmit={ send }
			noValidate
		>
			<Textarea
				ref={ textarea }
				variant="comment"
				className="eo-comment-composer__input"
				aria-label={ placeholder ?? messages.commentReply }
				placeholder={ placeholder ?? messages.commentReply }
				value={ text }
				onChange={ handleChange }
				onKeyDown={ handleKeyDown }
				maxLength={ maxLength }
				aria-required={ required || undefined }
				invalid={ failed }
				readOnly={ sending }
			/>
			{ mentionAt !== null && loader && (
				<Combobox
					ref={ mentionInput }
					size="sm"
					variant="people"
					className="eo-comment-composer__mention"
					aria-label={ messages.commentMention }
					placeholder={ messages.commentMention }
					options={ loader }
					value=""
					onChange={ ( id ) => insertMention( id as string ) }
					onKeyDown={ ( event ) => {
						if ( event.key === 'Escape' ) {
							event.preventDefault();
							closeMention();
						}
					} }
					onBlur={ ( event ) => {
						if (
							! event.relatedTarget ||
							! ( event.relatedTarget as HTMLElement ).closest(
								'.eo-combobox__list'
							)
						) {
							setMentionAt( null );
						}
					} }
				/>
			) }
			{ failed && (
				<p className="eo-comment-composer__error" role="alert">
					{ messages.commentSendFailedShort }{ ' ' }
					<Button variant="link" size="sm" onClick={ () => send() }>
						{ messages.tryAgain }
					</Button>
				</p>
			) }
			<div className="eo-comment-composer__actions">
				{ onCancel && (
					<Button variant="tertiary" size="sm" onClick={ onCancel }>
						{ messages.cancel }
					</Button>
				) }
				<Button
					type="submit"
					size="sm"
					loading={ sending }
					disabled={ tooShort }
				>
					{ submitLabel ?? messages.commentSend }
				</Button>
			</div>
		</form>
	);
}

export interface CommentProps
	extends Omit< HTMLAttributes< HTMLElement >, 'id' > {
	comment: CommentData;
	/** Comment menu actions and the composer used for editing. */
	onEdit?: CommentThreadProps[ 'onEdit' ];
	onDelete?: CommentThreadProps[ 'onDelete' ];
	onCopyLink?: CommentThreadProps[ 'onCopyLink' ];
	mentionSource?: ComboboxLoader;
	readOnly?: boolean;
	/** Optimistic: "Sending…" at 60%. */
	pending?: boolean;
	/** Under the body: replies and the reply composer. */
	children?: ReactNode;
	/** Feed position (`aria-posinset`/`aria-setsize`). */
	position?: { index: number; total: number };
}

/** One comment: author, time, ⋯ menu, body; a deleted comment with replies is a stub. */
export const Comment = forwardRef< HTMLElement, CommentProps >(
	function Comment(
		{
			comment,
			onEdit,
			onDelete,
			onCopyLink,
			mentionSource,
			readOnly = false,
			pending = false,
			children,
			position,
			className,
			...rest
		},
		ref
	) {
		const messages = useMessages();
		const dates = useDateAdapter();
		const confirm = useConfirm();
		const [ editing, setEditing ] = useState( false );
		const name = authorName( comment.author, messages );
		const when = relativeTime( comment.created_at, dates, messages );
		const label = comment.deleted
			? messages.commentDeleted
			: `${ name }, ${ when }`;
		const posted = new Date( comment.created_at ).getTime();
		const canEdit =
			! readOnly &&
			! comment.deleted &&
			!! onEdit &&
			!! comment.can?.edit &&
			Date.now() - posted < EDIT_WINDOW_MS;
		const canDelete =
			! readOnly &&
			! comment.deleted &&
			!! onDelete &&
			!! comment.can?.delete;

		const items: MenuEntry[] = [];
		if ( canEdit ) {
			items.push( {
				label: messages.commentEdit,
				onSelect: () => setEditing( true ),
			} );
		}
		if ( onCopyLink && ! comment.deleted ) {
			items.push( {
				label: messages.commentCopyLink,
				onSelect: () => onCopyLink( comment ),
			} );
		}
		if ( canDelete ) {
			if ( items.length ) {
				items.push( 'separator' );
			}
			items.push( {
				label: messages.commentDelete,
				tone: 'danger',
				onSelect: async () => {
					if (
						await confirm( {
							title: messages.commentDeleteConfirm,
							confirmLabel: messages.commentDelete,
							tone: 'danger',
						} )
					) {
						await onDelete?.( comment );
					}
				},
			} );
		}

		const { text: editText, people } = editing
			? bodyToText( comment.body, comment.body_html )
			: { text: '', people: undefined };

		let body: ReactNode;
		if ( editing && onEdit ) {
			body = (
				<CommentComposer
					focusOnMount
					initialText={ editText }
					initialPeople={ people }
					mentionSource={ mentionSource }
					submitLabel={ messages.commentSave }
					onCancel={ () => setEditing( false ) }
					onSubmit={ ( next, mentions ) =>
						onEdit( comment, next, mentions ).then( () =>
							setEditing( false )
						)
					}
				/>
			);
		} else if ( comment.body_html ) {
			body = (
				<div
					className="eo-comment__body"
					// The server sanitises it (wp_kses with the comment allow-list, R84).
					// eslint-disable-next-line react/no-danger
					dangerouslySetInnerHTML={ { __html: comment.body_html } }
				/>
			);
		} else {
			body = <p className="eo-comment__body">{ comment.body }</p>;
		}

		return (
			<article
				ref={ ref }
				className={ cx(
					'eo-comment',
					comment.deleted && 'eo-comment--deleted',
					pending && 'eo-comment--pending',
					className
				) }
				aria-label={ label }
				aria-posinset={ position ? position.index : undefined }
				aria-setsize={ position ? position.total : undefined }
				aria-busy={ pending || undefined }
				data-comment-id={ comment.id }
				{ ...rest }
			>
				{ comment.deleted ? (
					<p className="eo-comment__stub">
						{ messages.commentDeleted }
					</p>
				) : (
					<>
						<Avatar
							className="eo-comment__avatar"
							name={ name }
							id={ comment.author?.id ?? name }
							src={ comment.author?.avatar }
							size="md"
							decorative
						/>
						<div className="eo-comment__main">
							<div className="eo-comment__byline">
								<span className="eo-comment__author">
									{ name }
								</span>
								{ comment.by_agent && (
									<Badge variant="agent">
										{ messages.commentByAgent }
									</Badge>
								) }
								<Tooltip
									kind="description"
									content={ dates.format(
										comment.created_at,
										'datetime'
									) }
								>
									<time
										className="eo-comment__time"
										dateTime={ comment.created_at }
									>
										{ pending
											? messages.commentSending
											: when }
									</time>
								</Tooltip>
								{ comment.edited_at && ! pending && (
									<span className="eo-comment__edited">
										{ messages.commentEdited }
									</span>
								) }
								{ items.length > 0 && ! editing && (
									<Menu
										placement="bottom-end"
										items={ items }
										trigger={
											<IconButton
												className="eo-comment__menu"
												icon={ IconMore }
												label={ messages.moreActions }
												size="sm"
											/>
										}
									/>
								) }
							</div>
							{ body }
						</div>
					</>
				) }
				{ children }
			</article>
		);
	}
);

export const CommentThread = forwardRef< HTMLDivElement, CommentThreadProps >(
	function CommentThread(
		{
			comments,
			quote,
			variant = 'thread',
			onSubmit,
			onEdit,
			onDelete,
			onCopyLink,
			onResolve,
			onReopen,
			resolvedBy,
			mentionSource,
			required,
			minLength,
			maxLength,
			readOnly = false,
			active = false,
			busy = false,
			placeholder,
			submitLabel,
			className,
			...rest
		},
		ref
	) {
		const messages = useMessages();
		const announce = useAnnounce();
		const [ shown, setShown ] = useState( false );
		const [ replyTo, setReplyTo ] = useState< number | string | null >(
			null
		);
		const [ sending, setSending ] = useState< {
			text: string;
			parentId?: number | string;
		} | null >( null );

		// New comments from others are announced politely.
		const count = comments.reduce(
			( total, comment ) => total + 1 + ( comment.replies?.length ?? 0 ),
			0
		);
		const lastCount = useRef( count );
		useEffect( () => {
			if ( count > lastCount.current ) {
				announce( messages.commentAdded, 'polite' );
			}
			lastCount.current = count;
		}, [ count, announce, messages ] );

		const feed = variant === 'feed';
		const request = variant === 'inline-request';
		const root = comments[ 0 ];
		const canWrite = !! onSubmit && ! readOnly;

		const pendingComment = ( parentId?: number | string ) =>
			sending && sending.parentId === parentId ? (
				<Comment
					pending
					comment={ {
						id: 'sending',
						author: { label: messages.commentYou },
						body: sending.text,
						created_at: new Date().toISOString(),
					} }
				/>
			) : null;

		const composer = (
			parentId?: number | string,
			extra?: Partial< CommentComposerProps >
		) =>
			canWrite ? (
				<CommentComposer
					mentionSource={ mentionSource }
					required={ required ?? request }
					minLength={ minLength }
					maxLength={ maxLength }
					placeholder={
						placeholder ??
						( request
							? messages.commentRequestPlaceholder
							: undefined )
					}
					submitLabel={ submitLabel }
					onSending={ ( text ) =>
						setSending( text === null ? null : { text, parentId } )
					}
					onSubmit={ ( body, mentions ) =>
						( onSubmit as CommentSubmit )(
							body,
							mentions,
							parentId
						)
					}
					{ ...extra }
				/>
			) : null;

		const commentProps = {
			onEdit,
			onDelete,
			onCopyLink,
			mentionSource,
			readOnly,
		};

		const classes = cx(
			'eo-comment-thread',
			`eo-comment-thread--${ variant }`,
			active && 'eo-comment-thread--active',
			className
		);

		if ( variant === 'resolved' && ! shown ) {
			return (
				<div ref={ ref } className={ classes } { ...rest }>
					<p className="eo-comment-thread__folded">
						{ resolvedBy
							? formatMessage( messages.commentResolvedBy, {
									name: resolvedBy,
							  } )
							: messages.commentResolved }
						{ ' · ' }
						<Button
							variant="link"
							size="sm"
							aria-expanded={ false }
							onClick={ () => setShown( true ) }
						>
							{ messages.commentShow }
						</Button>
					</p>
				</div>
			);
		}

		if ( busy ) {
			return (
				<div
					ref={ ref }
					className={ classes }
					aria-busy="true"
					{ ...rest }
				>
					<span className="eo-visually-hidden">
						{ messages.loading }
					</span>
					{ [ 0, 1 ].map( ( row ) => (
						<div
							className="eo-comment eo-comment--skeleton"
							key={ row }
						>
							<Skeleton variant="circle" width={ 24 } />
							<div className="eo-comment__main">
								<Skeleton width="40%" />
								<Skeleton width={ row ? '60%' : '85%' } />
							</div>
						</div>
					) ) }
				</div>
			);
		}

		if ( request ) {
			return (
				<div ref={ ref } className={ classes } { ...rest }>
					{ composer( undefined, { focusOnMount: true } ) }
				</div>
			);
		}

		if ( feed ) {
			return (
				<div ref={ ref } className={ classes } { ...rest }>
					{ comments.length === 0 && ! sending ? (
						<p className="eo-comment-thread__empty">
							{ messages.commentNone }
						</p>
					) : (
						<div
							role="feed"
							aria-label={ messages.comments }
							aria-busy={ !! sending || undefined }
							className="eo-comment-thread__feed"
						>
							{ comments.map( ( comment, index ) => (
								<Comment
									key={ comment.id }
									comment={ comment }
									position={ {
										index: index + 1,
										total: comments.length,
									} }
									{ ...commentProps }
								>
									{ ( comment.replies?.length ||
										replyTo === comment.id ||
										sending?.parentId === comment.id ) && (
										<div className="eo-comment__replies">
											{ comment.replies?.map(
												( reply ) => (
													<Comment
														key={ reply.id }
														comment={ reply }
														{ ...commentProps }
													/>
												)
											) }
											{ pendingComment( comment.id ) }
											{ replyTo === comment.id &&
												composer( comment.id, {
													focusOnMount: true,
													onCancel: () =>
														setReplyTo( null ),
												} ) }
										</div>
									) }
									{ canWrite &&
										! comment.deleted &&
										replyTo !== comment.id && (
											<Button
												variant="link"
												size="sm"
												className="eo-comment__reply"
												onClick={ () =>
													setReplyTo( comment.id )
												}
											>
												{ messages.commentReplyAction }
											</Button>
										) }
								</Comment>
							) ) }
							{ pendingComment( undefined ) }
						</div>
					) }
					{ composer() }
					{ readOnly && (
						<p className="eo-comment-thread__read-only">
							{ messages.commentReadOnly }
						</p>
					) }
				</div>
			);
		}

		// thread and an unfolded resolved thread: the root, its replies, Reply and Resolve.
		const all = root ? [ root, ...( root.replies ?? [] ) ] : [];
		return (
			<div ref={ ref } className={ classes } { ...rest }>
				{ quote && (
					<blockquote className="eo-comment-thread__quote">
						{ quote }
					</blockquote>
				) }
				<div className="eo-comment-thread__comments">
					{ all.map( ( comment ) => (
						<Comment
							key={ comment.id }
							comment={ comment }
							{ ...commentProps }
							readOnly={ readOnly || variant === 'resolved' }
						/>
					) ) }
					{ pendingComment( root?.id ) }
				</div>
				{ variant === 'resolved' ? (
					<div className="eo-comment-thread__footer">
						<Button
							variant="link"
							size="sm"
							aria-expanded
							onClick={ () => setShown( false ) }
						>
							{ messages.commentHide }
						</Button>
						{ onReopen && ! readOnly && (
							<Button size="sm" onClick={ onReopen }>
								{ messages.commentReopen }
							</Button>
						) }
					</div>
				) : (
					( canWrite || onResolve ) && (
						<div className="eo-comment-thread__footer">
							{ composer( root?.id, {
								className: 'eo-comment-composer--inline',
							} ) }
							{ onResolve && ! readOnly && (
								<Button size="sm" onClick={ onResolve }>
									{ messages.commentResolve }
								</Button>
							) }
						</div>
					)
				) }
				{ readOnly && (
					<p className="eo-comment-thread__read-only">
						{ messages.commentReadOnly }
					</p>
				) }
			</div>
		);
	}
);

/**
 * Suggested edits in the Write tab (M1-T82, EO-WF-026; SCR-WF-05 toolbar "Editing ▾ /
 * Suggesting").
 *
 * useSuggestions() gives the editor its `suggestions` prop, the tab its notices and the
 * Suggestions panel its list:
 *
 * - The toolbar's mode menu switches between Editing and Suggesting (remembered per person on
 *   this device). While suggesting, typing and deleting become suggestions with the person's
 *   name and time (hover a suggestion, or see it in the panel).
 * - The panel lists every open suggestion in reading order: Accept or Reject one, or Accept all
 *   / Reject all. The decision is applied in the text and saved at once
 *   (`PUT /tasks/{id}/content`), then recorded with `POST /tasks/{id}/content/suggestions/decisions`
 *   (activity `suggestion.accepted` / `suggestion.rejected`).
 * - While suggestions are open the tab says "N suggestions are still open": the post gets the
 *   text without them until they're accepted (ContentSync). The count is shared with the task
 *   page, which asks before Submit (useSubmitSuggestionsCheck()).
 *
 * Accepting and rejecting need an editable canvas (task edit rights, `edit_post` and the edit
 * lock): the decision changes the text.
 */
import { useCallback, useMemo, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Avatar,
	Button,
	Dialog,
	EmptyState,
	useDateAdapter,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage } from '../../common/api';
import { suggestionsOf } from '../../editor/suggestion-list';

/** Longest text sent with a decision (the server keeps 200 characters). */
const MAX_TEXT = 200;

const live = new Map();

/**
 * The open suggestions the Write tab shows now for a task, or undefined when it isn't open.
 *
 * @param {number} taskId Task.
 * @return {number|undefined} Count.
 */
export function liveOpenSuggestions( taskId ) {
	return live.get( Number( taskId ) );
}

/**
 * "2 suggestions are still open".
 *
 * @param {number} count Open suggestions.
 * @return {string} Text.
 */
export function stillOpenText( count ) {
	return sprintf(
		/* translators: %d: number of open suggestions. */
		_n(
			'%d suggestion is still open',
			'%d suggestions are still open',
			count,
			'editorialorbit'
		),
		count
	);
}

/**
 * The decisions body: one per suggestion, with its kind and a short text for History.
 *
 * @param {Array}  list     suggestionsOf().
 * @param {string} decision `accept` or `reject`.
 * @return {Array} `[{mark_id, decision, kind, text}]`.
 */
export function decisionsFor( list, decision ) {
	return list.map( ( item ) => ( {
		mark_id: item.mark_id,
		decision,
		kind: item.kind,
		text: String( item.text || '' ).slice( 0, MAX_TEXT ),
	} ) );
}

function modeKey( userId ) {
	return `eorb_editor_mode_${ userId || 0 }`;
}

function readMode( userId ) {
	try {
		return window.localStorage.getItem( modeKey( userId ) ) === 'suggesting'
			? 'suggesting'
			: 'editing';
	} catch {
		return 'editing';
	}
}

function writeMode( userId, mode ) {
	try {
		window.localStorage.setItem( modeKey( userId ), mode );
	} catch {
		// Not remembered; the mode still applies now.
	}
}

/**
 * @param {Object}   options
 * @param {number}   options.taskId        Task.
 * @param {Function} options.api           Fetcher from createApi().
 * @param {Object}   options.editorApi     Ref to the editor's onReady() API.
 * @param {Object}   options.saver         Ref to the autosaver.
 * @param {boolean}  options.editable      The canvas can be edited.
 * @param {Object}   options.boot          Boot data (`user`).
 * @param {Object}   [options.content]     `GET /tasks/{id}/content` (`suggesters`).
 * @param {Function} [options.onShowPanel] Open the Suggestions panel.
 * @return {Object} `{editorProp, list, track, decide, focus, active, describe, personOf, busy,
 *                  suggesting, forget}`.
 */
export function useSuggestions( {
	taskId,
	api,
	editorApi,
	saver,
	editable,
	boot,
	content,
	onShowPanel,
} ) {
	const toast = useToast();
	const dates = useDateAdapter();
	const user = boot?.user || {};
	const userId = Number( user.id ?? boot?.userId ?? 0 );
	const [ mode, setModeState ] = useState( () => readMode( userId ) );
	const [ list, setList ] = useState( [] );
	const [ active, setActive ] = useState( null );
	const [ busy, setBusy ] = useState( '' );
	const listRef = useRef( list );

	const people = useMemo( () => {
		const map = new Map();
		( content?.suggesters || [] ).forEach( ( person ) =>
			map.set( Number( person.id ), person )
		);
		if ( userId ) {
			map.set( userId, {
				id: userId,
				name: user.name,
				avatar: user.avatar,
			} );
		}
		return map;
	}, [ content?.suggesters, userId, user.name, user.avatar ] );

	const track = useCallback(
		( doc ) => {
			const next = suggestionsOf( doc );
			listRef.current = next;
			setList( next );
			live.set( Number( taskId ), next.length );
		},
		[ taskId ]
	);

	const forget = useCallback(
		() => live.delete( Number( taskId ) ),
		[ taskId ]
	);

	const setMode = useCallback(
		( next ) => {
			setModeState( next );
			writeMode( userId, next );
		},
		[ userId ]
	);

	const personOf = useCallback(
		( id ) => people.get( Number( id ) ) || null,
		[ people ]
	);

	const describe = useCallback(
		( attrs, kind ) => {
			const name =
				personOf( attrs?.user_id )?.name ||
				__( 'Someone', 'editorialorbit' );
			const when = attrs?.at ? dates.format( attrs.at, 'datetime' ) : '';
			const label =
				kind === 'deletion'
					? sprintf(
							/* translators: %s: person's name. */
							__( 'Deletion suggested by %s', 'editorialorbit' ),
							name
					  )
					: sprintf(
							/* translators: %s: person's name. */
							__( 'Suggested by %s', 'editorialorbit' ),
							name
					  );
			return when ? `${ label } · ${ when }` : label;
		},
		[ personOf, dates ]
	);

	const decide = useCallback(
		async ( items, decision ) => {
			if ( ! editable || ! items.length ) {
				return;
			}
			const body = decisionsFor( items, decision );
			setBusy( items.length === 1 ? items[ 0 ].mark_id : 'all' );
			try {
				const changed = editorApi.current?.decideSuggestions?.( body );
				if ( ! changed ) {
					return;
				}
				await saver.current?.saveNow();
				const state = saver.current?.status()?.state;
				if ( state && ! [ 'saved', 'saving' ].includes( state ) ) {
					toast.show( {
						variant: 'error',
						message: __(
							'Couldn’t save the text. Your decision is kept on this device until it saves.',
							'editorialorbit'
						),
					} );
					return;
				}
				try {
					await api(
						`/tasks/${ taskId }/content/suggestions/decisions`,
						{ method: 'POST', data: { decisions: body } }
					);
				} catch ( error ) {
					toast.show( {
						variant: 'error',
						message: errorMessage(
							error,
							__(
								'The text is saved, but the decision couldn’t be added to History.',
								'editorialorbit'
							)
						),
					} );
					return;
				}
				let message;
				if ( items.length > 1 ) {
					message =
						decision === 'accept'
							? sprintf(
									/* translators: %d: number of suggestions. */
									_n(
										'Accepted %d suggestion',
										'Accepted %d suggestions',
										items.length,
										'editorialorbit'
									),
									items.length
							  )
							: sprintf(
									/* translators: %d: number of suggestions. */
									_n(
										'Rejected %d suggestion',
										'Rejected %d suggestions',
										items.length,
										'editorialorbit'
									),
									items.length
							  );
				} else {
					message =
						decision === 'accept'
							? __( 'Suggestion accepted', 'editorialorbit' )
							: __( 'Suggestion rejected', 'editorialorbit' );
				}
				toast.show( { variant: 'success', message } );
			} finally {
				setBusy( '' );
			}
		},
		[ editable, editorApi, saver, api, taskId, toast ]
	);

	const focus = useCallback(
		( markId ) => {
			setActive( markId );
			editorApi.current?.revealSuggestion?.( markId );
		},
		[ editorApi ]
	);

	const editorProp = useMemo(
		() => ( {
			mode,
			onModeChange: editable ? setMode : undefined,
			userId,
			describe,
			active,
			revision: people.size,
			onSuggestionClick: ( markId ) => {
				setActive( markId );
				onShowPanel?.();
			},
		} ),
		[
			mode,
			editable,
			setMode,
			userId,
			describe,
			active,
			people,
			onShowPanel,
		]
	);

	return {
		editorProp,
		list,
		track,
		decide,
		focus,
		active,
		describe,
		personOf,
		busy,
		suggesting: editable && mode === 'suggesting',
		forget,
	};
}

/**
 * The Suggestions panel beside the draft: every open suggestion with who and when, Accept and
 * Reject, and Accept all / Reject all.
 *
 * @param {Object}  props
 * @param {Object}  props.suggestions useSuggestions().
 * @param {boolean} props.editable    The canvas can be edited (decisions offered).
 * @return {Element} Panel body.
 */
export function SuggestionsPanel( { suggestions, editable } ) {
	const dates = useDateAdapter();
	const [ confirm, setConfirm ] = useState( null );
	if ( ! suggestions ) {
		return null;
	}
	const { list, decide, focus, active, personOf, busy } = suggestions;

	if ( ! list.length ) {
		return (
			<EmptyState
				size="inline"
				headingLevel={ 3 }
				className="eo-suggestions__empty"
				message={
					editable
						? __(
								'No suggestions. Choose Suggesting in the toolbar to suggest changes that someone accepts or rejects.',
								'editorialorbit'
						  )
						: __( 'No suggestions.', 'editorialorbit' )
				}
			/>
		);
	}

	return (
		<div className="eo-suggestions">
			<p className="eo-suggestions__count" aria-live="polite">
				{ stillOpenText( list.length ) }
			</p>
			{ editable && list.length > 1 && (
				<div className="eo-suggestions__all">
					<Button
						size="sm"
						variant="secondary"
						loading={ busy === 'all' }
						disabled={ Boolean( busy ) }
						onClick={ () => setConfirm( 'accept' ) }
					>
						{ __( 'Accept all', 'editorialorbit' ) }
					</Button>
					<Button
						size="sm"
						variant="tertiary"
						disabled={ Boolean( busy ) }
						onClick={ () => setConfirm( 'reject' ) }
					>
						{ __( 'Reject all', 'editorialorbit' ) }
					</Button>
				</div>
			) }
			<ul className="eo-suggestions__list">
				{ list.map( ( item ) => {
					const person = personOf( item.user_id );
					const key = `${ item.mark_id }:${ item.kind }`;
					return (
						<li
							key={ key }
							className="eo-suggestions__item"
							data-active={
								active === item.mark_id ? 'true' : undefined
							}
							data-kind={ item.kind }
						>
							<div className="eo-suggestions__who">
								<Avatar
									size="sm"
									decorative
									name={ person?.name || '' }
									src={ person?.avatar || undefined }
								/>
								<span className="eo-suggestions__name">
									{ person?.name ||
										__( 'Someone', 'editorialorbit' ) }
								</span>
								{ item.at && (
									<time
										className="eo-suggestions__time"
										dateTime={ item.at }
									>
										{ dates.format( item.at, 'datetime' ) }
									</time>
								) }
							</div>
							<button
								type="button"
								className="eo-suggestions__text"
								onClick={ () => focus( item.mark_id ) }
							>
								<span className="eo-suggestions__kind">
									{ item.kind === 'insertion'
										? __( 'Add', 'editorialorbit' )
										: __( 'Delete', 'editorialorbit' ) }
								</span>{ ' ' }
								{ item.kind === 'insertion' ? (
									<ins>{ item.text }</ins>
								) : (
									<del>{ item.text }</del>
								) }
							</button>
							{ editable && (
								<div className="eo-suggestions__actions">
									<Button
										size="sm"
										variant="secondary"
										loading={ busy === item.mark_id }
										disabled={ Boolean( busy ) }
										onClick={ () =>
											decide( [ item ], 'accept' )
										}
									>
										{ __( 'Accept', 'editorialorbit' ) }
									</Button>
									<Button
										size="sm"
										variant="tertiary"
										disabled={ Boolean( busy ) }
										onClick={ () =>
											decide( [ item ], 'reject' )
										}
									>
										{ __( 'Reject', 'editorialorbit' ) }
									</Button>
								</div>
							) }
						</li>
					);
				} ) }
			</ul>
			<Dialog
				open={ Boolean( confirm ) }
				onOpenChange={ ( next ) => ! next && setConfirm( null ) }
				size="sm"
				title={
					confirm === 'accept'
						? sprintf(
								/* translators: %d: number of suggestions. */
								__(
									'Accept all %d suggestions?',
									'editorialorbit'
								),
								list.length
						  )
						: sprintf(
								/* translators: %d: number of suggestions. */
								__(
									'Reject all %d suggestions?',
									'editorialorbit'
								),
								list.length
						  )
				}
				description={
					confirm === 'accept'
						? __(
								'Added text stays and deleted text goes. You can undo it in the editor.',
								'editorialorbit'
						  )
						: __(
								'Added text goes and deleted text stays. You can undo it in the editor.',
								'editorialorbit'
						  )
				}
				primaryAction={ {
					label:
						confirm === 'accept'
							? __( 'Accept all', 'editorialorbit' )
							: __( 'Reject all', 'editorialorbit' ),
					onAction: () => {
						const decision = confirm;
						setConfirm( null );
						decide( list, decision );
					},
				} }
			/>
		</div>
	);
}

/**
 * Ask before Submit while suggestions are open (EO-WF-026 AC3): the count comes from the Write
 * tab when it's open, otherwise from `GET /tasks/{id}?include[]=content`.
 *
 * @param {Object}   options
 * @param {Function} options.api    Fetcher from createApi().
 * @param {number}   options.taskId Task.
 * @return {{confirm: Function, dialog: Element}} `confirm()` resolves true to go on.
 */
export function useSubmitSuggestionsCheck( { api, taskId } ) {
	const [ open, setOpen ] = useState( 0 );
	const resolver = useRef( null );

	const settle = useCallback( ( value ) => {
		resolver.current?.( value );
		resolver.current = null;
		setOpen( 0 );
	}, [] );

	const confirm = useCallback( async () => {
		let count = liveOpenSuggestions( taskId );
		if ( count === undefined ) {
			try {
				const task = await api( `/tasks/${ taskId }`, {
					query: { include: [ 'content' ] },
				} );
				count = Number( task?.content?.open_suggestions ) || 0;
			} catch {
				count = 0;
			}
		}
		if ( ! count ) {
			return true;
		}
		return new Promise( ( resolve ) => {
			resolver.current = resolve;
			setOpen( count );
		} );
	}, [ api, taskId ] );

	const dialog = (
		<Dialog
			open={ open > 0 }
			onOpenChange={ ( next ) => ! next && settle( false ) }
			size="sm"
			title={ `${ stillOpenText( open ) }.` }
			description={ __(
				'Reviewers see them as suggestions, and the post keeps the text without them until someone accepts them.',
				'editorialorbit'
			) }
			primaryAction={ {
				label: __( 'Submit anyway', 'editorialorbit' ),
				onAction: () => settle( true ),
			} }
		/>
	);

	return { confirm, dialog };
}

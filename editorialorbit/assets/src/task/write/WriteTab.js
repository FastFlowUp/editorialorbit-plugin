/**
 * The task page's Write tab (M1-T79, EO-WF-024, SCR-WF-05): the EditorialOrbit editor with
 * the task's content, autosave and the panels beside the draft.
 *
 * - Loads `GET /tasks/{id}/content`; the editor itself (Tiptap, ProseMirror, the Orbit UI
 *   editor chunk) is the lazy `editor` chunk, so the rest of the task page never loads it.
 * - Every edit is kept on this device at once and saved with `PUT /tasks/{id}/content`
 *   2 seconds after typing stops, or at once with Ctrl/Cmd+S (editor/autosave.js). The
 *   toolbar shows Saved / Saving… / Offline / Couldn't save (Try again).
 * - `409 eorb_conflict`: autosave stops and a banner asks: keep my version (saved over the
 *   newer one on purpose) or load theirs (after a confirmation that offers to copy mine).
 *   The text is never dropped silently. A draft left on this device from an earlier visit
 *   is reopened when the server hasn't changed since, otherwise the person chooses.
 * - The save also writes the post (EO-WF-028); when that fails, "Couldn't update the post"
 *   with Try again (`POST /tasks/{id}/content/sync`).
 * - Read-only without `edit_post` (or task edit rights), for detached posts, and while
 *   someone else holds the edit lock (useEditLock(), M1-T80): "Ana is editing", with Take
 *   over. A reader's canvas follows the holder's saves; when the lock comes free (or is
 *   taken over) the latest text is loaded before typing starts. Losing the lock saves
 *   what was typed first.
 * - Comments anchored to text (M1-T81, InlineComments.js): Comment on a selection, open
 *   anchors highlighted, a click on one opens its thread in the Comments panel.
 * - Suggested edits (M1-T82, Suggestions.js): the toolbar's Editing / Suggesting menu, the
 *   Suggestions panel (Accept, Reject, all), and "N suggestions are still open" while the post
 *   keeps the text without them.
 */
import {
	Suspense,
	lazy,
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Dialog,
	Skeleton,
	useDateAdapter,
	useToast,
} from '@editorialorbit/ui';
import { errorMessage } from '../../common/api';
import { createAutosaver, draftStore } from '../../editor/autosave';
import {
	emptyDoc,
	readMinutes,
	textOf,
	validateDoc,
	wordCount,
} from '../../editor/schema';
import { contentCalls, elementCalls } from './api';
import { draftChoice, editability, toolbarSaveState } from './model';
import { briefOpenAtStart } from '../brief/model';
import { rememberBriefPanel } from '../brief/prefs';
import { briefLink } from '../url';
import { useInlineComments } from './InlineComments';
import { stillOpenText, useSuggestions } from './Suggestions';
import { writePanels } from './panels';
import { useEditLock } from './useEditLock';
import { removedCodeText, removedParamsText, withoutParams } from './seo-model';
import { useSeoAnalysis } from './seo-analysis/useSeoAnalysis';
import { WriteStrip } from './WriteStrip';
import { SheetTitle } from './SheetTitle';
import { WriteLines, setActiveEditor } from './lines';
import './write-tab.scss';

const Editor = lazy( () =>
	import( /* webpackChunkName: "editor" */ '../../editor/Editor' )
);

const CANVAS_ID = 'eo-write-canvas';

function CanvasSkeleton() {
	return (
		<div className="eo-write__skeleton" aria-busy="true">
			<Skeleton
				width="60%"
				label={ __( 'Loading the editor…', 'editorialorbit' ) }
			/>
			<Skeleton width="100%" />
			<Skeleton width="92%" />
			<Skeleton width="96%" />
			<Skeleton width="70%" />
		</div>
	);
}

/**
 * Why the canvas is read-only, as a sentence (or '' when it isn't).
 *
 * @param {string}      reason   editability().reason.
 * @param {Object}      lock     useEditLock().
 * @param {Object|null} detached `content.detached`.
 * @return {string} Text.
 */
function readOnlyText( reason, lock, detached ) {
	if ( reason === 'detached' ) {
		return detached?.by?.name
			? sprintf(
					/* translators: %s: person who moved the post to WordPress. */
					__(
						'Editing in WordPress. %s moved this post to WordPress, so EditorialOrbit doesn’t update it. This text is kept as it was.',
						'editorialorbit'
					),
					detached.by.name
			  )
			: __(
					'Editing in WordPress. This post was moved to WordPress, so EditorialOrbit doesn’t update it. This text is kept as it was.',
					'editorialorbit'
			  );
	}
	if ( reason === 'locked' && lock.lostTo?.name ) {
		return sprintf(
			/* translators: %s: person who took over. */
			__(
				'%s took over editing. What you typed is saved or kept on this device. You can read along.',
				'editorialorbit'
			),
			lock.lostTo.name
		);
	}
	if ( reason === 'locked' && lock.holder?.name ) {
		return sprintf(
			/* translators: %s: person editing. */
			__( '%s is editing. You can read along.', 'editorialorbit' ),
			lock.holder.name
		);
	}
	return '';
}

/**
 * The post in the WordPress editor, for a post moved to WordPress (M1-T90), or ''.
 *
 * @param {Object}      boot Boot data (`adminUrl`).
 * @param {Object|null} task The task (`post_id`).
 * @return {string} URL.
 */
export function wordpressUrl( boot, task ) {
	if ( ! task?.post_id || ! boot?.adminUrl ) {
		return '';
	}
	const base = String( boot.adminUrl ).replace( /\/?$/, '/' );
	return `${ base }post.php?post=${ task.post_id }&action=edit`;
}

/**
 * "Maya is reading along." for the people who have the tab open while you edit.
 *
 * @param {Object[]} others `[{id, name}]`.
 * @return {string} Text.
 */
function readingAlong( others ) {
	const names = others.map( ( person ) => person.name ).filter( Boolean );
	if ( names.length === 0 ) {
		return '';
	}
	if ( names.length === 1 ) {
		return sprintf(
			/* translators: %s: person's name. */
			__( '%s is reading along.', 'editorialorbit' ),
			names[ 0 ]
		);
	}
	return sprintf(
		/* translators: 1: person's name, 2: how many others. */
		_n(
			'%1$s and %2$d other person are reading along.',
			'%1$s and %2$d other people are reading along.',
			names.length - 1,
			'editorialorbit'
		),
		names[ 0 ],
		names.length - 1
	);
}

/**
 * @param {Object}   props
 * @param {number}   props.taskId           Task ID.
 * @param {Object}   props.task             The task (`GET /tasks/{id}`).
 * @param {Object}   props.boot             Boot data (`user.id`).
 * @param {Function} props.api              Fetcher from createApi().
 * @param {Function} [props.onShowComments] Open the Comments panel (anchored comments).
 * @param {Function} [props.onRename]       `( title ) => Promise`: the sheet title saves here.
 */
export function WriteTab( {
	taskId,
	task,
	boot,
	api,
	onShowComments,
	onRename,
} ) {
	const calls = useMemo( () => contentCalls( api ), [ api ] );
	const elements = useMemo(
		() => elementCalls( calls, taskId ),
		[ calls, taskId ]
	);
	const toast = useToast();
	const dates = useDateAdapter();
	const userId = boot?.user?.id ?? boot?.userId ?? 0;
	const draft = useMemo(
		() => draftStore( taskId, userId ),
		[ taskId, userId ]
	);

	const [ load, setLoad ] = useState( { status: 'loading' } );
	const [ status, setStatus ] = useState( null );
	const [ words, setWords ] = useState( 0 );
	// The text as typed, for panels that follow it (the Checks panel, EO-WF-015).
	const [ liveDoc, setLiveDoc ] = useState( null );
	const [ openPanel, setPanelState ] = useState( '' );
	const briefChecked = useRef( false );
	const panelByPerson = useRef( false );
	// A panel the person opens or closes; whether the Brief is open is remembered (M1-T49).
	const setOpenPanel = useCallback( ( next ) => {
		panelByPerson.current = true;
		setPanelState( next );
	}, [] );
	const [ notice, setNotice ] = useState( null );
	// SEO panel values typed since loading (`seo`, `excerpt`, `removed` canonical params).
	const [ fields, setFields ] = useState( {} );
	const [ confirmTheirs, setConfirmTheirs ] = useState( false );
	const [ confirmTakeOver, setConfirmTakeOver ] = useState( false );
	const [ syncBusy, setSyncBusy ] = useState( false );
	const [ syncError, setSyncError ] = useState( '' );
	const saver = useRef( null );
	const editorApi = useRef( null );
	// The open editor for warnings elsewhere on the page (lines.js); forgotten on leaving.
	useEffect( () => () => setActiveEditor( null ), [] );
	const pending = useRef( null );
	const content = load.content;

	const lock = useEditLock( {
		taskId,
		content,
		enabled: Boolean( content?.can_edit && ! content?.detached ),
		api,
		userId,
		boot,
	} );
	const { editable, reason } = editability( content, lock );
	const inline = useInlineComments( {
		taskId,
		api,
		editorApi,
		saver,
		editable,
		ready: load.status === 'ready',
		onShowComments,
	} );
	const trackAnchors = inline.track;
	const showSuggestions = useCallback(
		() => setPanelState( 'suggestions' ),
		[]
	);
	const suggest = useSuggestions( {
		taskId,
		api,
		editorApi,
		saver,
		editable,
		boot,
		content,
		onShowPanel: showSuggestions,
	} );
	const trackSuggestions = suggest.track;
	const forgetSuggestions = suggest.forget;
	useEffect( () => forgetSuggestions, [ forgetSuggestions ] );

	// The Brief beside the draft: opened by a `rail=brief` link, or when the task has a brief
	// unless it was closed last time (EO-BRF-002 AC1, TC-BRF-002j).
	useEffect( () => {
		if ( briefChecked.current || ! task ) {
			return;
		}
		briefChecked.current = true;
		const linked = briefLink( window.location.search ).open;
		if ( briefOpenAtStart( { task, prefs: boot?.task?.prefs, linked } ) ) {
			setPanelState( ( current ) => current || 'brief' );
		}
	}, [ task, boot ] );

	useEffect( () => {
		if ( ! panelByPerson.current ) {
			return;
		}
		panelByPerson.current = false;
		rememberBriefPanel( api, boot, openPanel === 'brief' );
	}, [ openPanel, api, boot ] );

	const fetchContent = useCallback( async () => {
		setLoad( { status: 'loading' } );
		try {
			const data = await calls.get( taskId );
			const doc =
				data?.doc && data.doc.type === 'doc' ? data.doc : emptyDoc();
			const kept = draft.read();
			const choice = draftChoice( kept, { ...data, doc } );
			let initialDoc = doc;
			if ( choice === 'none' && kept ) {
				draft.clear();
			} else if ( choice === 'restore' && data.can_edit ) {
				initialDoc = kept.doc;
				pending.current = kept.doc;
				setNotice( { kind: 'restored' } );
			} else if ( choice === 'ask' && data.can_edit ) {
				setNotice( { kind: 'draft', draft: kept } );
			}
			setWords( wordCount( initialDoc ) );
			trackAnchors( initialDoc );
			trackSuggestions( initialDoc );
			setSyncError(
				data.sync_state === 'error'
					? __(
							'Couldn’t update the post. Your text is saved here.',
							'editorialorbit'
					  )
					: ''
			);
			setLoad( {
				status: 'ready',
				content: { ...data, doc },
				initialDoc,
			} );
		} catch ( error ) {
			setLoad( { status: 'error', error } );
		}
	}, [ calls, taskId, draft, trackAnchors, trackSuggestions ] );

	useEffect( () => {
		fetchContent();
	}, [ fetchContent ] );

	// One saver per loaded content.
	useEffect( () => {
		if ( load.status !== 'ready' ) {
			return;
		}
		const instance = createAutosaver( {
			version: Number( load.content.version ) || 0,
			save: async ( body ) => {
				const result = await calls.save( taskId, body );
				if ( result?.removed_code ) {
					toast.show( { message: removedCodeText() } );
				}
				const removed = result?.removed_canonical_params;
				if ( Array.isArray( removed ) && removed.length ) {
					toast.show( { message: removedParamsText( removed ) } );
					setFields( ( previous ) => ( {
						...previous,
						removed,
						// Unless the person changed it again meanwhile.
						seo:
							previous.seo?.canonical === body.seo?.canonical
								? {
										...previous.seo,
										canonical: withoutParams(
											body.seo.canonical,
											removed
										),
								  }
								: previous.seo,
					} ) );
				}
				return result;
			},
			validate: validateDoc,
			draft,
			onStatus: setStatus,
		} );
		saver.current = instance;
		setStatus( instance.status() );
		if ( pending.current ) {
			instance.change( pending.current );
			pending.current = null;
		}
		return () => {
			instance.saveNow();
			instance.dispose();
			if ( saver.current === instance ) {
				saver.current = null;
			}
		};
	}, [ load, calls, taskId, draft, toast ] );

	// The post couldn't be written: say so once per save that failed it.
	useEffect( () => {
		if ( status?.syncState === 'error' ) {
			setSyncError(
				__(
					'Couldn’t update the post. Your text is saved here.',
					'editorialorbit'
				)
			);
		} else if ( status?.syncState === 'ok' ) {
			setSyncError( '' );
		}
	}, [ status?.syncState, status?.savedAt ] );

	// Ctrl/Cmd+S saves now; leaving with unsaved text asks first (the draft is kept anyway).
	useEffect( () => {
		if ( ! editable ) {
			return;
		}
		const onKeyDown = ( event ) => {
			if (
				( event.metaKey || event.ctrlKey ) &&
				! event.altKey &&
				String( event.key ).toLowerCase() === 's'
			) {
				event.preventDefault();
				saver.current?.saveNow();
			}
		};
		const onBeforeUnload = ( event ) => {
			if ( saver.current?.hasUnsaved() ) {
				saver.current.saveNow();
				event.preventDefault();
				event.returnValue = '';
			}
		};
		document.addEventListener( 'keydown', onKeyDown );
		window.addEventListener( 'beforeunload', onBeforeUnload );
		return () => {
			document.removeEventListener( 'keydown', onKeyDown );
			window.removeEventListener( 'beforeunload', onBeforeUnload );
		};
	}, [ editable ] );

	const onChange = useCallback(
		( doc ) => {
			saver.current?.change( doc );
			setWords( wordCount( doc ) );
			setLiveDoc( doc );
			trackAnchors( doc );
			trackSuggestions( doc );
		},
		[ trackAnchors, trackSuggestions ]
	);

	// The SEO panel's `{seo}` / `{excerpt}`: saved with the text after the pause (M1-T88).
	const changeFields = useCallback(
		( patch ) => {
			setFields( ( previous ) => ( {
				...previous,
				...patch,
				removed: [],
			} ) );
			saver.current?.changeFields( patch, liveDoc || load.initialDoc );
		},
		[ liveDoc, load.initialDoc ]
	);

	// SEO and readability analysis (EO-WF-033, M3-T37): `yoastseo` in a Web Worker, 1.5 s
	// after the last change; a changed result is saved with the text (`analysis`).
	const seoAnalysis = useSeoAnalysis( {
		doc: liveDoc || content?.doc,
		title: task?.title || content?.title || '',
		seo: fields.seo ?? content?.seo,
		locale: content?.analysis_locale || 'en_US',
		initial: content?.analysis,
		enabled: load.status === 'ready' && ! content?.detached,
		onResult: ( analysis ) => {
			if ( editable ) {
				saver.current?.changeFields(
					{ analysis },
					liveDoc || load.initialDoc
				);
			}
		},
	} );

	const keepMine = useCallback( () => {
		saver.current?.keepMine();
	}, [] );

	// Load the saved text into the canvas (after a conflict, or following the lock holder).
	const reload = useCallback( async () => {
		const data = await calls.get( taskId );
		const doc =
			data?.doc && data.doc.type === 'doc' ? data.doc : emptyDoc();
		editorApi.current?.setDoc( doc );
		saver.current?.reset( Number( data.version ) || 0 );
		setFields( {} );
		setWords( wordCount( doc ) );
		trackAnchors( doc );
		trackSuggestions( doc );
		setLoad( ( previous ) => ( {
			...previous,
			content: { ...data, doc },
		} ) );
	}, [ calls, taskId, trackAnchors, trackSuggestions ] );

	const loadTheirs = useCallback( async () => {
		setConfirmTheirs( false );
		try {
			await reload();
			toast.show( {
				variant: 'success',
				message: __( 'Loaded the latest version', 'editorialorbit' ),
			} );
		} catch ( error ) {
			toast.show( {
				variant: 'error',
				message: errorMessage(
					error,
					__( 'Couldn’t load the latest version.', 'editorialorbit' )
				),
			} );
		}
	}, [ reload, toast ] );

	// The edit lock (M1-T80): losing it saves what was typed; while reading along, follow
	// the holder's saves; getting it loads the latest text before typing starts.
	const lockedBefore = useRef( lock.readOnly );
	useEffect( () => {
		const was = lockedBefore.current;
		lockedBefore.current = lock.readOnly;
		if ( load.status !== 'ready' ) {
			return;
		}
		const current = saver.current?.status();
		if ( lock.readOnly && ! was && current?.dirty ) {
			saver.current?.saveNow();
			return;
		}
		const gotIt = was && ! lock.readOnly;
		if ( ! lock.readOnly && ! gotIt ) {
			return;
		}
		const behind =
			lock.version &&
			current &&
			Number( lock.version ) > Number( current.version );
		if ( ! behind || current.dirty || current.state !== 'saved' ) {
			if ( gotIt ) {
				toast.show( {
					variant: 'info',
					message: __( 'You can edit now.', 'editorialorbit' ),
				} );
			}
			return;
		}
		reload()
			.then( () => {
				if ( gotIt ) {
					toast.show( {
						variant: 'info',
						message: __(
							'You can edit now. The latest text is loaded.',
							'editorialorbit'
						),
					} );
				}
			} )
			.catch( () => {} );
	}, [ lock.readOnly, lock.version, load.status, reload, toast ] );

	const takeOver = useCallback( async () => {
		setConfirmTakeOver( false );
		const answer = await lock.takeOver();
		if ( ! answer ) {
			toast.show( {
				variant: 'error',
				message: __(
					'Couldn’t take over. Try again.',
					'editorialorbit'
				),
			} );
		}
	}, [ lock, toast ] );

	const copyMine = useCallback( async () => {
		const doc = editorApi.current?.getDoc();
		try {
			await window.navigator.clipboard.writeText( textOf( doc, '\n\n' ) );
			toast.show( {
				variant: 'success',
				message: __( 'Your text is copied', 'editorialorbit' ),
			} );
		} catch {
			toast.show( {
				variant: 'error',
				message: __( 'Couldn’t copy the text.', 'editorialorbit' ),
			} );
		}
	}, [ toast ] );

	const applyDraft = useCallback( () => {
		const kept = notice?.draft;
		setNotice( null );
		if ( kept?.doc ) {
			editorApi.current?.setDoc( kept.doc );
			onChange( kept.doc );
		}
	}, [ notice, onChange ] );

	const discardDraft = useCallback( () => {
		draft.clear();
		setNotice( null );
	}, [ draft ] );

	const resync = useCallback( async () => {
		setSyncBusy( true );
		try {
			await calls.sync( taskId );
			setSyncError( '' );
			toast.show( {
				variant: 'success',
				message: __( 'The post is up to date', 'editorialorbit' ),
			} );
		} catch ( error ) {
			setSyncError(
				errorMessage(
					error,
					__( 'Couldn’t update the post.', 'editorialorbit' )
				)
			);
		} finally {
			setSyncBusy( false );
		}
	}, [ calls, taskId, toast ] );

	if ( load.status === 'loading' ) {
		return (
			<div className="eo-write">
				<div className="eo-write__surface">
					<CanvasSkeleton />
				</div>
			</div>
		);
	}

	if ( load.status === 'error' ) {
		return (
			<div className="eo-write">
				<Banner
					kind="error"
					actions={
						<Button
							size="sm"
							variant="secondary"
							onClick={ fetchContent }
						>
							{ __( 'Try again', 'editorialorbit' ) }
						</Button>
					}
				>
					{ errorMessage(
						load.error,
						__( 'Couldn’t load the text.', 'editorialorbit' )
					) }
				</Banner>
			</div>
		);
	}

	const panels = writePanels( task || {} );
	const stripContext = {
		task: task || {},
		api,
		doc: liveDoc,
		content,
		boot,
		openSuggestions: suggest.list.length,
	};
	const panel = panels.find( ( item ) => item.key === openPanel );
	const state = status?.state;
	const readOnlyNote = readOnlyText( reason, lock, content.detached );
	const openInWordPress =
		reason === 'detached' ? wordpressUrl( boot, task ) : '';
	let noteAction;
	if ( reason === 'locked' ) {
		noteAction = (
			<Button
				size="sm"
				variant="secondary"
				loading={ lock.taking }
				onClick={ () => setConfirmTakeOver( true ) }
			>
				{ __( 'Take over', 'editorialorbit' ) }
			</Button>
		);
	} else if ( openInWordPress ) {
		noteAction = (
			<Button
				size="sm"
				variant="secondary"
				// eslint-disable-next-line jsx-a11y/anchor-has-content -- Button supplies the text.
				render={ <a href={ openInWordPress } /> }
			>
				{ __( 'Open in WordPress', 'editorialorbit' ) }
			</Button>
		);
	}

	return (
		<div className="eo-write" data-panel={ panel ? panel.key : undefined }>
			<div className="eo-write__notices">
				{ readOnlyNote && (
					<Banner kind="info" actions={ noteAction }>
						{ readOnlyNote }
					</Banner>
				) }
				{ editable && lock.others.length > 0 && (
					<p className="eo-write__presence" aria-live="polite">
						{ readingAlong( lock.others ) }
					</p>
				) }
				{ state === 'conflict' && (
					<Banner
						kind="warning"
						title={ __(
							'Someone else saved this task while you were writing',
							'editorialorbit'
						) }
						actions={
							<>
								<Button
									size="sm"
									variant="primary"
									onClick={ keepMine }
								>
									{ __(
										'Keep my version',
										'editorialorbit'
									) }
								</Button>
								<Button
									size="sm"
									variant="secondary"
									onClick={ () => setConfirmTheirs( true ) }
								>
									{ __(
										'Load their version',
										'editorialorbit'
									) }
								</Button>
							</>
						}
					>
						{ __(
							'Your text is still here and kept on this device. Nothing is saved until you choose.',
							'editorialorbit'
						) }
					</Banner>
				) }
				{ state === 'invalid' && (
					<Banner kind="error">
						{ status.error?.reason === 'too_large' ||
						status.error?.data?.reason === 'too_large'
							? __(
									'This text is too large to save (2 MB at most). Split it into smaller pieces.',
									'editorialorbit'
							  )
							: errorMessage(
									status.error,
									__(
										'Part of this text can’t be saved. Undo the last change and try again.',
										'editorialorbit'
									)
							  ) }
					</Banner>
				) }
				{ state === 'error' && (
					<Banner
						kind="error"
						actions={
							<Button
								size="sm"
								variant="secondary"
								onClick={ () => saver.current?.retry() }
							>
								{ __( 'Try again', 'editorialorbit' ) }
							</Button>
						}
					>
						{ __(
							'Couldn’t save. Your text is kept on this device.',
							'editorialorbit'
						) }
					</Banner>
				) }
				{ syncError && state !== 'conflict' && (
					<Banner
						kind="warning"
						actions={
							content.can_edit ? (
								<Button
									size="sm"
									variant="secondary"
									loading={ syncBusy }
									onClick={ resync }
								>
									{ __( 'Try again', 'editorialorbit' ) }
								</Button>
							) : undefined
						}
					>
						{ syncError }
					</Banner>
				) }
				{ suggest.list.length > 0 && (
					<Banner
						kind="info"
						actions={
							openPanel === 'suggestions' ? undefined : (
								<Button
									size="sm"
									variant="secondary"
									onClick={ () =>
										setOpenPanel( 'suggestions' )
									}
								>
									{ __( 'Review', 'editorialorbit' ) }
								</Button>
							)
						}
					>
						{ sprintf(
							/* translators: %s: "2 suggestions are still open". */
							__(
								'%s. The post keeps the text without them until someone accepts them.',
								'editorialorbit'
							),
							stillOpenText( suggest.list.length )
						) }
					</Banner>
				) }
				{ suggest.suggesting && (
					<p className="eo-write__presence">
						{ __(
							'Suggesting: what you type and delete shows as a suggestion. New paragraphs, formatting and images need Editing.',
							'editorialorbit'
						) }
					</p>
				) }
				{ notice?.kind === 'restored' && (
					<Banner
						kind="info"
						dismissible
						onDismiss={ () => setNotice( null ) }
					>
						{ __(
							'We brought back changes from this device that weren’t saved yet.',
							'editorialorbit'
						) }
					</Banner>
				) }
				{ notice?.kind === 'draft' && (
					<Banner
						kind="warning"
						actions={
							<>
								<Button
									size="sm"
									variant="secondary"
									onClick={ applyDraft }
								>
									{ __( 'Use my changes', 'editorialorbit' ) }
								</Button>
								<Button
									size="sm"
									variant="tertiary"
									onClick={ discardDraft }
								>
									{ __( 'Discard them', 'editorialorbit' ) }
								</Button>
							</>
						}
					>
						{ sprintf(
							/* translators: %s: when the changes were made. */
							__(
								'This device has changes from %s that weren’t saved, and the task has changed since.',
								'editorialorbit'
							),
							notice.draft?.at
								? dates.format( notice.draft.at, 'datetime' )
								: __( 'earlier', 'editorialorbit' )
						) }
					</Banner>
				) }
			</div>
			<WriteLines
				task={ task }
				doc={ liveDoc || content?.doc }
				api={ api }
				editor={ editorApi.current }
			/>
			<WriteStrip
				panels={ panels }
				open={ openPanel }
				onToggle={ ( key ) =>
					setOpenPanel( ( current ) =>
						current === key ? '' : key
					)
				}
				words={ words }
				minutes={ readMinutes( words ) }
				readOnly={ ! editable }
				context={ stripContext }
			/>
			<div className="eo-write__layout">
				<section
					className="eo-write__surface"
					aria-label={ __( 'Draft', 'editorialorbit' ) }
				>
					<Suspense fallback={ <CanvasSkeleton /> }>
						<Editor
							id={ CANVAS_ID }
							initialDoc={ load.initialDoc }
							editable={ editable }
							onChange={ onChange }
							onReady={ ( apiOfEditor ) => {
								editorApi.current = apiOfEditor;
								setActiveEditor( apiOfEditor );
							} }
							saveState={
								status ? toolbarSaveState( status ) : 'saved'
							}
							onRetry={
								state === 'error' || state === 'offline'
									? () => saver.current?.retry()
									: undefined
							}
							label={ sprintf(
								/* translators: %s: task title. */
								__( 'Text of %s', 'editorialorbit' ),
								task?.title ||
									__( 'this task', 'editorialorbit' )
							) }
							placeholder={ __(
								'Start writing your article here.',
								'editorialorbit'
							) }
							comments={ inline.comments }
							suggestions={ suggest.editorProp }
							elements={ elements }
							header={
								<SheetTitle
									task={ task }
									editable={ editable && task?.can?.edit }
									onRename={ onRename }
								/>
							}
						/>
					</Suspense>
				</section>
				{ panel && (
					<aside
						id="eo-write-panel"
						className="eo-write__panel"
						aria-label={ panel.label }
					>
						<div className="eo-write__panel-head">
							<h2 className="eo-write__panel-title">
								{ panel.label }
							</h2>
							<Button
								size="sm"
								variant="tertiary"
								onClick={ () => setOpenPanel( '' ) }
							>
								{ __( 'Close', 'editorialorbit' ) }
							</Button>
						</div>
						{ panel.render( {
							task,
							content,
							onClose: () => setOpenPanel( '' ),
							api,
							boot,
							words,
							doc: liveDoc || content?.doc,
							editor: editorApi.current,
							seoAnalysis,
							suggestions: suggest,
							editable,
							fields: {
								seo: fields.seo ?? content?.seo ?? {},
								excerpt:
									fields.excerpt ?? content?.excerpt ?? '',
								removed: fields.removed ?? [],
							},
							onFieldsChange: changeFields,
						} ) }
					</aside>
				) }
			</div>
			{ inline.dialog }
			<Dialog
				open={ confirmTakeOver }
				onOpenChange={ setConfirmTakeOver }
				title={ __( 'Take over editing?', 'editorialorbit' ) }
				description={ sprintf(
					/* translators: %s: person editing now. */
					__(
						'%s can’t type here any more once you take over. Their text isn’t lost: it’s saved or kept on their device, and they can read along.',
						'editorialorbit'
					),
					lock.holder?.name ||
						__( 'The person editing', 'editorialorbit' )
				) }
				primaryAction={ {
					label: __( 'Take over', 'editorialorbit' ),
					onAction: takeOver,
				} }
			/>
			<Dialog
				open={ confirmTheirs }
				onOpenChange={ setConfirmTheirs }
				title={ __( 'Load their version?', 'editorialorbit' ) }
				description={ __(
					'Your changes since the last save will be replaced. Copy your text first if you want to keep it.',
					'editorialorbit'
				) }
				primaryAction={ {
					label: __( 'Load their version', 'editorialorbit' ),
					tone: 'danger',
					onAction: loadTheirs,
				} }
				footerStart={
					<Button variant="tertiary" onClick={ copyMine }>
						{ __( 'Copy my text', 'editorialorbit' ) }
					</Button>
				}
			/>
		</div>
	);
}

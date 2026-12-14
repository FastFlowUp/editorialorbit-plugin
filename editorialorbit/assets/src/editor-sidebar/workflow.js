/**
 * The workflow side of the block editor's EditorialOrbit sidebar for posts edited in WordPress
 * instead (M1-T35, EO-WF-005, R197): `GET /editor/{post_id}` read on load, every 30 seconds,
 * on window focus and after each save, so another person's approval unlocks Publish without
 * a reload (EO-WF-005 AC4); the checklist re-checked 1.5 s after the last change with the
 * post's unsaved HTML (`POST /editor/{post_id}/checklist`, R194); and when Publish and
 * Schedule are locked (`lockPostSaving`, hooks.md §3.3).
 */
import apiFetch from '@wordpress/api-fetch';
import { useSelect } from '@wordpress/data';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { results } from '../task/checklist/model';

export const POLL_INTERVAL = 30000;
export const RECHECK_DELAY = 1500;
const BASE = '/editorialorbit/v1/editor/';

/** Post statuses whose updates aren't gated (WF rule 8). */
const LIVE = [ 'publish', 'future' ];

/**
 * The Task shape with the full Run, as the task page reads it (`include[]=run`).
 *
 * @param {Object|null} data `GET /editor/{post_id}`.
 * @return {Object|null} Task, or null when the viewer can't see it.
 */
export function taskWithRun( data ) {
	if ( ! data?.task ) {
		return null;
	}
	return {
		...data.task,
		run: data.run ? { ...( data.task.run || {} ), ...data.run } : null,
	};
}

/**
 * Whether Publish and Schedule are locked now.
 *
 * Locked while the approval check applies and hasn't passed, or (TC-WF-005e) while it
 * couldn't be read, unless the post is already live: updating a published post is never
 * gated. People who can't publish see "Submit for Review" instead, which isn't publishing,
 * so it stays unlocked for them.
 *
 * @param {Object}      options
 * @param {Object|null} options.gate       `gate` of `GET /editor/{post_id}`, null when not read.
 * @param {boolean}     options.failed     The last read failed.
 * @param {string}      options.status     The saved post status.
 * @param {boolean}     options.canPublish The person can publish this post (`wp:action-publish`).
 * @return {boolean} Locked.
 */
export function isLocked( { gate, failed, status, canPublish } ) {
	if ( ! canPublish || LIVE.includes( status ) ) {
		return false;
	}
	if ( failed && ! gate ) {
		return true;
	}
	if ( ! gate ) {
		return false;
	}
	return Boolean( gate.applies ) && ! gate.passed;
}

/**
 * Why Publish is locked, in the words the server uses.
 *
 * @param {Object|null} gate   `gate`.
 * @param {boolean}     failed The last read failed.
 * @return {string} Reason, or ''.
 */
export function lockReason( gate, failed ) {
	if ( failed && ! gate ) {
		return __(
			'Couldn’t check the approval. Publishing stays locked.',
			'editorialorbit'
		);
	}
	if ( ! gate || gate.passed || ! gate.applies ) {
		return '';
	}
	return (
		gate.lock_message ||
		__( 'Needs approval before publishing', 'editorialorbit' )
	);
}

/**
 * Who approved the task: the latest approval step run's `completed_by`.
 *
 * @param {Object|null} run Run.
 * @return {string} Name, or ''.
 */
export function approverName( run ) {
	const approvals = ( run?.steps || [] ).filter(
		( step ) =>
			step.is_approval &&
			step.run?.status === 'approved' &&
			step.run?.completed_by?.name
	);
	const last = approvals[ approvals.length - 1 ];
	return last ? last.run.completed_by.name : '';
}

/**
 * What screen readers hear when Publish unlocks (TC-WF-005d).
 *
 * @param {Object|null} run Run.
 * @return {string} Message.
 */
export function unlockedMessage( run ) {
	const name = approverName( run );
	return name
		? sprintf(
				/* translators: %s: name of the approver. */
				__( 'Approved by %s. You can now publish.', 'editorialorbit' ),
				name
		  )
		: __( 'Approved. You can now publish.', 'editorialorbit' );
}

/**
 * Read `GET /editor/{post_id}` now, every 30 s, on focus and after each save.
 *
 * @param {number} postId Post.
 * @return {{data: (Object|null), failed: boolean, loading: boolean, refresh: Function}} State.
 */
export function useEditorWorkflow( postId ) {
	const [ state, setState ] = useState( {
		data: null,
		failed: false,
		loading: true,
	} );
	const live = useRef( true );

	const refresh = useCallback( () => {
		if ( ! postId ) {
			return Promise.resolve();
		}
		return apiFetch( { path: `${ BASE }${ postId }` } ).then(
			( data ) =>
				live.current &&
				setState( { data, failed: false, loading: false } ),
			() =>
				live.current &&
				// Keep the last answer: a passing gate stays passed until a read says otherwise.
				setState( ( previous ) => ( {
					...previous,
					failed: true,
					loading: false,
				} ) )
		);
	}, [ postId ] );

	useEffect( () => {
		live.current = true;
		refresh();
		const timer = setInterval( refresh, POLL_INTERVAL );
		window.addEventListener( 'focus', refresh );
		return () => {
			live.current = false;
			clearInterval( timer );
			window.removeEventListener( 'focus', refresh );
		};
	}, [ refresh ] );

	// After each save: the save may have published, or reset the approval (R18).
	const saving = useSelect(
		( select ) =>
			Boolean( select( 'core/editor' )?.isSavingPost?.() ) &&
			! select( 'core/editor' )?.isAutosavingPost?.(),
		[]
	);
	const wasSaving = useRef( false );
	useEffect( () => {
		if ( wasSaving.current && ! saving ) {
			refresh();
		}
		wasSaving.current = saving;
	}, [ saving, refresh ] );

	return { ...state, refresh };
}

/**
 * The checklist for the unsaved post: the run's results, then the server's answer for the
 * current HTML 1.5 s after the last change. Nothing is saved.
 *
 * @param {Object}   options
 * @param {number}   options.postId  Post.
 * @param {Object[]} options.initial Results from the run (`gate.checklist`).
 * @param {string}   options.content The post's edited HTML.
 * @param {number}   [options.delay] Debounce in ms.
 * @return {{list: Object[], busy: boolean}} Results.
 */
export function useChecklist( {
	postId,
	initial,
	content,
	delay = RECHECK_DELAY,
} ) {
	const [ state, setState ] = useState( { list: null, busy: false } );
	const first = useRef( true );
	const hasRules = results( initial ).length > 0;

	useEffect( () => {
		if ( first.current ) {
			// The run already carries the saved post's results.
			first.current = false;
			return undefined;
		}
		if ( ! hasRules || ! postId ) {
			return undefined;
		}
		const controller = new AbortController();
		const timer = setTimeout( () => {
			setState( ( previous ) => ( { ...previous, busy: true } ) );
			apiFetch( {
				path: `${ BASE }${ postId }/checklist`,
				method: 'POST',
				data: { content },
				signal: controller.signal,
			} ).then(
				( body ) =>
					setState( { list: results( body?.rules ), busy: false } ),
				() =>
					// Keep the last results; the server checks again on publish.
					setState( ( previous ) => ( { ...previous, busy: false } ) )
			);
		}, delay );
		return () => {
			clearTimeout( timer );
			controller.abort();
		};
	}, [ content, postId, hasRules, delay ] );

	return {
		list: state.list ?? results( initial ),
		busy: state.busy,
	};
}

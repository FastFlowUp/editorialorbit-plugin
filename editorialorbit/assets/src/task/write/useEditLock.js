/**
 * The soft edit lock of the Write tab (M1-T80, EO-WF-024 AC4, SCR-WF-05 States).
 *
 * - While the canvas could be edited, the tab sends a heartbeat (`POST /tasks/{id}/content/lock`)
 *   at once, every 30 s, and when the window comes back into view. The server answers who
 *   holds the lock (`editing`), who else has the tab open (`others`) and the saved `version`.
 * - Someone else holds it: `readOnly`, so WriteTab shows "Ana is editing" and the canvas is
 *   read-only (editability()). Their heartbeat expires 60 s after their tab closes, and the
 *   next heartbeat here takes the lock.
 * - `takeOver()` takes it at once (`take_over: true`). The person who had it finds out on
 *   their next heartbeat (`lostTo`) and their canvas turns read-only.
 * - Leaving releases it (`DELETE …/content/lock`), with a keepalive request when the page is
 *   closed so it still reaches the server.
 * - A failed heartbeat changes nothing: the lock is a courtesy, and saves are protected by
 *   `expected_version` (`409 eorb_conflict`) whatever happens here.
 */
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { buildUrl } from '../../common/api';

/** Heartbeat interval (rest-api.md: every 30 s; the server lets one count for 60 s). */
export const HEARTBEAT_MS = 30000;

/**
 * The lock routes.
 *
 * @param {Function} fetcher From common/api.js createApi().
 * @return {{beat: Function, release: Function}} Calls.
 */
export function lockCalls( fetcher ) {
	return {
		beat: ( id, takeOver = false ) =>
			fetcher( `/tasks/${ id }/content/lock`, {
				method: 'POST',
				data: takeOver ? { take_over: true } : {},
			} ),
		release: ( id ) =>
			fetcher( `/tasks/${ id }/content/lock`, { method: 'DELETE' } ),
	};
}

/**
 * Who holds the lock, from the point of view of this user.
 *
 * @param {Object|null} editing `{user: {id, name, avatar}, at}` from the server, or null.
 * @param {number}      userId  This user.
 * @return {Object|null} The other person holding it, or null (free, or mine).
 */
export function otherHolder( editing, userId ) {
	const user = editing?.user;
	if ( ! user || Number( user.id ) === Number( userId ) ) {
		return null;
	}
	return user;
}

/**
 * The next lock state after a heartbeat answer.
 *
 * @param {Object} previous Current state.
 * @param {Object} answer   `{editing, others, version}`.
 * @param {number} userId   This user.
 * @return {Object} Next state.
 */
export function nextLockState( previous, answer, userId ) {
	const holder = otherHolder( answer?.editing, userId );
	const others = Array.isArray( answer?.others )
		? answer.others.filter(
				( person ) => Number( person?.id ) !== Number( userId )
		  )
		: [];
	let lostTo = null;
	if ( holder ) {
		// Mine a moment ago (or already lost to this person): someone took over.
		lostTo =
			previous.mine ||
			( previous.lostTo && previous.lostTo.id === holder.id )
				? holder
				: null;
	}
	return {
		holder,
		others,
		lostTo,
		mine:
			! holder &&
			Number( answer?.editing?.user?.id ) === Number( userId ),
		version: Number( answer?.version ) || previous.version || null,
	};
}

/**
 * Release with a request that outlives the page (closing the tab, going to another screen).
 *
 * @param {Object} boot   Boot data (`restRoot`, `restNonce`).
 * @param {number} taskId Task ID.
 * @return {boolean} Whether a keepalive request was sent.
 */
function releaseOnExit( boot, taskId ) {
	if ( ! boot?.restRoot || typeof window.fetch !== 'function' ) {
		return false;
	}
	try {
		window.fetch(
			buildUrl( boot.restRoot, `/tasks/${ taskId }/content/lock` ),
			{
				method: 'DELETE',
				keepalive: true,
				credentials: 'same-origin',
				headers: boot.restNonce ? { 'X-WP-Nonce': boot.restNonce } : {},
			}
		);
		return true;
	} catch {
		return false;
	}
}

/**
 * @param {Object}   options
 * @param {number}   options.taskId  Task ID.
 * @param {Object}   options.content `GET /tasks/{id}/content` (has `editing`).
 * @param {boolean}  options.enabled Whether this person could edit (no heartbeat otherwise).
 * @param {Function} options.api     Fetcher from createApi().
 * @param {number}   options.userId  This user.
 * @param {Object}   [options.boot]  Boot data, for the release when the page closes.
 * @return {{holder: Object|null, others: Object[], lostTo: Object|null, readOnly: boolean,
 *           version: number|null, takeOver: Function, taking: boolean}} Lock state.
 */
export function useEditLock( { taskId, content, enabled, api, userId, boot } ) {
	const [ state, setState ] = useState( () => ( {
		holder: null,
		others: [],
		lostTo: null,
		mine: false,
		version: null,
	} ) );
	const [ taking, setTaking ] = useState( false );
	const calls = useRef( null );
	calls.current = api ? lockCalls( api ) : null;
	const active = Boolean( enabled && api && taskId );
	const loaded = Boolean( content );
	const firstEditing = content?.editing;

	// Before the first heartbeat answers, trust what `GET /content` said, so the canvas
	// doesn't open for typing and then turn read-only a moment later.
	useEffect( () => {
		if ( ! loaded ) {
			return;
		}
		setState( ( previous ) => ( {
			...previous,
			holder: otherHolder( firstEditing, userId ),
		} ) );
		// Only the content's first load sets this; heartbeats take over after that.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ loaded ] );

	const beat = useCallback(
		async ( takeOver = false ) => {
			if ( ! calls.current ) {
				return null;
			}
			try {
				const answer = await calls.current.beat( taskId, takeOver );
				setState( ( previous ) =>
					nextLockState( previous, answer, userId )
				);
				return answer;
			} catch {
				// A missed heartbeat changes nothing (see the file comment).
				return null;
			}
		},
		[ taskId, userId ]
	);

	useEffect( () => {
		if ( ! active || ! loaded ) {
			return undefined;
		}
		let stopped = false;
		beat();
		const timer = window.setInterval( () => {
			if ( ! stopped ) {
				beat();
			}
		}, HEARTBEAT_MS );
		const onVisible = () => {
			if ( document.visibilityState === 'visible' ) {
				beat();
			}
		};
		const onExit = () => {
			if ( ! releaseOnExit( boot, taskId ) ) {
				calls.current?.release( taskId ).catch( () => {} );
			}
		};
		document.addEventListener( 'visibilitychange', onVisible );
		window.addEventListener( 'focus', onVisible );
		window.addEventListener( 'pagehide', onExit );
		return () => {
			stopped = true;
			window.clearInterval( timer );
			document.removeEventListener( 'visibilitychange', onVisible );
			window.removeEventListener( 'focus', onVisible );
			window.removeEventListener( 'pagehide', onExit );
			calls.current?.release( taskId ).catch( () => {} );
		};
	}, [ active, loaded, beat, boot, taskId ] );

	const takeOver = useCallback( async () => {
		setTaking( true );
		try {
			return await beat( true );
		} finally {
			setTaking( false );
		}
	}, [ beat ] );

	const holder = active ? state.holder : null;
	return {
		holder,
		others: active ? state.others : [],
		lostTo: holder ? state.lostTo : null,
		readOnly: Boolean( holder ),
		version: state.version,
		takeOver,
		taking,
	};
}

/**
 * Autosave for the EditorialOrbit editor (EO-WF-024 AC3, AC4; SCR-WF-05 States), without
 * React so it can be tested with fake timers and reused by the Stage 3 app.
 *
 *   const saver = createAutosaver( { version: 7, save, draft, onStatus } );
 *   saver.change( doc );   // on every edit: kept on this device, saved 2 s after typing stops
 *   saver.saveNow();       // Ctrl/Cmd+S
 *   saver.changeFields( { seo }, doc ); // other PUT fields, sent with the next save
 *
 * - Every change is written to the local draft at once (draftStore()), so a lost connection,
 *   a closed tab or a crash keeps the text; the draft is cleared once the server has it.
 * - `save( {doc, expected_version} )` is `PUT /tasks/{id}/content`; its `version` becomes the
 *   next `expected_version`. Edits made while a save is in flight are saved right after it.
 * - No connection: state `offline`, retried on a back-off and as soon as the browser is
 *   online again. Other failures: `retrying`, then `error` after 3 in a row (Try again).
 * - `409 eorb_conflict` (someone else saved first): state `conflict` and autosave stops; the
 *   person's text stays in the editor and the draft until they choose (`useTheirs()` after
 *   reloading, or `keepMine()`, which saves over the newer version on purpose). Nothing is
 *   ever overwritten silently.
 * - A doc that fails the client-side schema check (schema.js) is never sent: `invalid`.
 */

/** Save this long after typing stops (EO-WF-024: 2 seconds). */
export const SAVE_DELAY = 2000;

/** Back-off between automatic retries. */
export const RETRY_DELAYS = [ 2000, 5000, 15000, 30000 ];

/** Failures in a row (other than no connection) before giving up until Try again. */
export const MAX_FAILURES = 3;

/**
 * Whether a failed request means the site couldn't be reached.
 *
 * @param {any}      error    Rejection from the API client.
 * @param {Function} isOnline Online check.
 * @return {boolean} Offline.
 */
export function isOfflineError( error, isOnline = () => true ) {
	return (
		! isOnline() ||
		error?.code === 'fetch_error' ||
		error?.name === 'TypeError'
	);
}

/**
 * The local draft of one task's content on this device (`localStorage`), per user.
 *
 * @param {string|number} taskId  Task ID.
 * @param {string|number} userId  Current user ID.
 * @param {Storage}       storage Storage (window.localStorage by default).
 * @return {{key: string, read: Function, write: Function, clear: Function}} Store.
 */
export function draftStore( taskId, userId, storage ) {
	const key = `eorb_draft_${ userId || 0 }_${ taskId }`;
	const store = () => {
		try {
			return storage || window.localStorage;
		} catch {
			return null;
		}
	};
	return {
		key,
		read() {
			try {
				const value = JSON.parse( store()?.getItem( key ) || 'null' );
				return value && typeof value === 'object' && value.doc
					? value
					: null;
			} catch {
				return null;
			}
		},
		write( doc, baseVersion ) {
			try {
				store()?.setItem(
					key,
					JSON.stringify( {
						doc,
						base_version: baseVersion,
						at: new Date().toISOString(),
					} )
				);
				return true;
			} catch {
				// Full or blocked storage: the server save still runs.
				return false;
			}
		},
		clear() {
			try {
				store()?.removeItem( key );
			} catch {
				// Nothing to do.
			}
		},
	};
}

/**
 * @typedef {Object} AutosaveStatus
 * @property {'saved'|'saving'|'retrying'|'offline'|'error'|'conflict'|'invalid'|'detached'} state           What the save is doing.
 * @property {boolean}                                                                       dirty           Changes not on the server yet.
 * @property {number}                                                                        version         The save counter the next save expects.
 * @property {string|null}                                                                   savedAt         ISO time of the last save.
 * @property {number}                                                                        failures        Failures in a row.
 * @property {any}                                                                           error           The last error.
 * @property {number|null}                                                                   conflictVersion `data.version` of the 409.
 * @property {string|null}                                                                   syncState       `sync_state` of the last save (`ok`, `error`, …).
 * @property {Array}                                                                         warnings        Sync warnings of the last save.
 */

/**
 * @param {Object}   options
 * @param {number}   options.version    The content's `version` when it loaded.
 * @param {Function} options.save       `( {doc, expected_version} ) => Promise<{version, sync_state, synced_at, warnings}>`.
 * @param {Function} [options.validate] `( doc ) => {ok, reason?, path?}`.
 * @param {Object}   [options.draft]    draftStore().
 * @param {Function} [options.onStatus] Called with an AutosaveStatus on every change.
 * @param {number}   [options.delay]    Debounce in ms.
 * @param {Function} [options.isOnline] Online check (navigator.onLine).
 * @param {Window}   [options.win]      Window for the `online` event.
 * @return {Object} The saver.
 */
export function createAutosaver( {
	version,
	save,
	validate = () => ( { ok: true } ),
	draft = null,
	onStatus = () => {},
	delay = SAVE_DELAY,
	isOnline = () =>
		typeof window === 'undefined' || window.navigator?.onLine !== false,
	win = typeof window === 'undefined' ? null : window,
} ) {
	/** @type {AutosaveStatus} */
	let status = {
		state: 'saved',
		dirty: false,
		version,
		savedAt: null,
		failures: 0,
		error: null,
		conflictVersion: null,
		syncState: null,
		warnings: [],
	};
	let latest = null;
	// Other PUT fields waiting for the next save (`seo`, `excerpt`: the SEO panel).
	let fields = null;
	let timer = null;
	let inFlight = null;
	let again = false;
	let disposed = false;

	const set = ( patch ) => {
		status = { ...status, ...patch };
		if ( ! disposed ) {
			onStatus( status );
		}
	};

	const stopTimer = () => {
		if ( timer ) {
			clearTimeout( timer );
			timer = null;
		}
	};

	const blocked = () =>
		[ 'conflict', 'invalid', 'detached', 'error' ].includes( status.state );

	const schedule = ( ms ) => {
		stopTimer();
		if ( ! disposed ) {
			timer = setTimeout( () => {
				timer = null;
				flush();
			}, ms );
		}
	};

	const retryLater = () =>
		schedule(
			RETRY_DELAYS[
				Math.min( status.failures - 1, RETRY_DELAYS.length - 1 )
			]
		);

	async function flush() {
		stopTimer();
		if ( disposed || ! status.dirty || latest === null ) {
			return;
		}
		if ( inFlight ) {
			again = true;
			return inFlight;
		}
		if ( [ 'conflict', 'detached' ].includes( status.state ) ) {
			return;
		}
		const check = validate( latest );
		if ( ! check.ok ) {
			set( { state: 'invalid', error: check } );
			return;
		}

		const sending = latest;
		const sendingFields = fields;
		fields = null;
		set( { state: 'saving' } );
		inFlight = ( async () => {
			try {
				const result = await save( {
					...sendingFields,
					doc: sending,
					expected_version: status.version,
				} );
				const done = latest === sending && fields === null;
				if ( done ) {
					draft?.clear();
				}
				set( {
					state: done ? 'saved' : 'saving',
					dirty: ! done,
					version: Number( result?.version ?? status.version ),
					savedAt: new Date().toISOString(),
					failures: 0,
					error: null,
					syncState: result?.sync_state ?? null,
					warnings: Array.isArray( result?.warnings )
						? result.warnings
						: [],
				} );
				// Edits made meanwhile have their own timer (change()), or flagged `again`.
			} catch ( error ) {
				// Keep the fields for the next try; newer values win.
				fields = sendingFields
					? { ...sendingFields, ...fields }
					: fields;
				const code = error?.code;
				if ( code === 'eorb_conflict' ) {
					set( {
						state: 'conflict',
						error,
						conflictVersion: Number.isFinite(
							Number( error?.data?.version )
						)
							? Number( error.data.version )
							: null,
					} );
				} else if ( code === 'eorb_detached' ) {
					set( { state: 'detached', error } );
				} else if ( code === 'eorb_invalid_doc' ) {
					set( { state: 'invalid', error } );
				} else if ( isOfflineError( error, isOnline ) ) {
					set( {
						state: 'offline',
						error,
						failures: status.failures + 1,
					} );
					retryLater();
				} else {
					const failures = status.failures + 1;
					set( {
						state: failures >= MAX_FAILURES ? 'error' : 'retrying',
						error,
						failures,
					} );
					if ( failures < MAX_FAILURES ) {
						retryLater();
					}
				}
			} finally {
				inFlight = null;
			}
			if ( again && ! blocked() && status.state !== 'offline' ) {
				again = false;
				await flush();
			}
			again = false;
		} )();
		return inFlight;
	}

	const onOnline = () => {
		if ( status.state === 'offline' ) {
			flush();
		}
	};
	win?.addEventListener?.( 'online', onOnline );

	const saver = {
		/** @return {AutosaveStatus} The status now. */
		status: () => status,

		/** @return {boolean} Whether some text isn't on the server yet. */
		hasUnsaved: () => status.dirty,

		/**
		 * An edit: keep it on this device now, save it after the pause.
		 *
		 * @param {Object} doc The doc.
		 */
		change( doc ) {
			latest = doc;
			draft?.write( doc, status.version );
			const patch = { dirty: true };
			if ( status.state === 'saved' || status.state === 'invalid' ) {
				patch.state = 'saving';
				patch.error = null;
			}
			set( patch );
			if ( ! blocked() && status.state !== 'offline' ) {
				schedule( delay );
			}
		},

		/**
		 * Fields other than the doc (`{seo}`, `{excerpt}`), saved with the doc after the pause.
		 *
		 * @param {Object} patch PUT fields.
		 * @param {Object} doc   The doc now, used when the text hasn't changed since loading.
		 */
		changeFields( patch, doc ) {
			fields = { ...fields, ...patch };
			saver.change( latest ?? doc );
		},

		/** Ctrl/Cmd+S and leaving the tab: save what's waiting at once. */
		saveNow: () => flush(),

		/** Try again after `error` or `offline`. */
		retry() {
			if ( [ 'error', 'offline', 'retrying' ].includes( status.state ) ) {
				set( {
					state: status.dirty ? 'saving' : 'saved',
					failures: 0,
				} );
			}
			return flush();
		},

		/**
		 * After a conflict: save this person's text over the newer version, on purpose.
		 *
		 * @param {number} [current] The newer version (the 409's `data.version`).
		 */
		keepMine( current ) {
			const next = current ?? status.conflictVersion ?? status.version;
			set( {
				state: 'saving',
				version: next,
				conflictVersion: null,
				error: null,
				dirty: latest !== null,
			} );
			return flush();
		},

		/**
		 * Start again from content loaded from the server (after a conflict, a restore, or
		 * discarding a local draft). Clears the local draft.
		 *
		 * @param {number} next The loaded content's version.
		 */
		reset( next ) {
			stopTimer();
			latest = null;
			fields = null;
			draft?.clear();
			set( {
				state: 'saved',
				dirty: false,
				version: next,
				conflictVersion: null,
				error: null,
				failures: 0,
			} );
		},

		/** Stop timers and listeners (unmount). */
		dispose() {
			disposed = true;
			stopTimer();
			win?.removeEventListener?.( 'online', onOnline );
		},
	};
	return saver;
}

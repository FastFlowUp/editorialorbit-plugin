/**
 * One featured image per task, shared by the Details section and the Write thumbnail
 * (M1-T133): whichever sets or removes it, the other shows it at once. The Write tab's
 * content load primes it (`content.featured_image`); otherwise the first reader loads
 * `GET /tasks/{id}/content` once.
 */
import { useEffect, useState } from '@wordpress/element';
import { featuredCalls } from './api';

/** `TASK_UPDATED_EVENT` of common/stores/plan.js: the task page reloads the task quietly. */
const TASK_UPDATED = 'editorialorbit:task-updated';

/** taskId → `{status: 'idle'|'loading'|'ready'|'error', image, error}`. */
const entries = new Map();
const listeners = new Map();
const pending = new Map();

const IDLE = { status: 'idle', image: null, error: null };

/**
 * The task's entry.
 *
 * @param {number} taskId Task.
 * @return {Object} Entry.
 */
export function featuredEntry( taskId ) {
	return entries.get( Number( taskId ) ) || IDLE;
}

/**
 * Replace the entry and tell the readers.
 *
 * @param {number} taskId Task.
 * @param {Object} entry  Entry.
 */
function put( taskId, entry ) {
	const id = Number( taskId );
	entries.set( id, entry );
	( listeners.get( id ) || new Set() ).forEach( ( listener ) =>
		listener( entry )
	);
}

/**
 * Set the task's image (after a save, a remove or an undo) and let the page refresh what
 * depends on it (the approval check, the steps).
 *
 * @param {number}      taskId            Task.
 * @param {Object|null} image             FeaturedImage, or null.
 * @param {Object}      [option]
 * @param {boolean}     [option.announce] Tell the page the task changed (default true).
 */
export function setFeatured( taskId, image, { announce = true } = {} ) {
	put( taskId, { status: 'ready', image: image || null, error: null } );
	if ( announce && typeof window !== 'undefined' ) {
		window.dispatchEvent(
			new window.CustomEvent( TASK_UPDATED, {
				detail: { task: { id: Number( taskId ) } },
			} )
		);
	}
}

/**
 * Seed the entry from content the page already has; a loaded entry is kept.
 *
 * @param {number}      taskId Task.
 * @param {Object|null} image  `content.featured_image`.
 */
export function primeFeatured( taskId, image ) {
	if ( featuredEntry( taskId ).status !== 'ready' && image !== undefined ) {
		put( taskId, { status: 'ready', image: image || null, error: null } );
	}
}

/**
 * Load the image once (concurrent readers share the request).
 *
 * @param {number}   taskId Task.
 * @param {Function} api    Fetcher.
 * @return {Promise<void>} Done.
 */
export function loadFeatured( taskId, api ) {
	const id = Number( taskId );
	if ( pending.has( id ) ) {
		return pending.get( id );
	}
	put( id, { ...featuredEntry( id ), status: 'loading', error: null } );
	const request = featuredCalls( api )
		.content( id )
		.then(
			( data ) =>
				// A save while loading wins over the older answer.
				featuredEntry( id ).status === 'loading' &&
				put( id, {
					status: 'ready',
					image: data?.featured_image || null,
					error: null,
				} ),
			( error ) =>
				featuredEntry( id ).status === 'loading' &&
				put( id, { status: 'error', image: null, error } )
		)
		.finally( () => pending.delete( id ) );
	pending.set( id, request );
	return request;
}

/**
 * Follow the task's image.
 *
 * @param {number}      taskId Task.
 * @param {Function}    api    Fetcher.
 * @param {Object|null} [seed] `content.featured_image` when the caller has it.
 * @return {{status: string, image: Object|null, error: any, reload: Function}} Entry.
 */
export function useFeaturedImage( taskId, api, seed ) {
	const id = Number( taskId );
	const [ entry, setEntry ] = useState( () =>
		seed !== undefined && featuredEntry( id ).status !== 'ready'
			? { status: 'ready', image: seed || null, error: null }
			: featuredEntry( id )
	);
	useEffect( () => {
		const set = listeners.get( id ) || new Set();
		listeners.set( id, set );
		set.add( setEntry );
		if ( seed !== undefined ) {
			primeFeatured( id, seed );
		}
		setEntry( featuredEntry( id ) );
		if ( featuredEntry( id ).status === 'idle' && id ) {
			loadFeatured( id, api );
		}
		return () => set.delete( setEntry );
	}, [ id, api, seed ] );
	return { ...entry, reload: () => loadFeatured( id, api ) };
}

/** Tests: forget everything. */
export function resetFeatured() {
	entries.clear();
	pending.clear();
}

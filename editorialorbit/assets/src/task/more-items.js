/**
 * Items other bundles add to the task page's More menu (SCR-WF-05, ux-guidelines §5.1), such
 * as the "Save as template…" (SCR-PLAN-15, M1-T110). Other bundles call
 *
 *   window.editorialOrbit.taskPage.registerMoreItem( {
 *     id, label, available?( task ) → boolean, onSelect( task ),
 *   } )
 *
 * before or after the page mounts; calls made before this script runs can be queued in
 * `window.editorialOrbit.taskPage.queue`.
 */
import { useSyncExternalStore } from '@wordpress/element';

/**
 * A list of extra More items.
 *
 * @return {{registerMoreItem: Function, unregisterMoreItem: Function, subscribe: Function, getItems: Function}} Registry.
 */
export function createMoreItemRegistry() {
	let items = [];
	const listeners = new Set();
	const notify = () => listeners.forEach( ( listener ) => listener() );
	return {
		registerMoreItem( item ) {
			if (
				! item?.id ||
				! item.label ||
				typeof item.onSelect !== 'function'
			) {
				return false;
			}
			items = [
				...items.filter( ( entry ) => entry.id !== item.id ),
				item,
			];
			notify();
			return true;
		},
		unregisterMoreItem( id ) {
			items = items.filter( ( entry ) => entry.id !== id );
			notify();
		},
		subscribe( listener ) {
			listeners.add( listener );
			return () => listeners.delete( listener );
		},
		getItems: () => items,
	};
}

/**
 * The page's registry, shared through `window.editorialOrbit.taskPage`.
 *
 * @return {ReturnType<typeof createMoreItemRegistry>} Registry.
 */
export function moreItemRegistry() {
	const root = ( window.editorialOrbit = window.editorialOrbit || {} );
	if ( ! root.taskPage?.registerMoreItem ) {
		const queued = Array.isArray( root.taskPage?.queue )
			? root.taskPage.queue
			: [];
		root.taskPage = {
			...( root.taskPage || {} ),
			...createMoreItemRegistry(),
		};
		delete root.taskPage.queue;
		queued.forEach( ( item ) => root.taskPage.registerMoreItem( item ) );
	}
	return root.taskPage;
}

/**
 * The registered items that apply to a task, as Menu entries.
 *
 * @param {Array}  items Registered items.
 * @param {Object} task  Task.
 * @return {Array} `{id, label, onSelect}` entries.
 */
export function moreItemsFor( items, task ) {
	if ( ! task ) {
		return [];
	}
	return items
		.filter( ( item ) => {
			try {
				return ! item.available || item.available( task );
			} catch {
				return false;
			}
		} )
		.map( ( item ) => ( {
			id: item.id,
			label: item.label,
			onSelect: () => item.onSelect( task ),
		} ) );
}

/**
 * The registered More items for this task.
 *
 * @param {Object} task Task.
 * @return {Array} Menu entries.
 */
export function useMoreItems( task ) {
	const registry = moreItemRegistry();
	const items = useSyncExternalStore(
		registry.subscribe,
		registry.getItems,
		registry.getItems
	);
	return moreItemsFor( items, task );
}

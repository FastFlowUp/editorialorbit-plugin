/**
 * Remembered UI state (fold.md `persistKey`): small string values keyed by name.
 *
 * The plugin passes a storage backed by user meta through `mount()`; the default keeps
 * values in the browser's localStorage under `eo:`, and falls back to memory when
 * localStorage is unavailable (private mode, tests without a DOM).
 */
export interface OrbitStorage {
	get: ( key: string ) => string | null;
	set: ( key: string, value: string ) => void;
}

const PREFIX = 'eo:';

export function createMemoryStorage(): OrbitStorage {
	const values = new Map< string, string >();
	return {
		get: ( key ) => values.get( key ) ?? null,
		set: ( key, value ) => {
			values.set( key, value );
		},
	};
}

export function createLocalStorage(): OrbitStorage {
	const memory = createMemoryStorage();
	const local = (): Storage | null => {
		try {
			return typeof window !== 'undefined' ? window.localStorage : null;
		} catch {
			return null;
		}
	};
	return {
		get: ( key ) => {
			try {
				return local()?.getItem( PREFIX + key ) ?? memory.get( key );
			} catch {
				return memory.get( key );
			}
		},
		set: ( key, value ) => {
			memory.set( key, value );
			try {
				local()?.setItem( PREFIX + key, value );
			} catch {
				// Quota or privacy mode: the memory copy still serves this page.
			}
		},
	};
}

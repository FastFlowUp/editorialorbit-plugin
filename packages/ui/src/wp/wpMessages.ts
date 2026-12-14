/**
 * Translated messages for wp-admin. The free plugin's `orbit-ui` entry registers them
 * from `assets/src/common/orbit-messages.js` (which holds the translation calls), so
 * the package itself never translates anything (EO-DS-013).
 */
import type { OrbitMessages } from '@editorialorbit/ui';

let registered: Partial< OrbitMessages > = {};

/**
 * Adds (or replaces) translated messages. Called once by the `orbit-ui` entry.
 */
export function registerMessages( messages: Partial< OrbitMessages > ): void {
	registered = { ...registered, ...messages };
}

/** The registered messages; OrbitProvider fills any gap with English. */
export function wpMessages(): Partial< OrbitMessages > {
	return { ...registered };
}

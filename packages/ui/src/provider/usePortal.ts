/**
 * The shared overlay root (EO-DS-002, README §7, architecture §7).
 *
 * Every Popover, Menu, Dialog, Drawer, Toast and Tooltip renders into one
 * `<div class="eo-root eo-portal" data-eo-portal>` appended to `<body>`, so overlays stay
 * inside the token and shield scope and are never direct children of `<body>`.
 * Ariakit components take it as `portalElement`.
 */
import { useContext } from 'react';
import { OrbitContext } from './context';

export const PORTAL_SELECTOR = 'body > div.eo-root.eo-portal[data-eo-portal]';

/**
 * Returns the page's portal root, creating it once as the last child of `<body>`.
 */
export function getPortalRoot( doc: Document = document ): HTMLElement {
	const existing = doc.querySelector< HTMLElement >( PORTAL_SELECTOR );
	if ( existing ) {
		return existing;
	}
	const root = doc.createElement( 'div' );
	// A fixed id, so Ariakit (which names an id-less portal element) leaves it alone.
	root.id = 'eo-portal';
	root.className = 'eo-root eo-portal';
	root.setAttribute( 'data-eo-portal', '' );
	doc.body.appendChild( root );
	return root;
}

/** The portal root for Ariakit's `portalElement`, or null outside an OrbitProvider. */
export function usePortal(): HTMLElement | null {
	return useContext( OrbitContext )?.portalElement ?? null;
}

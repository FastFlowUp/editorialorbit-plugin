/**
 * mount(): renders a screen into its server-rendered `.eo-root` node with an
 * OrbitProvider wired to WordPress (architecture §7, EO-DS-013):
 * translated messages, `wp.a11y.speak` as `announce`, and the site's dates; plus the
 * root's ToastRegion and ConfirmHost for `useToast()` and `useConfirm()`.
 */
import { createRoot } from '@wordpress/element';
import { speak } from '@wordpress/a11y';
import type { ElementType, ReactNode } from 'react';
import { ConfirmHost, OrbitProvider, ToastRegion } from '@editorialorbit/ui';
import { wpMessages } from './wpMessages';
import { wpDateAdapter } from './wpDateAdapter';

export interface MountOptions {
	/** Development warnings; on unless this is a production build. */
	strict?: boolean;
	/** Link component; defaults to `<a href>`. */
	linkComponent?: ElementType;
	/** The user's keyboard-shortcuts setting (kbd.md); on by default. */
	shortcutsEnabled?: boolean;
	/** Whether the site shows avatars (Settings › Discussion); off by default. */
	avatarPhotos?: boolean;
}

export interface MountedRoot {
	unmount: () => void;
}

export function mount(
	target: string | HTMLElement,
	element: ReactNode,
	options: MountOptions = {}
): MountedRoot | undefined {
	const node =
		typeof target === 'string'
			? document.querySelector< HTMLElement >( target )
			: target;
	if ( ! node ) {
		return undefined;
	}
	node.classList.add( 'eo-root' );
	const root = createRoot( node );
	root.render(
		<OrbitProvider
			messages={ wpMessages() }
			announce={ ( message, politeness ) => speak( message, politeness ) }
			dateAdapter={ wpDateAdapter() }
			linkComponent={ options.linkComponent }
			strict={ options.strict ?? process.env.NODE_ENV !== 'production' }
			shortcutsEnabled={ options.shortcutsEnabled }
			avatarPhotos={ options.avatarPhotos }
		>
			{ element }
			<ToastRegion />
			<ConfirmHost />
		</OrbitProvider>
	);
	node.setAttribute( 'data-orbit-ready', '' );
	return { unmount: () => root.unmount() };
}

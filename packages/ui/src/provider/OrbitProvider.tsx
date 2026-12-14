/**
 * OrbitProvider: messages, announcements, dates, links and the portal root for every
 * Orbit UI component (architecture §7, EO-DS-013).
 */
import { useContext, useMemo, useRef, useState } from 'react';
import type { ElementType, ReactNode } from 'react';
import { createLiveRegionAnnouncer } from './announce';
import type { Announce } from './announce';
import { OrbitContext } from './context';
import type { OrbitContextValue } from './context';
import { createIntlDateAdapter } from './dateAdapter';
import type { DateAdapter } from './dateAdapter';
import { defaultMessages, resolveMessages } from './messages';
import type { OrbitMessages } from './messages';
import {
	createConfirmStore,
	createToastStore,
	NO_CONFIRM_HOST_WARNING,
} from './feedback';
import { getPortalRoot } from './usePortal';
import { createLocalStorage } from './storage';
import type { OrbitStorage } from './storage';

export interface OrbitProviderProps {
	children?: ReactNode;
	/** Built-in strings; missing keys fall back to English (with a warning when `strict`). */
	messages?: Partial< OrbitMessages >;
	/** Screen-reader announcer; defaults to Orbit UI's own live regions. */
	announce?: Announce;
	/** Dates in the site's time zone and format; defaults to the browser's `Intl`. */
	dateAdapter?: DateAdapter;
	/** Link component; defaults to a plain `<a>`. */
	linkComponent?: ElementType;
	/** Development warnings. */
	strict?: boolean;
	/** Overlay root; defaults to the shared `body > div.eo-root.eo-portal`. */
	portalElement?: HTMLElement | null;
	/** `false` when the user turned keyboard shortcuts off: single-key `Kbd` hide (kbd.md). */
	shortcutsEnabled?: boolean;
	/** Lets `Avatar` show `src` photos (avatar.md); off by default. */
	avatarPhotos?: boolean;
	/** Remembered UI state (Fold `persistKey`); defaults to the browser's localStorage. */
	storage?: OrbitStorage;
}

const consoleWarn = ( message: string ) => {
	// eslint-disable-next-line no-console
	console.warn( message );
};

export function OrbitProvider( {
	children,
	messages,
	announce,
	dateAdapter,
	linkComponent = 'a',
	strict = false,
	portalElement,
	shortcutsEnabled = true,
	avatarPhotos = false,
	storage,
}: OrbitProviderProps ) {
	const [ portal ] = useState< HTMLElement | null >( () => {
		if ( portalElement !== undefined ) {
			return portalElement;
		}
		return typeof document === 'undefined'
			? null
			: getPortalRoot( document );
	} );

	// The latest messages, read when a toast needs its built-in "Undo" label.
	const messagesRef = useRef< OrbitMessages >( defaultMessages );
	const [ toasts ] = useState( () =>
		createToastStore( () => messagesRef.current.undo )
	);
	const [ confirms ] = useState( () =>
		createConfirmStore( () => consoleWarn( NO_CONFIRM_HOST_WARNING ) )
	);

	const resolvedMessages = useMemo(
		() =>
			messages
				? resolveMessages( messages, { strict, warn: consoleWarn } )
				: { ...defaultMessages },
		[ messages, strict ]
	);

	messagesRef.current = resolvedMessages;

	const resolvedAnnounce = useMemo< Announce >( () => {
		if ( announce ) {
			return announce;
		}
		if ( portal ) {
			return createLiveRegionAnnouncer( portal );
		}
		return () => {};
	}, [ announce, portal ] );

	const resolvedDates = useMemo(
		() => dateAdapter ?? createIntlDateAdapter(),
		[ dateAdapter ]
	);

	const [ defaultStorage ] = useState( createLocalStorage );
	const resolvedStorage = storage ?? defaultStorage;

	const value = useMemo< OrbitContextValue >(
		() => ( {
			messages: resolvedMessages,
			announce: resolvedAnnounce,
			dateAdapter: resolvedDates,
			linkComponent,
			strict,
			portalElement: portal,
			warn: strict ? consoleWarn : () => {},
			shortcutsEnabled,
			avatarPhotos,
			storage: resolvedStorage,
			toasts,
			confirms,
		} ),
		[
			resolvedMessages,
			resolvedAnnounce,
			resolvedDates,
			linkComponent,
			strict,
			portal,
			shortcutsEnabled,
			avatarPhotos,
			resolvedStorage,
			toasts,
			confirms,
		]
	);

	return (
		<OrbitContext.Provider value={ value }>
			{ children }
		</OrbitContext.Provider>
	);
}

/** The Orbit UI context. Throws outside an OrbitProvider (or OrbitRoot). */
export function useOrbit(): OrbitContextValue {
	const value = useContext( OrbitContext );
	if ( ! value ) {
		throw new Error(
			'Orbit UI components must be rendered inside <OrbitProvider> or <OrbitRoot>.'
		);
	}
	return value;
}

export const useMessages = (): OrbitMessages => useOrbit().messages;
export const useAnnounce = (): Announce => useOrbit().announce;
export const useDateAdapter = (): DateAdapter => useOrbit().dateAdapter;
export const useLinkComponent = (): ElementType => useOrbit().linkComponent;
export const useOrbitStorage = (): OrbitStorage => useOrbit().storage;

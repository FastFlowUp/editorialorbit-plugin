/**
 * The Orbit UI context shared by OrbitProvider and the hooks.
 */
import { createContext } from 'react';
import type { ElementType } from 'react';
import type { Announce } from './announce';
import type { DateAdapter } from './dateAdapter';
import type { ConfirmStore, ToastStore } from './feedback';
import type { OrbitMessages } from './messages';
import type { OrbitStorage } from './storage';

export interface OrbitContextValue {
	messages: OrbitMessages;
	announce: Announce;
	dateAdapter: DateAdapter;
	/** Renders links: `<a href>` in wp-admin, the router's link in the standalone app. */
	linkComponent: ElementType;
	/** Development warnings on (two primary buttons, IconButton without a label …). */
	strict: boolean;
	/** `body > div.eo-root.eo-portal`, or null when rendered without a DOM. */
	portalElement: HTMLElement | null;
	/** Logs a development warning when `strict` is on. */
	warn: ( message: string ) => void;
	/** The toast queue behind `useToast()`, shown by `ToastRegion` (toast.md). */
	toasts: ToastStore;
	/** The confirm behind `useConfirm()`, shown by `ConfirmHost` (dialog.md). */
	confirms: ConfirmStore;
	/** Keyboard shortcuts on (WCAG 2.1.4); when off, single-key `Kbd` and `Shortcut` hide. */
	shortcutsEnabled: boolean;
	/** Avatar photos (Gravatar) allowed; off by default, so no external requests. */
	avatarPhotos: boolean;
	/** Remembered UI state (Fold `persistKey`); the plugin stores it in user meta. */
	storage: OrbitStorage;
}

export const OrbitContext = createContext< OrbitContextValue | null >( null );

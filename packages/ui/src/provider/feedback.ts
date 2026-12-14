/**
 * The toast queue and the promise-style confirm behind `useToast()` and `useConfirm()`
 * (toast.md, dialog.md, patterns/notifications-toasts.md).
 *
 * Both are small stores that OrbitProvider creates once per root. Screens raise toasts
 * and confirms through the hooks; `ToastRegion` and `ConfirmHost` (rendered by
 * OrbitRoot and `mount()`) show them. The stores hold no React components, so the
 * provider never imports a component.
 */
import { useContext, useMemo } from 'react';
import type { ReactNode } from 'react';
import { OrbitContext } from './context';

export type ToastVariant = 'neutral' | 'success' | 'undo' | 'error';

export interface ToastAction {
	label: string;
	onAction: () => void | Promise< void >;
}

export interface ToastOptions {
	/** `neutral` (default), `success`, `undo` (8 s) or `error` (sticky). */
	variant?: ToastVariant;
	/** 1–3 words, past tense: "Saved", "3 tasks moved". */
	message: ReactNode;
	/** One action only: Undo, View, Try again. */
	action?: ToastAction;
	/** Milliseconds, or `'sticky'`; defaults from the variant. */
	duration?: number | 'sticky';
	/** Called on timeout, ✕ or Esc. */
	onDismiss?: () => void;
	/**
	 * Called once when the window closes without the action being used: on timeout,
	 * ✕, Esc, or when a newer toast commits it (R51e: the approval notification is
	 * sent then). Never called after Undo.
	 */
	onExpire?: () => void;
	/**
	 * Shorthand for an Undo toast: sets `variant: 'undo'` and an "Undo" action that
	 * calls this. When it settles the toast is replaced by "Undone".
	 */
	onUndo?: () => void | Promise< void >;
}

export interface ToastRecord extends Omit< ToastOptions, 'onUndo' > {
	id: string;
	variant: ToastVariant;
}

/** Why a toast left the screen. */
export type ToastCloseReason = 'timeout' | 'dismiss' | 'action' | 'replace';

export interface ToastStore {
	show: ( options: ToastOptions ) => string;
	/** Removes a toast (visible or waiting) as dismissed by the person. */
	dismiss: ( id: string ) => void;
	/** Used by ToastRegion: closes the visible toast for a reason. */
	close: ( id: string, reason: ToastCloseReason ) => void;
	/** The visible toast, or null. */
	getVisible: () => ToastRecord | null;
	subscribe: ( listener: () => void ) => () => void;
}

/**
 * One visible toast at a time (toast.md "Variants and sizes"). A new toast replaces the
 * visible one, which commits a replaced Undo; but an Undo toast is never replaced by a
 * plain confirmation within its window: that one waits behind it
 * (notifications-toasts.md "One at a time").
 */
export function createToastStore( undoLabel: () => string ): ToastStore {
	let visible: ToastRecord | null = null;
	let waiting: ToastRecord[] = [];
	let counter = 0;
	const listeners = new Set< () => void >();

	const emit = () => listeners.forEach( ( listener ) => listener() );

	const finish = ( record: ToastRecord, reason: ToastCloseReason ) => {
		if ( reason === 'timeout' || reason === 'dismiss' ) {
			record.onDismiss?.();
		}
		if ( reason !== 'action' ) {
			record.onExpire?.();
		}
	};

	const close = ( id: string, reason: ToastCloseReason ) => {
		if ( visible?.id === id ) {
			const record = visible;
			visible = waiting.shift() ?? null;
			finish( record, reason );
			emit();
			return;
		}
		const record = waiting.find( ( item ) => item.id === id );
		if ( record ) {
			waiting = waiting.filter( ( item ) => item !== record );
			finish( record, reason );
			emit();
		}
	};

	const show = ( { onUndo, ...options }: ToastOptions ): string => {
		counter += 1;
		const id = `eo-toast-${ counter }`;
		const record: ToastRecord = {
			...options,
			id,
			variant: options.variant ?? ( onUndo ? 'undo' : 'neutral' ),
		};
		if ( onUndo && ! record.action ) {
			record.action = { label: undoLabel(), onAction: onUndo };
		}
		const plain =
			record.variant === 'neutral' || record.variant === 'success';
		if ( visible && visible.variant === 'undo' && plain ) {
			waiting.push( record );
			emit();
			return id;
		}
		const replaced = visible;
		visible = record;
		if ( replaced ) {
			finish( replaced, 'replace' );
		}
		emit();
		return id;
	};

	return {
		show,
		close,
		dismiss: ( id ) => close( id, 'dismiss' ),
		getVisible: () => visible,
		subscribe: ( listener ) => {
			listeners.add( listener );
			return () => {
				listeners.delete( listener );
			};
		},
	};
}

export interface ConfirmOptions {
	/** A question that names the thing: "Unpublish from blog.lumen.com?". */
	title: string;
	/** One or two sentences on what happens and what doesn't. */
	description?: ReactNode;
	/** The action verb: "Unpublish", "Pause publishing". Never "OK" or "Yes". */
	confirmLabel: string;
	/** `danger` for destructive actions (red primary, `alertdialog`, focus on Cancel). */
	tone?: 'default' | 'danger';
	cancelLabel?: string;
	size?: 'sm' | 'md' | 'lg';
}

export interface ConfirmRequest {
	id: number;
	options: ConfirmOptions;
	resolve: ( confirmed: boolean ) => void;
}

export interface ConfirmStore {
	request: ( options: ConfirmOptions ) => Promise< boolean >;
	getCurrent: () => ConfirmRequest | null;
	/** ConfirmHost registers itself; without a host a confirm resolves `false`. */
	attachHost: () => () => void;
	subscribe: ( listener: () => void ) => () => void;
}

export const NO_CONFIRM_HOST_WARNING =
	'Orbit UI: useConfirm() needs a <ConfirmHost /> (OrbitRoot and mount() render one).';

export function createConfirmStore( warn: () => void ): ConfirmStore {
	let current: ConfirmRequest | null = null;
	let hosts = 0;
	let counter = 0;
	const listeners = new Set< () => void >();
	const emit = () => listeners.forEach( ( listener ) => listener() );

	return {
		request: ( options ) =>
			new Promise< boolean >( ( resolve ) => {
				if ( ! hosts ) {
					warn();
					resolve( false );
					return;
				}
				// One modal at a time (overlays.md "Nesting"): an open confirm is cancelled.
				current?.resolve( false );
				counter += 1;
				const request: ConfirmRequest = {
					id: counter,
					options,
					resolve: ( confirmed ) => {
						if ( current === request ) {
							current = null;
							emit();
						}
						resolve( confirmed );
					},
				};
				current = request;
				emit();
			} ),
		getCurrent: () => current,
		attachHost: () => {
			hosts += 1;
			return () => {
				hosts -= 1;
			};
		},
		subscribe: ( listener ) => {
			listeners.add( listener );
			return () => {
				listeners.delete( listener );
			};
		},
	};
}

function useFeedback() {
	const value = useContext( OrbitContext );
	if ( ! value ) {
		throw new Error(
			'Orbit UI components must be rendered inside <OrbitProvider> or <OrbitRoot>.'
		);
	}
	return value;
}

/**
 * `const toast = useToast(); toast.show( { message: 'Saved' } )` → id;
 * `toast.dismiss( id )`. Shown by the root's `<ToastRegion />`.
 */
export function useToast(): Pick< ToastStore, 'show' | 'dismiss' > {
	const { toasts } = useFeedback();
	return useMemo(
		() => ( { show: toasts.show, dismiss: toasts.dismiss } ),
		[ toasts ]
	);
}

/**
 * Promise-style confirm for code that used `confirm()`:
 * `if ( await confirm( { title, confirmLabel: 'Unpublish', tone: 'danger' } ) ) …`.
 */
export function useConfirm(): (
	options: ConfirmOptions
) => Promise< boolean > {
	return useFeedback().confirms.request;
}

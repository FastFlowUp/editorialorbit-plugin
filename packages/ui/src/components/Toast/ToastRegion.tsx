/**
 * ToastRegion: shows the root's toast queue (toast.md "Keyboard and ARIA").
 *
 * One per root: OrbitRoot and `mount()` render it. It renders nothing while the queue
 * is empty, otherwise a labelled `region` in the portal root at the bottom centre with
 * the one visible toast. `F6` moves focus into the region and back (the toast never
 * steals focus); `Alt` + `Z` runs the visible Undo (notifications-toasts.md). After
 * Undo the toast is replaced by "Undone"; a failed Undo shows an error toast.
 */
import { useEffect, useRef, useSyncExternalStore } from 'react';
import { cx } from '../../internal/cx';
import { OrbitPortal } from '../../provider/OrbitPortal';
import { useOrbit } from '../../provider/OrbitProvider';
import type { ToastRecord } from '../../provider/feedback';
import { Toast } from './Toast';

export interface ToastRegionProps {
	className?: string;
}

const FOCUSABLE = 'button:not([disabled]), [href]';

function messageOf( reason: unknown ): string {
	if ( reason instanceof Error ) {
		return reason.message;
	}
	return typeof reason === 'string' ? reason : '';
}

export function ToastRegion( { className }: ToastRegionProps ) {
	const { toasts, messages } = useOrbit();
	const visible = useSyncExternalStore(
		toasts.subscribe,
		toasts.getVisible,
		toasts.getVisible
	);
	const regionRef = useRef< HTMLDivElement | null >( null );
	const returnTo = useRef< HTMLElement | null >( null );

	const runAction = ( record: ToastRecord ) => {
		const action = record.action;
		if ( ! action ) {
			return undefined;
		}
		const done = () => {
			const hadFocus = regionRef.current?.contains(
				regionRef.current.ownerDocument.activeElement
			);
			toasts.close( record.id, 'action' );
			if ( record.variant === 'undo' ) {
				toasts.show( { message: messages.undone } );
			}
			if ( hadFocus ) {
				returnTo.current?.focus();
			}
		};
		const fail = ( reason: unknown ) => {
			toasts.close( record.id, 'action' );
			const message =
				messageOf( reason ) ||
				( record.variant === 'undo' ? messages.undoFailed : '' );
			if ( message ) {
				toasts.show( { variant: 'error', message } );
			}
		};
		let result: void | Promise< void >;
		try {
			result = action.onAction();
		} catch ( reason ) {
			fail( reason );
			return undefined;
		}
		if ( result && typeof result.then === 'function' ) {
			return result.then( done, fail );
		}
		done();
		return undefined;
	};

	const latest = useRef< {
		visible: ToastRecord | null;
		run: typeof runAction;
	} >( { visible, run: runAction } );
	latest.current = { visible, run: runAction };

	useEffect( () => {
		if ( ! visible ) {
			return;
		}
		const doc = regionRef.current?.ownerDocument ?? document;
		const onKeyDown = ( event: KeyboardEvent ) => {
			const region = regionRef.current;
			const current = latest.current.visible;
			if ( event.defaultPrevented || ! region || ! current ) {
				return;
			}
			if (
				event.key === 'F6' &&
				! event.altKey &&
				! event.ctrlKey &&
				! event.metaKey
			) {
				event.preventDefault();
				if ( region.contains( doc.activeElement ) ) {
					returnTo.current?.focus();
					return;
				}
				returnTo.current = doc.activeElement as HTMLElement | null;
				const toast =
					region.querySelector< HTMLElement >( '.eo-toast' );
				const target =
					toast?.querySelector< HTMLElement >( FOCUSABLE ) ?? toast;
				target?.focus();
				return;
			}
			if (
				event.altKey &&
				! event.ctrlKey &&
				! event.metaKey &&
				event.code === 'KeyZ' &&
				current.variant === 'undo' &&
				current.action
			) {
				event.preventDefault();
				latest.current.run( current );
			}
		};
		doc.addEventListener( 'keydown', onKeyDown );
		return () => doc.removeEventListener( 'keydown', onKeyDown );
	}, [ visible ] );

	if ( ! visible ) {
		return null;
	}

	return (
		<OrbitPortal>
			<div
				ref={ regionRef }
				role="region"
				aria-label={ messages.notifications }
				className={ cx( 'eo-toast-region', className ) }
			>
				<Toast
					key={ visible.id }
					variant={ visible.variant }
					message={ visible.message }
					duration={ visible.duration }
					action={
						visible.action && {
							label: visible.action.label,
							onAction: () => runAction( visible ),
						}
					}
					onDismiss={ () => toasts.close( visible.id, 'dismiss' ) }
				/>
			</div>
		</OrbitPortal>
	);
}

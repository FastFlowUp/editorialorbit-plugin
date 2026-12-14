/**
 * Toast (components/toast.md): a short confirmation after an action, with Undo when the
 * action can be reversed (ux-guidelines §10, R51e).
 *
 * The toast owns its timer: 5 s (`--eo-motion-delay-toast`), 8 s for `undo`
 * (`--eo-motion-delay-undo`), sticky for `error`. The timer pauses while the toast is
 * hovered or has focus and resumes with the time that was left (WCAG 2.2.1,
 * TC-DS-006b). Its text is announced through `announce()`: politely, assertively for
 * `error` (TC-DS-006d). Screens don't render it directly: they call `useToast().show()`
 * and the root's `ToastRegion` shows one toast at a time.
 */
import { forwardRef, useEffect, useRef, useState } from 'react';
import type {
	FocusEvent,
	HTMLAttributes,
	KeyboardEvent,
	ReactNode,
} from 'react';
import { cx } from '../../internal/cx';
import { useMergedRef } from '../../internal/useMergedRef';
import { StatusGlyph } from '../../internal/StatusGlyph';
import { IconClose } from '../../icons';
import { useAnnounce, useMessages } from '../../provider/OrbitProvider';
import type { ToastAction, ToastVariant } from '../../provider/feedback';
import { IconButton } from '../../primitives/IconButton';
import { Spinner } from '../../primitives/Spinner';
import { tokens } from '../../tokens';
import './Toast.css';

export const TOAST_DURATION = parseInt( tokens.motion.delay.toast, 10 );
export const UNDO_DURATION = parseInt( tokens.motion.delay.undo, 10 );

export interface ToastProps
	extends Omit< HTMLAttributes< HTMLDivElement >, 'role' | 'children' > {
	variant?: ToastVariant;
	/** 1–3 words, past tense, no full stop. */
	message: ReactNode;
	/** One action only (Undo, View, Try again). */
	action?: ToastAction;
	/** Milliseconds or `'sticky'`; defaults from the variant. */
	duration?: number | 'sticky';
	/** Called on timeout, ✕ or Esc. */
	onDismiss?: () => void;
	/** Appended to `eo-toast`; the ref is forwarded to the toast element. */
	className?: string;
}

/** The variant's window in ms, or null when the toast stays until dismissed. */
export function toastDuration(
	variant: ToastVariant,
	duration?: number | 'sticky'
): number | null {
	if ( duration === 'sticky' ) {
		return null;
	}
	if ( typeof duration === 'number' ) {
		return duration;
	}
	if ( variant === 'error' ) {
		return null;
	}
	return variant === 'undo' ? UNDO_DURATION : TOAST_DURATION;
}

export const Toast = forwardRef< HTMLDivElement, ToastProps >( function Toast(
	{
		variant = 'neutral',
		message,
		action,
		duration,
		onDismiss,
		className,
		onMouseEnter,
		onMouseLeave,
		onFocus,
		onBlur,
		onKeyDown,
		...rest
	},
	forwardedRef
) {
	const messages = useMessages();
	const announce = useAnnounce();
	const local = useRef< HTMLDivElement | null >( null );
	const ref = useMergedRef( forwardedRef, local );
	const messageRef = useRef< HTMLSpanElement | null >( null );
	const [ hovered, setHovered ] = useState( false );
	const [ focused, setFocused ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const windowMs = toastDuration( variant, duration );
	const remaining = useRef( windowMs ?? 0 );
	const dismissRef = useRef( onDismiss );
	dismissRef.current = onDismiss;
	const mounted = useRef( true );

	useEffect(
		() => () => {
			mounted.current = false;
		},
		[]
	);

	// Announced once, when the toast appears (wp.a11y.speak is the reliable live region).
	useEffect( () => {
		const text = messageRef.current?.textContent ?? '';
		if ( text ) {
			announce( text, variant === 'error' ? 'assertive' : 'polite' );
		}
		// Only on mount: a toast is replaced, not updated.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	const paused = hovered || focused || busy;
	useEffect( () => {
		if ( windowMs === null || paused ) {
			return;
		}
		const started = Date.now();
		const timer = setTimeout(
			() => dismissRef.current?.(),
			Math.max( 0, remaining.current )
		);
		return () => {
			clearTimeout( timer );
			remaining.current -= Date.now() - started;
		};
	}, [ windowMs, paused ] );

	const runAction = () => {
		if ( ! action || busy ) {
			return;
		}
		const result = action.onAction();
		if ( result && typeof result.then === 'function' ) {
			// The action button gives way to a Spinner: keep focus inside the toast.
			if (
				local.current?.contains(
					local.current.ownerDocument.activeElement
				)
			) {
				local.current.focus();
			}
			setBusy( true );
			const settle = () => {
				if ( mounted.current ) {
					setBusy( false );
				}
			};
			result.then( settle, settle );
		}
	};

	const handleKeyDown = ( event: KeyboardEvent< HTMLDivElement > ) => {
		onKeyDown?.( event );
		if ( ! event.defaultPrevented && event.key === 'Escape' ) {
			event.preventDefault();
			dismissRef.current?.();
		}
	};

	const handleBlur = ( event: FocusEvent< HTMLDivElement > ) => {
		onBlur?.( event );
		if (
			! event.currentTarget.contains( event.relatedTarget as Node | null )
		) {
			setFocused( false );
		}
	};

	let glyph: ReactNode = null;
	if ( variant === 'success' || variant === 'error' ) {
		glyph = <StatusGlyph kind={ variant } className="eo-toast__glyph" />;
	} else {
		// Round 6: every toast leads with its tile; neutral and undo take the info mark.
		glyph = <StatusGlyph kind="info" className="eo-toast__glyph" />;
	}

	return (
		// The status pauses its timer while hovered or focused and closes on Esc
		// (toast.md); its buttons are the controls.
		// eslint-disable-next-line jsx-a11y/no-noninteractive-element-interactions
		<div
			ref={ ref }
			className={ cx( 'eo-toast', `eo-toast--${ variant }`, className ) }
			role="status"
			tabIndex={ -1 }
			aria-busy={ busy || undefined }
			data-paused={ paused || undefined }
			onMouseEnter={ ( event ) => {
				onMouseEnter?.( event );
				setHovered( true );
			} }
			onMouseLeave={ ( event ) => {
				onMouseLeave?.( event );
				setHovered( false );
			} }
			onFocus={ ( event ) => {
				onFocus?.( event );
				setFocused( true );
			} }
			onBlur={ handleBlur }
			onKeyDown={ handleKeyDown }
			{ ...rest }
		>
			{ glyph }
			<span className="eo-toast__message" ref={ messageRef }>
				{ message }
			</span>
			{ action &&
				( busy ? (
					<Spinner
						size="sm"
						aria-hidden="true"
						className="eo-toast__spinner"
					/>
				) : (
					<button
						type="button"
						className="eo-toast__action"
						onClick={ runAction }
					>
						{ action.label }
					</button>
				) ) }
			{ windowMs === null && (
				<IconButton
					icon={ IconClose }
					label={ messages.dismiss }
					size="sm"
					tooltip={ false }
					className="eo-toast__dismiss"
					onClick={ () => dismissRef.current?.() }
				/>
			) }
		</div>
	);
} );

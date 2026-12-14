/**
 * Dialog (components/dialog.md): a modal window for one decision or one short form.
 *
 * Built on Ariakit `Dialog` in the shared portal root, above the admin bar and below
 * the WordPress media modal (`--eo-z-dialog`). Focus moves to the first field, or to
 * Cancel for destructive confirms and to the primary for others; `Tab` stays inside;
 * the page behind is `inert`; `Esc`, Cancel or ✕ close it and focus returns to the
 * element that opened it, or to the page heading when that element is gone
 * (EO-DS-005, TC-DS-005).
 *
 * The primary action runs `onAction`; a returned promise shows a Spinner, makes the
 * fields read-only and blocks Esc and ✕ until it settles. A rejection keeps the dialog
 * open with the input and shows an error Banner at the top of the body. An action that
 * returns or resolves `false` keeps the dialog open (a step that shows its result in the
 * same dialog, e.g. Learn the brand voice from posts). With edits,
 * Esc and ✕ ask "Discard changes?" and the scrim does nothing (overlays.md).
 */
import {
	Dialog as AriakitDialog,
	DialogDescription,
	DialogHeading,
} from '@ariakit/react';
import {
	forwardRef,
	useEffect,
	useId,
	useLayoutEffect,
	useRef,
	useState,
} from 'react';
import type {
	HTMLAttributes,
	KeyboardEvent,
	ReactNode,
	RefObject,
} from 'react';
import { cx } from '../../internal/cx';
import { DiscardPrompt, useDiscardGuard } from '../../internal/DiscardGuard';
import {
	fallbackFocus,
	firstField,
	inertProps,
	messageOf,
	persistentElements,
	trapTab,
} from '../../internal/overlay';
import { useHostDir } from '../../internal/useHostDir';
import { IconClose } from '../../icons';
import { useMessages } from '../../provider/OrbitProvider';
import { usePortal } from '../../provider/usePortal';
import { Button } from '../../primitives/Button';
import { IconButton } from '../../primitives/IconButton';
import { Banner } from '../Banner';
import './Dialog.css';

export interface DialogPrimaryAction {
	/** The action verb: "Unpublish", "Save as template". Never "OK". */
	label: string;
	/** Return or resolve `false` to stay open (the dialog's next step). */
	onAction: () => Promise< void | false > | void | false;
	/** `danger` for destructive actions: red primary, `alertdialog`, focus on Cancel. */
	tone?: 'default' | 'danger';
	/** While set the primary is `aria-disabled` and pressing it explains why. */
	disabledReason?: string;
}

export interface DialogProps
	extends Omit< HTMLAttributes< HTMLDivElement >, 'title' | 'role' > {
	open?: boolean;
	onOpenChange?: ( open: boolean ) => void;
	/** A question that names the thing for confirms; a noun for forms. */
	title: string;
	description?: ReactNode;
	/** `sm` 440px, `md` 560px (default), `lg` 600px; full screen under 600px. */
	size?: 'sm' | 'md' | 'lg';
	primaryAction?: DialogPrimaryAction;
	/** Defaults to "Cancel" ("Close" when there is no primary action). */
	cancelLabel?: string;
	/** A text link on the left of the footer. */
	footerStart?: ReactNode;
	/** Overrides where focus goes on open. */
	initialFocus?: RefObject< HTMLElement | null >;
	/** Where focus goes after closing; defaults to the element that opened it. */
	finalFocus?: RefObject< HTMLElement | null >;
	/** Clicking the scrim closes; forced off while the form has edits. */
	dismissOnScrim?: boolean;
	/** Body: fields and text. */
	children?: ReactNode;
	/** Appended to `eo-dialog`; the ref is forwarded to the surface. */
	className?: string;
}

/** Internal: lets ConfirmDialog show why its primary can't run yet. */
export interface DialogInternalProps extends DialogProps {
	onBlockedPress?: () => void;
}

export const DialogFrame = forwardRef< HTMLDivElement, DialogInternalProps >(
	function DialogFrame(
		{
			open = false,
			onOpenChange,
			title,
			description,
			size = 'md',
			primaryAction,
			cancelLabel,
			footerStart,
			initialFocus,
			finalFocus,
			dismissOnScrim = true,
			children,
			className,
			onBlockedPress,
			...rest
		},
		ref
	) {
		const messages = useMessages();
		const portalElement = usePortal();
		const guard = useDiscardGuard( open );
		const { hostRef, dir } = useHostDir();
		// The element that had focus when it opened: focus returns there (WCAG 2.4.3).
		const opener = useRef< HTMLElement | null >( null );
		useLayoutEffect( () => {
			if ( open ) {
				const active = hostRef.current?.ownerDocument.activeElement;
				opener.current =
					active instanceof HTMLElement && active.tagName !== 'BODY'
						? active
						: null;
			}
		}, [ open, hostRef ] );
		const [ busy, setBusy ] = useState( false );
		const [ error, setError ] = useState( '' );
		const [ explained, setExplained ] = useState( false );
		const bodyRef = useRef< HTMLDivElement | null >( null );
		const cancelRef = useRef< HTMLButtonElement | null >( null );
		const primaryRef = useRef< HTMLButtonElement | null >( null );
		const mounted = useRef( true );
		const reasonId = useId();

		useEffect(
			() => () => {
				mounted.current = false;
			},
			[]
		);

		useEffect( () => {
			if ( open ) {
				setError( '' );
				setExplained( false );
				setBusy( false );
			}
		}, [ open ] );

		useEffect( () => {
			if ( ! primaryAction?.disabledReason ) {
				setExplained( false );
			}
		}, [ primaryAction?.disabledReason ] );

		const danger = primaryAction?.tone === 'danger';
		const close = () => onOpenChange?.( false );

		const runPrimary = () => {
			if ( ! primaryAction || busy ) {
				return;
			}
			if ( primaryAction.disabledReason ) {
				if ( onBlockedPress ) {
					onBlockedPress();
				} else {
					setExplained( true );
				}
				return;
			}
			setError( '' );
			let result: void | false | Promise< void | false >;
			try {
				result = primaryAction.onAction();
			} catch ( reason ) {
				setError( messageOf( reason ) );
				return;
			}
			if ( false === result ) {
				return;
			}
			if ( ! result || typeof result.then !== 'function' ) {
				close();
				return;
			}
			setBusy( true );
			result.then(
				( value ) => {
					if ( mounted.current ) {
						setBusy( false );
						if ( false !== value ) {
							close();
						}
					}
				},
				( reason: unknown ) => {
					if ( mounted.current ) {
						setBusy( false );
						setError( messageOf( reason ) );
					}
				}
			);
		};

		const pickInitialFocus = (): HTMLElement | null =>
			initialFocus?.current ??
			firstField( bodyRef.current ) ??
			( danger || ! primaryAction
				? cancelRef.current
				: primaryRef.current ) ??
			cancelRef.current;

		const handleBodyKeyDown = (
			event: KeyboardEvent< HTMLDivElement >
		) => {
			if ( event.key !== 'Enter' || event.nativeEvent.isComposing ) {
				return;
			}
			const target = event.target as HTMLElement;
			const singleLine =
				target instanceof HTMLInputElement &&
				! [ 'checkbox', 'radio', 'button', 'submit', 'file' ].includes(
					target.type
				);
			const modEnter =
				target instanceof HTMLTextAreaElement &&
				( event.ctrlKey || event.metaKey );
			if ( singleLine || modEnter ) {
				event.preventDefault();
				runPrimary();
			}
		};

		const blocked = !! primaryAction?.disabledReason;
		const explainCapture = ( event: { preventDefault: () => void } ) => {
			if ( blocked && ! busy ) {
				event.preventDefault();
				runPrimary();
			}
		};

		return (
			<>
				<span ref={ hostRef } hidden />
				<AriakitDialog
					ref={ ref }
					dir={ dir }
					open={ open }
					onClose={ close }
					portal
					portalElement={ portalElement ?? undefined }
					unmountOnHide
					backdrop={ <div className="eo-dialog-backdrop" /> }
					role={ danger ? 'alertdialog' : 'dialog' }
					aria-modal="true"
					className={ cx(
						'eo-dialog',
						`eo-dialog--${ size }`,
						className
					) }
					aria-busy={ busy || undefined }
					getPersistentElements={ persistentElements }
					hideOnEscape={ () => {
						if ( busy ) {
							return false;
						}
						if ( guard.asking ) {
							guard.cancelAsk();
							return false;
						}
						return guard.requestClose();
					} }
					hideOnInteractOutside={ () =>
						dismissOnScrim && ! busy && ! guard.isDirty()
					}
					autoFocusOnShow={ () => {
						const target = pickInitialFocus();
						if ( ! target ) {
							return true;
						}
						target.focus();
						return false;
					} }
					autoFocusOnHide={ () => {
						// Focus returns to the opener; if it's gone (the row was deleted),
						// to the page heading (WCAG 2.4.3).
						const target = finalFocus?.current ?? opener.current;
						if ( target && target.isConnected ) {
							target.focus();
						} else {
							fallbackFocus(
								hostRef.current?.ownerDocument ?? undefined
							)?.focus();
						}
						return false;
					} }
					{ ...guard.surfaceProps }
					{ ...rest }
					onKeyDown={ ( event ) => {
						rest.onKeyDown?.( event );
						if (
							bodyRef.current?.contains( event.target as Node )
						) {
							handleBodyKeyDown( event );
						}
						trapTab( event );
					} }
				>
					<div className="eo-dialog__header">
						<DialogHeading
							className="eo-dialog__title"
							// The text is the children; Ariakit renders them into the h2.
							// eslint-disable-next-line jsx-a11y/heading-has-content
							render={ <h2 /> }
						>
							{ title }
						</DialogHeading>
						<IconButton
							icon={ IconClose }
							label={ messages.close }
							size="sm"
							className="eo-dialog__close"
							disabled={ busy }
							onClick={ () => {
								if ( guard.requestClose() ) {
									close();
								}
							} }
						/>
					</div>
					{ description && (
						<DialogDescription
							className="eo-dialog__description"
							render={ <div /> }
						>
							{ description }
						</DialogDescription>
					) }
					<div
						ref={ bodyRef }
						className="eo-dialog__body"
						{ ...inertProps( busy ) }
					>
						{ guard.asking && (
							<DiscardPrompt
								onKeep={ guard.cancelAsk }
								onDiscard={ close }
							/>
						) }
						{ error && (
							<Banner kind="error" className="eo-dialog__error">
								{ error }
							</Banner>
						) }
						{ children }
					</div>
					<div className="eo-dialog__footer">
						{ footerStart && (
							<div className="eo-dialog__footer-start">
								{ footerStart }
							</div>
						) }
						{ explained && primaryAction?.disabledReason && (
							<p
								className="eo-dialog__reason"
								id={ reasonId }
								role="alert"
							>
								{ primaryAction.disabledReason }
							</p>
						) }
						<Button
							ref={ cancelRef }
							variant={ primaryAction ? 'tertiary' : 'secondary' }
							disabled={ busy }
							onClick={ close }
						>
							{ cancelLabel ??
								( primaryAction
									? messages.cancel
									: messages.close ) }
						</Button>
						{ primaryAction && (
							// Captures presses on the aria-disabled primary to explain why it
							// can't run yet (dialog.md reason dialog); the button is the control.
							// eslint-disable-next-line jsx-a11y/no-static-element-interactions
							<span
								className="eo-dialog__primary"
								onClickCapture={ explainCapture }
								onKeyDownCapture={ ( event ) => {
									if (
										event.key === 'Enter' ||
										event.key === ' '
									) {
										explainCapture( event );
									}
								} }
							>
								<Button
									ref={ primaryRef }
									variant={ danger ? 'danger' : 'primary' }
									loading={ busy }
									disabled={ blocked }
									disabledReason={
										primaryAction.disabledReason
									}
									onClick={ runPrimary }
								>
									{ primaryAction.label }
								</Button>
							</span>
						) }
					</div>
				</AriakitDialog>
			</>
		);
	}
);

export const Dialog = forwardRef< HTMLDivElement, DialogProps >(
	function Dialog( props, ref ) {
		return <DialogFrame ref={ ref } { ...props } />;
	}
);

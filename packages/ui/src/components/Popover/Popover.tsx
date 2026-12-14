/**
 * Popover (components/popover.md): a small floating panel attached to a control.
 *
 * Built on Ariakit `Popover` (Floating UI positioning: it flips and shifts to stay in
 * view) in the shared portal root at `--eo-z-popover`. Non-modal by default: focus
 * moves in to the first field (or the title), `Tab` past the end closes it and carries
 * on, clicking outside closes it, `Esc` closes it and returns focus to the trigger
 * (EO-DS-005, TC-DS-005e). `modal` traps focus (quick create). `hover` is the `peek`
 * hover card (Ariakit `Hovercard`): opens after the tooltip delay, stays while hovered,
 * `Esc` closes (WCAG 1.4.13).
 */
import {
	Hovercard,
	HovercardAnchor,
	HovercardProvider,
	Popover as AriakitPopover,
	PopoverDisclosure,
	PopoverHeading,
	PopoverProvider,
	usePopoverContext,
	usePopoverStore,
} from '@ariakit/react';
import type {
	PopoverProps as AriakitPopoverProps,
	PopoverStoreProps,
} from '@ariakit/react';
import { forwardRef, isValidElement, useEffect, useRef } from 'react';
import type {
	KeyboardEvent,
	ComponentPropsWithoutRef,
	HTMLAttributes,
	ReactElement,
	ReactNode,
	RefObject,
} from 'react';
import { cx } from '../../internal/cx';
import { firstField } from '../../internal/overlay';
import { useHostDir } from '../../internal/useHostDir';
import { useMergedRef } from '../../internal/useMergedRef';
import { IconClose } from '../../icons';
import { useMessages } from '../../provider/OrbitProvider';
import { usePortal } from '../../provider/usePortal';
import { IconButton } from '../../primitives/IconButton';
import { tokens } from '../../tokens';
import './Popover.css';

const PEEK_DELAY = parseInt( tokens.motion.delay.tooltip, 10 );

export type PopoverPlacement = NonNullable< PopoverStoreProps[ 'placement' ] >;

export interface PopoverProps
	extends Omit< HTMLAttributes< HTMLDivElement >, 'title' | 'role' >,
		Pick< AriakitPopoverProps, 'getAnchorRect' > {
	/** The control that opens it; wrapped in a `PopoverTrigger` unless it is one. */
	trigger: ReactElement;
	open?: boolean;
	onOpenChange?: ( open: boolean ) => void;
	/** Renders the header (a noun: "Columns"); otherwise pass `aria-label`. */
	title?: string;
	/** `sm` 280px, `md` 320px (default), `lg` 360px. */
	size?: 'sm' | 'md' | 'lg';
	placement?: PopoverPlacement;
	/** Traps focus (quick create). */
	modal?: boolean;
	/** `peek`: a read-only hover card. */
	hover?: boolean;
	/** Overrides where focus goes on open. */
	initialFocus?: RefObject< HTMLElement | null >;
	children?: ReactNode;
	/** Appended to `eo-popover`; the ref is forwarded to the surface. */
	className?: string;
}

/** The trigger: `aria-haspopup="dialog"`, `aria-expanded`, `aria-controls`. */
export const PopoverTrigger = forwardRef<
	HTMLButtonElement,
	ComponentPropsWithoutRef< typeof PopoverDisclosure >
>( function PopoverTrigger( props, ref ) {
	return (
		<PopoverDisclosure ref={ ref } aria-haspopup="dialog" { ...props } />
	);
} );

export interface PopoverHeaderProps {
	/** The heading: a noun ("Columns", "New task"). */
	title: ReactNode;
	className?: string;
}

/** Heading plus Close; `Popover` renders it for `title`. */
export function PopoverHeader( { title, className }: PopoverHeaderProps ) {
	const messages = useMessages();
	const store = usePopoverContext();
	return (
		<div className={ cx( 'eo-popover__header', className ) }>
			<PopoverHeading
				className="eo-popover__title"
				// The text is the children; Ariakit renders them into the h2.
				// eslint-disable-next-line jsx-a11y/heading-has-content
				render={ <h2 /> }
				tabIndex={ -1 }
			>
				{ title }
			</PopoverHeading>
			<IconButton
				icon={ IconClose }
				label={ messages.close }
				size="sm"
				className="eo-popover__close"
				onClick={ () => store?.hide() }
			/>
		</div>
	);
}

export interface PopoverFooterProps extends HTMLAttributes< HTMLDivElement > {
	children?: ReactNode;
}

/** Footer row: secondary on the left, the one primary on the right. */
export function PopoverFooter( { className, ...rest }: PopoverFooterProps ) {
	return (
		<div className={ cx( 'eo-popover__footer', className ) } { ...rest } />
	);
}

const FOCUSABLE =
	'button:not([disabled]), [href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

export const Popover = forwardRef< HTMLDivElement, PopoverProps >(
	function Popover(
		{
			trigger,
			open,
			onOpenChange,
			title,
			size = 'md',
			placement = 'bottom-start',
			modal = false,
			hover = false,
			initialFocus,
			getAnchorRect,
			children,
			className,
			...rest
		},
		forwardedRef
	) {
		const portalElement = usePortal();
		const surface = useRef< HTMLDivElement | null >( null );
		const ref = useMergedRef( forwardedRef, surface );
		const bodyRef = useRef< HTMLDivElement | null >( null );
		const { hostRef, dir } = useHostDir();

		const control =
			open === undefined
				? { setOpen: onOpenChange }
				: { open, setOpen: onOpenChange };
		const store = usePopoverStore( { ...control, placement } );

		const triggerElement = () =>
			store.getState().disclosureElement as HTMLElement | null;

		// Focus returns to the trigger when it closes, unless the person moved it to
		// another control (Tab past the end, a click on another button). Ariakit skips
		// this after an outside click; the popover page asks for it (TC-DS-005e).
		const isOpen = store.useState( 'open' );
		const wasOpen = useRef( false );
		useEffect( () => {
			if ( isOpen ) {
				wasOpen.current = true;
				return;
			}
			if ( ! wasOpen.current ) {
				return;
			}
			wasOpen.current = false;
			const doc = hostRef.current?.ownerDocument;
			const active = doc?.activeElement;
			if ( ! active || active === doc?.body || ! active.isConnected ) {
				(
					store.getState().disclosureElement as HTMLElement | null
				 )?.focus();
			}
		}, [ isOpen, hostRef, store ] );

		// Non-modal: Tab past the last element closes and carries on after the trigger;
		// Shift + Tab before the first closes and lands on the trigger.
		const handleKeyDown = ( event: KeyboardEvent< HTMLDivElement > ) => {
			rest.onKeyDown?.( event );
			if ( modal || event.key !== 'Tab' || event.defaultPrevented ) {
				return;
			}
			const popover = event.currentTarget;
			const doc = popover.ownerDocument;
			const inside = Array.from(
				popover.querySelectorAll< HTMLElement >( FOCUSABLE )
			);
			const active = doc.activeElement as HTMLElement | null;
			const last = inside[ inside.length - 1 ];
			const first = inside[ 0 ];
			const anchor = triggerElement();
			if ( ! anchor ) {
				return;
			}
			if (
				event.shiftKey &&
				( active === first || active === popover )
			) {
				event.preventDefault();
				store.hide();
				anchor.focus();
			} else if ( ! event.shiftKey && ( active === last || ! last ) ) {
				const page = Array.from(
					doc.querySelectorAll< HTMLElement >( FOCUSABLE )
				).filter(
					( element ) =>
						! element.closest(
							'.eo-portal, [inert], [hidden], [data-focus-trap]'
						) && ! element.hasAttribute( 'disabled' )
				);
				const next = page[ page.indexOf( anchor ) + 1 ];
				event.preventDefault();
				( next ?? anchor ).focus();
				store.hide();
			}
		};

		const pickFocus = () => {
			if ( initialFocus?.current ) {
				return initialFocus.current;
			}
			return (
				firstField( bodyRef.current ) ??
				bodyRef.current?.querySelector< HTMLElement >( FOCUSABLE ) ??
				surface.current?.querySelector< HTMLElement >(
					'.eo-popover__title'
				) ??
				null
			);
		};

		const surfaceProps = {
			ref,
			portal: true,
			portalElement: portalElement ?? undefined,
			unmountOnHide: true,
			gutter: 8,
			getAnchorRect,
			dir,
			className: cx(
				'eo-popover',
				`eo-popover--${ size }`,
				hover && 'eo-popover--peek',
				className
			),
			...rest,
		};

		const content = (
			<>
				{ title && <PopoverHeader title={ title } /> }
				<div ref={ bodyRef } className="eo-popover__body">
					{ children }
				</div>
			</>
		);

		if ( hover ) {
			return (
				<HovercardProvider
					{ ...control }
					placement={ placement }
					showTimeout={ PEEK_DELAY }
				>
					<span ref={ hostRef } hidden />
					<HovercardAnchor render={ trigger } />
					<Hovercard { ...surfaceProps }>{ content }</Hovercard>
				</HovercardProvider>
			);
		}

		const isTrigger =
			isValidElement( trigger ) && trigger.type === PopoverTrigger;

		return (
			<PopoverProvider store={ store }>
				<span ref={ hostRef } hidden />
				{ isTrigger ? trigger : <PopoverTrigger render={ trigger } /> }
				<AriakitPopover
					{ ...surfaceProps }
					modal={ modal }
					onKeyDown={ handleKeyDown }
					autoFocusOnHide={ false }
					autoFocusOnShow={ () => {
						const target = pickFocus();
						target?.focus();
						return ! target;
					} }
				>
					{ content }
				</AriakitPopover>
			</PopoverProvider>
		);
	}
);

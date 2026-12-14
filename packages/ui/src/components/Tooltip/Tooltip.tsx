/**
 * Tooltip (components/tooltip.md): a short label or description for a focusable anchor.
 *
 * - Shows at once on keyboard focus, after `delay` (500 ms, `--eo-motion-delay-tooltip`)
 *   on hover, stays while the pointer is over the anchor or the bubble, hides on `Esc`
 *   without moving focus and on pointer down (WCAG 1.4.13, TC-DS-005d).
 * - `kind="label"` names a bare anchor element through `aria-labelledby` unless it
 *   already has a name (Orbit components such as IconButton name themselves);
 *   `kind="description"` adds
 *   `aria-describedby`. Both point at a hidden copy of the text that is always in the
 *   DOM, so the name exists before the bubble renders.
 * - The bubble renders in the shared `.eo-portal` root; `shortcut` adds key caps and
 *   `aria-keyshortcuts` on the anchor.
 */
import {
	Tooltip as AriakitTooltip,
	TooltipAnchor,
	TooltipArrow,
	useTooltipStore,
} from '@ariakit/react';
import { cloneElement, forwardRef, useId } from 'react';
import type { ReactElement, ReactNode, Ref } from 'react';
import { cx } from '../../internal/cx';
import { usePortal } from '../../provider/usePortal';
import { Shortcut, toAriaKeyShortcuts } from '../../primitives/Kbd';
import { tokens } from '../../tokens';
import './Tooltip.css';

export const TOOLTIP_DELAY = parseInt( tokens.motion.delay.tooltip, 10 );

export type TooltipPlacement = 'top' | 'bottom' | 'left' | 'right';

export interface TooltipProps {
	/** Short text, no links or buttons. Empty: the anchor renders without a tooltip. */
	content: ReactNode;
	/** The anchor: one focusable element that forwards its ref. */
	children: ReactElement;
	/** `label` names the anchor; `description` adds detail to a labelled one. */
	kind?: 'label' | 'description';
	/** Key caps after the text, e.g. `['Mod', 'Shift', 'P']`. */
	shortcut?: string[];
	/** Flips to stay in view. */
	placement?: TooltipPlacement;
	/** Hover delay in ms. */
	delay?: number;
	/** On the bubble; the ref is forwarded to the anchor. */
	className?: string;
}

const NATIVE_FOCUSABLE = [ 'a', 'button', 'input', 'select', 'textarea' ];

const isEmpty = ( content: ReactNode ) =>
	content === undefined ||
	content === null ||
	content === false ||
	content === '';

export const Tooltip = forwardRef< HTMLElement, TooltipProps >(
	function Tooltip(
		{
			content,
			children,
			kind = 'label',
			shortcut,
			placement = 'top',
			delay = TOOLTIP_DELAY,
			className,
		},
		ref
	) {
		const portalElement = usePortal();
		const textId = useId();
		const store = useTooltipStore( { showTimeout: delay, placement } );

		if ( isEmpty( content ) ) {
			return ref ? cloneElement( children, { ref } ) : children;
		}

		const own = children.props as Record< string, unknown >;
		// Orbit components (IconButton, Button) name themselves; only a bare element
		// without a name gets the tooltip text as its name.
		const host = typeof children.type === 'string';
		const named =
			! host || !! own[ 'aria-label' ] || !! own[ 'aria-labelledby' ];
		// A span or div anchor (Avatar, a static StatusPill) stays out of the tab order.
		const focusable =
			! host ||
			own.tabIndex !== undefined ||
			NATIVE_FOCUSABLE.includes( children.type as string );
		const linked: Record< string, unknown > = {};
		let needsText = false;
		if ( kind === 'description' ) {
			linked[ 'aria-describedby' ] = cx(
				own[ 'aria-describedby' ] as string | undefined,
				textId
			);
			needsText = true;
		} else if ( ! named ) {
			linked[ 'aria-labelledby' ] = textId;
			needsText = true;
		}
		if ( shortcut?.length && ! own[ 'aria-keyshortcuts' ] ) {
			linked[ 'aria-keyshortcuts' ] = toAriaKeyShortcuts( shortcut );
		}
		const onPointerDown = own.onPointerDown as
			| ( ( event: unknown ) => void )
			| undefined;
		const anchor = cloneElement( children, {
			...linked,
			onPointerDown: ( event: unknown ) => {
				onPointerDown?.( event );
				store.hide();
			},
		} );

		return (
			<>
				<TooltipAnchor
					// The anchor is whatever element `children` is; Ariakit types it as a div.
					ref={ ref as Ref< HTMLDivElement > }
					store={ store }
					focusable={ focusable }
					render={ anchor }
				/>
				<AriakitTooltip
					store={ store }
					className={ cx( 'eo-tooltip', className ) }
					portal
					portalElement={ portalElement ?? undefined }
					unmountOnHide
					gutter={ 8 }
				>
					<TooltipArrow className="eo-tooltip__arrow" size={ 12 } />
					<span className="eo-tooltip__text">{ content }</span>
					{ !! shortcut?.length && (
						<Shortcut
							keys={ shortcut }
							variant="onDark"
							className="eo-tooltip__shortcut"
						/>
					) }
				</AriakitTooltip>
				{ needsText && (
					<span id={ textId } hidden>
						{ content }
					</span>
				) }
			</>
		);
	}
);

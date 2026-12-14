/**
 * Shared overlay helpers (overlays.md "Rules", architecture §6).
 */
import type { KeyboardEvent as ReactKeyboardEvent } from 'react';

/**
 * Elements that stay usable while a modal Dialog or Drawer is open: the toast region
 * (Undo must stay reachable) and the WordPress media modal, which opens above our
 * overlays for "Choose image" (z-index 160000, TC-DS-002f).
 */
export function persistentElements(): Element[] {
	if ( typeof document === 'undefined' ) {
		return [];
	}
	return Array.from(
		document.querySelectorAll(
			'.eo-toast-region, .media-modal, .media-modal-backdrop, [id^="__wp-uploader-id-"]'
		)
	);
}

const FIELD =
	'input:not([type="hidden"]):not([type="button"]):not([type="submit"]):not([disabled]), textarea:not([disabled]), select:not([disabled]), [role="combobox"], [role="switch"]:not([aria-disabled="true"]), [role="checkbox"]:not([aria-disabled="true"]), [role="radio"]:not([aria-disabled="true"])';

/** The first form field inside `container`, if there is one. */
export function firstField( container: Element | null ): HTMLElement | null {
	return container?.querySelector< HTMLElement >( FIELD ) ?? null;
}

/**
 * Where focus goes when the element that opened an overlay is gone (the row was
 * deleted): the page heading (dialog.md "Keyboard and ARIA", WCAG 2.4.3).
 */
export function fallbackFocus( doc: Document = document ): HTMLElement | null {
	const heading = doc.querySelector< HTMLElement >(
		'.eo-root:not(.eo-portal) h1, h1'
	);
	if ( heading && ! heading.hasAttribute( 'tabindex' ) ) {
		heading.setAttribute( 'tabindex', '-1' );
	}
	return heading;
}

export function messageOf( reason: unknown ): string {
	if ( reason instanceof Error ) {
		return reason.message;
	}
	return typeof reason === 'string' ? reason : '';
}

/** `inert` for React 18, which doesn't know the attribute yet. */
export const inertProps = ( on: boolean ) =>
	( on ? { inert: '' } : {} ) as Record< string, unknown >;

const TABBABLE =
	'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

/**
 * Keeps `Tab` and `Shift` + `Tab` cycling inside a modal surface. Ariakit makes the
 * page `inert`; this also holds where `inert` isn't supported.
 */
export function trapTab( event: ReactKeyboardEvent< HTMLElement > ): void {
	if ( event.key !== 'Tab' || event.defaultPrevented ) {
		return;
	}
	const container = event.currentTarget;
	const items = Array.from(
		container.querySelectorAll< HTMLElement >( TABBABLE )
	).filter(
		( element ) =>
			! element.closest( '[inert], [hidden], [aria-hidden="true"]' )
	);
	if ( ! items.length ) {
		return;
	}
	const first = items[ 0 ];
	const last = items[ items.length - 1 ];
	const active = container.ownerDocument.activeElement;
	if ( event.shiftKey && ( active === first || active === container ) ) {
		event.preventDefault();
		last.focus();
	} else if ( ! event.shiftKey && active === last ) {
		event.preventDefault();
		first.focus();
	}
}

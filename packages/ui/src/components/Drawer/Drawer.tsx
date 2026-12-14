/**
 * Drawer (components/drawer.md): a panel from the inline end for work that belongs to
 * the current page.
 *
 * Modal (default): Ariakit `Dialog` with a scrim, focus trapped, page `inert`. Non-modal
 * (`modal={false}`, Filters): a `complementary` region, no scrim, the page stays usable
 * and `F6` moves focus between the page and the drawer. On open, focus moves to the
 * first field (forms) or the title (lists); on close it returns to the opener.
 * With edits, `Esc` and ✕ ask "Discard changes?" first (EO-DS-005, TC-DS-005b).
 * 480px (`--eo-size-layout-drawer`), full screen with a back arrow under 782px.
 * `urlKey` keeps the open drawer in the URL (`&panel=<urlKey>`) so it survives reload.
 */
import { Dialog as AriakitDialog, DialogHeading } from '@ariakit/react';
import {
	forwardRef,
	useEffect,
	useLayoutEffect,
	useRef,
	useState,
} from 'react';
import type { HTMLAttributes, ReactNode, RefObject } from 'react';
import { cx } from '../../internal/cx';
import { DiscardPrompt, useDiscardGuard } from '../../internal/DiscardGuard';
import {
	fallbackFocus,
	firstField,
	persistentElements,
	trapTab,
} from '../../internal/overlay';
import { useControllableState } from '../../internal/useControllableState';
import { useHostDir } from '../../internal/useHostDir';
import { useMergedRef } from '../../internal/useMergedRef';
import { IconBack, IconClose } from '../../icons';
import { useMessages } from '../../provider/OrbitProvider';
import { usePortal } from '../../provider/usePortal';
import { IconButton } from '../../primitives/IconButton';
import './Drawer.css';

/** wp-admin's mobile breakpoint (`--eo-breakpoint-md`, 782px). */
const MOBILE_QUERY = '(max-width: 781px)';
const URL_PARAM = 'panel';

export interface DrawerProps
	extends Omit< HTMLAttributes< HTMLDivElement >, 'title' | 'role' > {
	open?: boolean;
	onOpenChange?: ( open: boolean ) => void;
	/** A noun: "Filters", "Check connection". */
	title: string;
	/** Beside the title, outside the heading: a count pill ("3 new"). */
	titleMeta?: ReactNode;
	/** `true` (default): scrim and focus trap. `false`: the page stays usable. */
	modal?: boolean;
	/** `sm` 416px (notifications), `md` 480px (default), `lg` 520px. */
	size?: 'sm' | 'md' | 'lg';
	/** Under the header: a SegmentedControl, actions. */
	toolbar?: ReactNode;
	/** Sticky footer; one primary button at most. */
	footer?: ReactNode;
	/** Right in LTR, left in RTL. */
	side?: 'end';
	/** Writes the open state to the URL as `panel=<urlKey>`. */
	urlKey?: string;
	/** Where focus goes after closing; defaults to the element that opened it. */
	finalFocus?: RefObject< HTMLElement | null >;
	/**
	 * `true` (default): a changed field makes `Esc` and ✕ ask "Discard changes?" first.
	 * `false` for content that applies as you go (the Filters panel): nothing to discard.
	 */
	guardChanges?: boolean;
	children?: ReactNode;
	/** Appended to `eo-drawer`; the ref is forwarded to the surface. */
	className?: string;
}

function urlHasPanel( key: string | undefined ): boolean {
	if ( ! key || typeof window === 'undefined' ) {
		return false;
	}
	return (
		new URL( window.location.href ).searchParams.get( URL_PARAM ) === key
	);
}

function writeUrl( key: string, open: boolean ) {
	const url = new URL( window.location.href );
	const current = url.searchParams.get( URL_PARAM );
	if ( open && current !== key ) {
		url.searchParams.set( URL_PARAM, key );
	} else if ( ! open && current === key ) {
		url.searchParams.delete( URL_PARAM );
	} else {
		return;
	}
	window.history.replaceState( window.history.state, '', url );
}

function useMediaQuery( query: string ): boolean {
	const [ matches, setMatches ] = useState( false );
	useEffect( () => {
		if ( typeof window === 'undefined' || ! window.matchMedia ) {
			return;
		}
		const list = window.matchMedia( query );
		const update = () => setMatches( list.matches );
		update();
		list.addEventListener?.( 'change', update );
		return () => list.removeEventListener?.( 'change', update );
	}, [ query ] );
	return matches;
}

export const Drawer = forwardRef< HTMLDivElement, DrawerProps >(
	function Drawer(
		{
			open,
			onOpenChange,
			title,
			titleMeta,
			modal = true,
			size = 'md',
			toolbar,
			footer,
			side = 'end',
			urlKey,
			finalFocus,
			guardChanges = true,
			children,
			className,
			...rest
		},
		forwardedRef
	) {
		const messages = useMessages();
		const portalElement = usePortal();
		const [ isOpen, setOpen ] = useControllableState(
			open,
			urlHasPanel( urlKey )
		);
		const guard = useDiscardGuard( isOpen );
		const { hostRef, dir } = useHostDir();
		// The element that had focus when it opened: focus returns there (WCAG 2.4.3).
		const opener = useRef< HTMLElement | null >( null );
		useLayoutEffect( () => {
			if ( isOpen ) {
				const active = hostRef.current?.ownerDocument.activeElement;
				opener.current =
					active instanceof HTMLElement && active.tagName !== 'BODY'
						? active
						: null;
			}
		}, [ isOpen, hostRef ] );
		const mobile = useMediaQuery( MOBILE_QUERY );
		const surface = useRef< HTMLDivElement | null >( null );
		const ref = useMergedRef( forwardedRef, surface );
		const headingRef = useRef< HTMLHeadingElement | null >( null );
		const bodyRef = useRef< HTMLDivElement | null >( null );
		const pageFocus = useRef< HTMLElement | null >( null );

		const close = () => {
			setOpen( false );
			onOpenChange?.( false );
		};
		const requestClose = () => {
			if ( guard.requestClose() ) {
				close();
			}
		};

		useEffect( () => {
			if ( urlKey ) {
				writeUrl( urlKey, isOpen );
			}
		}, [ urlKey, isOpen ] );

		// Non-modal: F6 moves focus between the page and the drawer.
		useEffect( () => {
			if ( ! isOpen || modal ) {
				return;
			}
			const doc = surface.current?.ownerDocument ?? document;
			const onKeyDown = ( event: KeyboardEvent ) => {
				const drawer = surface.current;
				if (
					event.key !== 'F6' ||
					event.defaultPrevented ||
					event.altKey ||
					event.ctrlKey ||
					event.metaKey ||
					! drawer
				) {
					return;
				}
				event.preventDefault();
				if ( drawer.contains( doc.activeElement ) ) {
					pageFocus.current?.focus();
				} else {
					pageFocus.current = doc.activeElement as HTMLElement;
					headingRef.current?.focus();
				}
			};
			doc.addEventListener( 'keydown', onKeyDown );
			return () => doc.removeEventListener( 'keydown', onKeyDown );
		}, [ isOpen, modal ] );

		return (
			<>
				<span ref={ hostRef } hidden />
				<AriakitDialog
					ref={ ref }
					open={ isOpen }
					onClose={ close }
					modal={ modal }
					portal
					portalElement={ portalElement ?? undefined }
					unmountOnHide
					backdrop={
						modal ? <div className="eo-drawer-backdrop" /> : false
					}
					role={ modal ? 'dialog' : 'complementary' }
					aria-modal={ modal ? 'true' : undefined }
					aria-label={ modal ? undefined : title }
					dir={ dir }
					className={ cx(
						'eo-drawer',
						`eo-drawer--${ size }`,
						`eo-drawer--${ side }`,
						! modal && 'eo-drawer--non-modal',
						mobile && 'eo-drawer--mobile',
						className
					) }
					getPersistentElements={ persistentElements }
					hideOnEscape={ () => {
						if ( guard.asking ) {
							guard.cancelAsk();
							return false;
						}
						return guard.requestClose();
					} }
					hideOnInteractOutside={ () => modal && ! guard.isDirty() }
					autoFocusOnShow={ () => {
						const target =
							firstField( bodyRef.current ) ?? headingRef.current;
						target?.focus();
						return ! target;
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
					{ ...( guardChanges ? guard.surfaceProps : {} ) }
					{ ...rest }
					onKeyDown={ ( event ) => {
						rest.onKeyDown?.( event );
						if ( modal ) {
							trapTab( event );
						}
					} }
				>
					{ /* No banner landmark inside the drawer (a non-modal drawer is a
					complementary region; axe landmark-banner-is-top-level). */ }
					<header className="eo-drawer__header" role="none">
						{ mobile && (
							<IconButton
								icon={ IconBack }
								label={ messages.close }
								className="eo-drawer__back"
								onClick={ requestClose }
							/>
						) }
						<DialogHeading
							ref={ headingRef }
							// The text is the children; Ariakit renders them into the h2.
							// eslint-disable-next-line jsx-a11y/heading-has-content
							render={ <h2 /> }
							className="eo-drawer__title"
							tabIndex={ -1 }
						>
							{ title }
						</DialogHeading>
						{ titleMeta && (
							<span className="eo-drawer__title-meta">
								{ titleMeta }
							</span>
						) }
						{ ! mobile && (
							<IconButton
								icon={ IconClose }
								label={ messages.close }
								className="eo-drawer__close"
								onClick={ requestClose }
							/>
						) }
					</header>
					{ guard.asking && (
						<div className="eo-drawer__discard">
							<DiscardPrompt
								onKeep={ guard.cancelAsk }
								onDiscard={ close }
							/>
						</div>
					) }
					{ toolbar && (
						<div className="eo-drawer__toolbar">{ toolbar }</div>
					) }
					<div ref={ bodyRef } className="eo-drawer__body">
						{ children }
					</div>
					{ footer && (
						<footer className="eo-drawer__footer">
							{ footer }
						</footer>
					) }
				</AriakitDialog>
			</>
		);
	}
);

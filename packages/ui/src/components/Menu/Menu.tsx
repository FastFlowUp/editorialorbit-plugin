/**
 * Menu (components/menu.md): a list of actions that opens from a button.
 *
 * Built on Ariakit `MenuProvider`, `MenuButton`, `Menu` and its items, in the shared
 * portal root. `Enter`, `Space` or `↓` on the trigger open it on the first item (`↑` on
 * the last); arrows wrap; letters jump to the next item that starts with them; `Esc`
 * closes and returns focus to the trigger (EO-DS-005, TC-DS-005c). A `Menu` whose
 * trigger is a `MenuItem` is a submenu (one level, `→`/`←`, mirrored in RTL).
 *
 * An item's `onSelect` may return a promise: the item shows a Spinner and the menu
 * stays open until it settles; a failure closes the menu and shows an error Toast.
 */
import {
	Menu as AriakitMenu,
	MenuButton as AriakitMenuButton,
	MenuGroup as AriakitMenuGroup,
	MenuGroupLabel,
	MenuItem as AriakitMenuItem,
	MenuItemCheck,
	MenuItemCheckbox as AriakitMenuItemCheckbox,
	MenuItemRadio as AriakitMenuItemRadio,
	MenuProvider,
	MenuSeparator as AriakitMenuSeparator,
	useMenuContext,
} from '@ariakit/react';
import type {
	MenuItemCheckboxProps as AriakitMenuItemCheckboxProps,
	MenuItemRadioProps as AriakitMenuItemRadioProps,
	MenuStoreProps,
} from '@ariakit/react';
import { forwardRef, useState } from 'react';
import type {
	HTMLAttributes,
	KeyboardEvent,
	MouseEvent,
	ReactElement,
	ReactNode,
} from 'react';
import { cx } from '../../internal/cx';
import { messageOf } from '../../internal/overlay';
import { useHostDir } from '../../internal/useHostDir';
import {
	IconCheck,
	IconChevronDown,
	IconChevronRight,
	iconDefaults,
} from '../../icons';
import type { OrbitIcon } from '../../icons';
import { useLinkComponent } from '../../provider/OrbitProvider';
import { useToast } from '../../provider/feedback';
import { usePortal } from '../../provider/usePortal';
import { Badge } from '../../primitives/Badge';
import { Button } from '../../primitives/Button';
import type { ButtonProps } from '../../primitives/Button';
import { Shortcut } from '../../primitives/Kbd';
import { Spinner } from '../../primitives/Spinner';
import '../../internal/FloatingList.css';
import './Menu.css';

export type MenuPlacement = NonNullable< MenuStoreProps[ 'placement' ] >;

export interface MenuItemProps
	extends Omit< HTMLAttributes< HTMLDivElement >, 'onSelect' > {
	/** Runs the action; a promise keeps the menu open with a Spinner until it settles. */
	onSelect?: () => void | Promise< void >;
	icon?: OrbitIcon;
	/** Keys shown on the right ("N", or `[ 'mod', 'K' ]`). */
	shortcut?: string[];
	/** A second 12px line. */
	description?: string;
	/** `danger` for destructive items: always last, after a separator. */
	tone?: 'default' | 'danger';
	/** Renders a link item (through `OrbitProvider linkComponent`). */
	href?: string;
	/** Still focusable, so a Tooltip can say why. */
	disabled?: boolean;
	/** A quiet "Cloud" tag on the right, for features that run on EditorialOrbit Cloud. */
	cloud?: boolean;
	children?: ReactNode;
}

export type MenuItemDef = Omit< MenuItemProps, 'children' > & {
	label: string;
	id?: string;
	/** A submenu ("Move to… › Status"); one level only. */
	items?: MenuEntry[];
};

export type MenuEntry =
	| MenuItemDef
	| 'separator'
	| { group: string; items: MenuItemDef[] };

export interface MenuProps
	extends Omit< HTMLAttributes< HTMLDivElement >, 'children' > {
	/** A `Button` or `IconButton` with a label; a `MenuItem` makes this a submenu. */
	trigger: ReactElement;
	/** The items as data, or pass JSX children. */
	items?: MenuEntry[];
	/** `bottom-start`; ⋯ menus use `bottom-end`. */
	placement?: MenuPlacement;
	/** Minimum width in px ("+ New": 248). */
	width?: number;
	children?: ReactNode;
	/** Appended to `eo-menu`; the ref is forwarded to the menu surface. */
	className?: string;
}

const isThenable = ( value: unknown ): value is Promise< unknown > =>
	!! value && typeof ( value as Promise< unknown > ).then === 'function';

export const MenuItem = forwardRef< HTMLDivElement, MenuItemProps >(
	function MenuItem(
		{
			onSelect,
			icon: Icon,
			shortcut,
			description,
			tone = 'default',
			href,
			disabled = false,
			cloud = false,
			className,
			children,
			onClick,
			...rest
		},
		ref
	) {
		const store = useMenuContext();
		const toast = useToast();
		const Link = useLinkComponent();
		const [ busy, setBusy ] = useState( false );
		// Rendered by a submenu's MenuButton: Ariakit opens the submenu.
		const opensSubmenu = !! ( rest as Record< string, unknown > )[
			'aria-haspopup'
		];

		const handleClick = ( event: MouseEvent< HTMLDivElement > ) => {
			onClick?.( event );
			if ( event.defaultPrevented || disabled || busy || opensSubmenu ) {
				return;
			}
			const result = onSelect?.();
			if ( ! isThenable( result ) ) {
				store?.hideAll();
				return;
			}
			setBusy( true );
			result.then(
				() => {
					setBusy( false );
					store?.hideAll();
				},
				( reason: unknown ) => {
					setBusy( false );
					store?.hideAll();
					const message = messageOf( reason );
					if ( message ) {
						toast.show( { variant: 'error', message } );
					}
				}
			);
		};

		return (
			<AriakitMenuItem
				ref={ ref }
				render={
					href && ! disabled ? <Link href={ href } /> : undefined
				}
				disabled={ disabled }
				accessibleWhenDisabled
				hideOnClick={ false }
				aria-busy={ busy || undefined }
				onClick={ handleClick }
				className={ cx(
					'eo-option',
					'eo-menu__item',
					tone === 'danger' && 'eo-option--danger',
					className
				) }
				{ ...rest }
			>
				{ busy && <Spinner size="sm" className="eo-option__icon" /> }
				{ ! busy && Icon && (
					<Icon { ...iconDefaults } className="eo-option__icon" />
				) }
				<span className="eo-option__text">
					<span className="eo-option__label">{ children }</span>
					{ description && (
						<small className="eo-option__description">
							{ description }
						</small>
					) }
				</span>
				{ ( cloud || shortcut || opensSubmenu ) && (
					<span className="eo-option__end">
						{ cloud && <Badge variant="cloud" size="sm" /> }
						{ shortcut && (
							<Shortcut keys={ shortcut } variant="subtle" />
						) }
						{ opensSubmenu && (
							<IconChevronRight
								{ ...iconDefaults }
								className="eo-menu__submenu-icon"
							/>
						) }
					</span>
				) }
			</AriakitMenuItem>
		);
	}
);

export interface MenuItemCheckboxProps
	extends Omit< AriakitMenuItemCheckboxProps, 'render' > {
	description?: string;
}

/*
 * Ariakit sizes the check 1em (13px) inline; the icon column is `size.icon.md` (16px), so a
 * checkable row's label starts where an item with an icon starts (R817).
 */
const CHECK_SIZE = {
	width: 'var(--eo-size-icon-md)',
	height: 'var(--eo-size-icon-md)',
} as const;

/** A checkable item ("Show" filters, column picker); keeps the menu open. */
export const MenuItemCheckbox = forwardRef<
	HTMLDivElement,
	MenuItemCheckboxProps
>( function MenuItemCheckbox(
	{ description, className, children, ...rest },
	ref
) {
	return (
		<AriakitMenuItemCheckbox
			ref={ ref }
			hideOnClick={ false }
			className={ cx( 'eo-option', 'eo-menu__item', className ) }
			{ ...rest }
		>
			<MenuItemCheck
				className="eo-option__check eo-menu__check"
				style={ CHECK_SIZE }
			>
				<IconCheck { ...iconDefaults } />
			</MenuItemCheck>
			<span className="eo-option__text">
				<span className="eo-option__label">{ children }</span>
				{ description && (
					<small className="eo-option__description">
						{ description }
					</small>
				) }
			</span>
		</AriakitMenuItemCheckbox>
	);
} );

export interface MenuItemRadioProps
	extends Omit< AriakitMenuItemRadioProps, 'render' > {
	description?: string;
}

/** One of several choices ("Show: Mine · My team · Following", sort order). */
export const MenuItemRadio = forwardRef< HTMLDivElement, MenuItemRadioProps >(
	function MenuItemRadio(
		{ description, className, children, ...rest },
		ref
	) {
		return (
			<AriakitMenuItemRadio
				ref={ ref }
				className={ cx( 'eo-option', 'eo-menu__item', className ) }
				{ ...rest }
			>
				<MenuItemCheck
					className="eo-option__check eo-menu__check"
					style={ CHECK_SIZE }
				>
					<IconCheck { ...iconDefaults } />
				</MenuItemCheck>
				<span className="eo-option__text">
					<span className="eo-option__label">{ children }</span>
					{ description && (
						<small className="eo-option__description">
							{ description }
						</small>
					) }
				</span>
			</AriakitMenuItemRadio>
		);
	}
);

export interface MenuGroupProps extends HTMLAttributes< HTMLDivElement > {
	/** Sentence case ("Create from"). */
	label?: string;
	children?: ReactNode;
}

export const MenuGroup = forwardRef< HTMLDivElement, MenuGroupProps >(
	function MenuGroup( { label, className, children, ...rest }, ref ) {
		return (
			<AriakitMenuGroup
				ref={ ref }
				className={ cx( 'eo-menu__group', className ) }
				{ ...rest }
			>
				{ label && (
					<MenuGroupLabel className="eo-floating-list__group-label">
						{ label }
					</MenuGroupLabel>
				) }
				{ children }
			</AriakitMenuGroup>
		);
	}
);

export function MenuSeparator( { className }: { className?: string } ) {
	return (
		<AriakitMenuSeparator
			className={ cx( 'eo-floating-list__separator', className ) }
		/>
	);
}

/** 12px help text at the bottom of a menu ("Templates are coming soon"). */
export function MenuNote( {
	children,
	className,
}: {
	children?: ReactNode;
	className?: string;
} ) {
	return (
		<p className={ cx( 'eo-floating-list__note', className ) }>
			{ children }
		</p>
	);
}

/** A secondary Button with ▾ for text triggers ("Preview ▾", "Views ▾"). */
export const MenuButton = forwardRef< HTMLButtonElement, ButtonProps >(
	function MenuButton( props, ref ) {
		return (
			<Button
				ref={ ref }
				trailing={ <IconChevronDown { ...iconDefaults } /> }
				{ ...props }
			/>
		);
	}
);

function renderEntries( entries: MenuEntry[] ): ReactNode {
	return entries.map( ( entry, index ) => {
		if ( entry === 'separator' ) {
			return <MenuSeparator key={ `separator-${ index }` } />;
		}
		if ( 'group' in entry ) {
			return (
				<MenuGroup
					key={ `group-${ entry.group }` }
					label={ entry.group }
				>
					{ renderEntries( entry.items ) }
				</MenuGroup>
			);
		}
		const { label, id, items, ...item } = entry;
		const key = id ?? label;
		if ( items ) {
			return (
				<Menu
					key={ key }
					trigger={ <MenuItem { ...item }>{ label }</MenuItem> }
					items={ items }
				/>
			);
		}
		return (
			<MenuItem key={ key } { ...item }>
				{ label }
			</MenuItem>
		);
	} );
}

const TABBABLE =
	'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

/**
 * `Tab` closes the menu and moves on from the trigger (`Shift` + `Tab`: back to it), as
 * if the menu weren't there (menu.md "Keyboard and ARIA").
 */
function tabOut( event: KeyboardEvent< HTMLDivElement > ) {
	if ( event.key !== 'Tab' || event.defaultPrevented ) {
		return;
	}
	const doc = event.currentTarget.ownerDocument;
	const trigger = doc.getElementById(
		event.currentTarget.getAttribute( 'aria-labelledby' ) ?? ''
	);
	if ( ! trigger ) {
		return;
	}
	event.preventDefault();
	if ( event.shiftKey ) {
		trigger.focus();
		return;
	}
	const page = Array.from(
		doc.querySelectorAll< HTMLElement >( TABBABLE )
	).filter(
		( element ) =>
			! element.closest( '.eo-portal, [inert], [hidden]' ) ||
			element === trigger
	);
	( page[ page.indexOf( trigger ) + 1 ] ?? trigger ).focus();
}

export const Menu = forwardRef< HTMLDivElement, MenuProps >( function Menu(
	{
		trigger,
		items,
		placement = 'bottom-start',
		width,
		className,
		children,
		style,
		...rest
	},
	ref
) {
	const parent = useMenuContext();
	const portalElement = usePortal();
	const { hostRef, dir } = useHostDir();
	const rtl = dir === 'rtl';
	const submenu = !! parent;
	return (
		<MenuProvider
			// A submenu opens beside its item (Ariakit's default for nested menus).
			placement={ submenu ? undefined : placement }
			rtl={ rtl }
			// Arrows wrap from the last item to the first (menu.md).
			focusLoop
		>
			{ ! submenu && <span ref={ hostRef } hidden /> }
			<AriakitMenuButton render={ trigger } />
			<AriakitMenu
				ref={ ref }
				portal
				portalElement={ portalElement ?? undefined }
				preserveTabOrder={ false }
				unmountOnHide
				gutter={ submenu ? 4 : 6 }
				shift={ submenu ? -6 : 0 }
				dir={ dir }
				className={ cx( 'eo-floating-list', 'eo-menu', className ) }
				style={ width ? { minWidth: width, ...style } : style }
				{ ...rest }
				onKeyDown={ ( event: KeyboardEvent< HTMLDivElement > ) => {
					rest.onKeyDown?.( event );
					if ( ! submenu ) {
						tabOut( event );
					}
				} }
			>
				{ items ? renderEntries( items ) : children }
			</AriakitMenu>
		</MenuProvider>
	);
} );

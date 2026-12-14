/**
 * SidePanel (components/side-panel.md, R42, R48): the persistent, collapsible right
 * panel of the task and campaign pages: Steps · Comments · Files beside the content.
 *
 * - `docked` (≥ 1280px): a 360px `aside` with an Ariakit tab list (`←`/`→`, automatic
 *   activation) and a collapse button; collapsed, a 48px strip with one icon button per
 *   tab (unread badge on Comments). Collapsing moves focus to the open tab's strip
 *   button, expanding to the open tab (TC-DS-009g).
 * - `overlay` (782–1279px): the strip stays; a tab opens the panel as a Drawer over the
 *   content without a scrim (task-page.md: 480px).
 * - `sheet` (< 782px): one "Steps · Comments · Files" button opens a full-screen Drawer
 *   with a back arrow. `Esc` closes both and focus returns to the button that opened it.
 * - `Ctrl`/`⌘` + `.` collapses or expands it from anywhere on the page.
 * - Each panel mounts the first time its tab opens and stays mounted, so a half-written
 *   comment survives a tab change.
 *
 * In the core bundle: the task and campaign pages both use it, and it only adds a few
 * hundred bytes on top of Tabs, Drawer and IconButton (R102, R115).
 */
import {
	forwardRef,
	useEffect,
	useLayoutEffect,
	useRef,
	useState,
} from 'react';
import type { CSSProperties, HTMLAttributes, ReactNode } from 'react';
import { cx } from '../../internal/cx';
import { useControllableState } from '../../internal/useControllableState';
import { IconPanelClose, IconPanelOpen } from '../../icons';
import type { OrbitIcon } from '../../icons';
import { useMessages } from '../../provider/OrbitProvider';
import { breakpoints } from '../../tokens';
import { Button } from '../../primitives/Button';
import { IconButton } from '../../primitives/IconButton';
import { Drawer } from '../../components/Drawer';
import { Tab, TabList, TabPanel, Tabs } from '../../components/Tabs';
import './SidePanel.css';

export interface SidePanelTab {
	/** Matches the URL value (`rail=steps`). */
	id: string;
	/** The plain word: Steps, Comments, Files (R48). */
	label: string;
	/** Lucide icon for the collapsed strip. */
	icon: OrbitIcon;
	/** Unread count on the strip button ("Comments, 2 unread"). */
	badge?: number;
	/** The panel; mounted the first time its tab opens. */
	panel: ReactNode;
}

export type SidePanelVariant = 'auto' | 'docked' | 'overlay' | 'sheet';

export interface SidePanelProps
	extends Omit< HTMLAttributes< HTMLElement >, 'children' > {
	tabs: SidePanelTab[];
	/** The open tab's id; the screen keeps it in `rail=`. */
	selected?: string;
	onSelectedChange?: ( id: string ) => void;
	/** Docked: the 48px strip. Overlay and sheet: the panel is closed. */
	collapsed?: boolean;
	onCollapsedChange?: ( collapsed: boolean ) => void;
	/** Landmark name ("Task panel"). */
	label: string;
	/** Docked width in px. */
	width?: number;
	/** `auto` follows the window: docked ≥ 1280px, overlay from 782px, sheet below. */
	variant?: SidePanelVariant;
	/** Appended to `eo-side-panel`; the ref is forwarded to the `aside`. */
	className?: string;
}

const OVERLAY_QUERY = `(min-width: ${ breakpoints.md }px)`;
const DOCKED_QUERY = `(min-width: ${ breakpoints.xl }px)`;

function currentVariant(): Exclude< SidePanelVariant, 'auto' > {
	if ( typeof window === 'undefined' || ! window.matchMedia ) {
		return 'docked';
	}
	if ( window.matchMedia( DOCKED_QUERY ).matches ) {
		return 'docked';
	}
	return window.matchMedia( OVERLAY_QUERY ).matches ? 'overlay' : 'sheet';
}

function useVariant(
	variant: SidePanelVariant
): Exclude< SidePanelVariant, 'auto' > {
	const [ auto, setAuto ] = useState( currentVariant );
	useEffect( () => {
		if (
			variant !== 'auto' ||
			typeof window === 'undefined' ||
			! window.matchMedia
		) {
			return;
		}
		const lists = [ DOCKED_QUERY, OVERLAY_QUERY ].map( ( query ) =>
			window.matchMedia( query )
		);
		const update = () => setAuto( currentVariant() );
		update();
		lists.forEach(
			( list ) => list.addEventListener?.( 'change', update )
		);
		return () =>
			lists.forEach(
				( list ) => list.removeEventListener?.( 'change', update )
			);
	}, [ variant ] );
	return variant === 'auto' ? auto : variant;
}

export const SidePanel = forwardRef< HTMLElement, SidePanelProps >(
	function SidePanel(
		{
			tabs,
			selected: selectedProp,
			onSelectedChange,
			collapsed: collapsedProp,
			onCollapsedChange,
			label,
			width = 360,
			variant: variantProp = 'auto',
			className,
			style,
			...rest
		},
		ref
	) {
		const messages = useMessages();
		const variant = useVariant( variantProp );
		const [ selected, setSelectedState ] = useControllableState(
			selectedProp,
			tabs[ 0 ]?.id ?? ''
		);
		// Uncontrolled: docked starts open; over the content it starts closed.
		const [ collapsed, setCollapsedState ] = useControllableState(
			collapsedProp,
			variant !== 'docked'
		);
		const current =
			tabs.find( ( tab ) => tab.id === selected ) ?? tabs[ 0 ];
		const currentId = current?.id ?? '';

		// Panels mount on first open and stay mounted.
		const [ visited, setVisited ] = useState< string[] >( [] );
		const open = ! collapsed;
		if ( open && currentId && ! visited.includes( currentId ) ) {
			setVisited( [ ...visited, currentId ] );
		}

		const select = ( id: string ) => {
			if ( id === selected ) {
				return;
			}
			setSelectedState( id );
			onSelectedChange?.( id );
		};

		const rootRef = useRef< HTMLElement | null >( null );
		const focusTarget = useRef< 'tab' | 'strip' | null >( null );
		const setCollapsed = ( next: boolean, moveFocus = true ) => {
			if ( next === collapsed ) {
				return;
			}
			setCollapsedState( next );
			onCollapsedChange?.( next );
			if ( moveFocus && variant === 'docked' ) {
				focusTarget.current = next ? 'strip' : 'tab';
			}
		};

		// Collapsing moves focus to the open tab's strip button, expanding to its tab.
		useLayoutEffect( () => {
			const target = focusTarget.current;
			const root = rootRef.current;
			if ( ! target || ! root ) {
				return;
			}
			focusTarget.current = null;
			root
				.querySelector< HTMLElement >(
					target === 'strip'
						? `[data-strip-tab="${ currentId }"]`
						: '[role="tab"][aria-selected="true"]'
				)
				?.focus();
		} );

		// Ctrl/⌘ + . collapses or expands the panel from anywhere on the page.
		const toggleRef = useRef( () => {} );
		toggleRef.current = () => setCollapsed( ! collapsed );
		useEffect( () => {
			const doc = rootRef.current?.ownerDocument ?? document;
			const onKeyDown = ( event: KeyboardEvent ) => {
				if (
					event.key === '.' &&
					( event.ctrlKey || event.metaKey ) &&
					! event.altKey &&
					! event.shiftKey &&
					! event.defaultPrevented
				) {
					event.preventDefault();
					toggleRef.current();
				}
			};
			doc.addEventListener( 'keydown', onKeyDown );
			return () => doc.removeEventListener( 'keydown', onKeyDown );
		}, [] );

		const setRefs = ( node: HTMLElement | null ) => {
			rootRef.current = node;
			if ( typeof ref === 'function' ) {
				ref( node );
			} else if ( ref ) {
				ref.current = node;
			}
		};

		const tabList = (
			<TabList aria-label={ label } className="eo-side-panel__tabs">
				{ tabs.map( ( tab ) => (
					<Tab key={ tab.id } id={ tab.id }>
						{ tab.label }
					</Tab>
				) ) }
			</TabList>
		);
		const panels = tabs.map( ( tab ) => (
			<TabPanel
				key={ tab.id }
				tabId={ tab.id }
				keepMounted
				className="eo-side-panel__body"
			>
				{ visited.includes( tab.id ) ? tab.panel : null }
			</TabPanel>
		) );
		const withTabs = ( children: ReactNode ) => (
			<Tabs variant="panel" selectedId={ currentId } onSelect={ select }>
				{ children }
			</Tabs>
		);

		const strip = (
			<div className="eo-side-panel__strip">
				{ variant === 'docked' && (
					<IconButton
						icon={ IconPanelOpen }
						label={ messages.expandPanel }
						aria-expanded={ false }
						className="eo-side-panel__toggle"
						onClick={ () => setCollapsed( false ) }
					/>
				) }
				{ tabs.map( ( tab ) => (
					<IconButton
						key={ tab.id }
						icon={ tab.icon }
						label={ tab.label }
						badge={ tab.badge }
						data-strip-tab={ tab.id }
						className={ cx(
							'eo-side-panel__strip-tab',
							tab.id === currentId &&
								'eo-side-panel__strip-tab--current'
						) }
						onClick={ () => {
							select( tab.id );
							setCollapsed( false );
						} }
					/>
				) ) }
			</div>
		);

		const rootClass = cx(
			'eo-side-panel',
			`eo-side-panel--${ variant }`,
			collapsed && 'eo-side-panel--collapsed',
			className
		);
		const rootStyle = {
			...style,
			'--eo-side-panel-width': `${ width }px`,
		} as CSSProperties;

		if ( variant === 'sheet' ) {
			return (
				<div
					ref={ setRefs }
					className={ rootClass }
					style={ rootStyle }
					{ ...rest }
				>
					<Button
						variant="secondary"
						className="eo-side-panel__open"
						aria-expanded={ open }
						onClick={ () => setCollapsed( false ) }
					>
						{ tabs.map( ( tab ) => tab.label ).join( ' · ' ) }
					</Button>
					{ withTabs(
						<Drawer
							open={ open }
							onOpenChange={ ( next ) =>
								setCollapsed( ! next, false )
							}
							title={ label }
							toolbar={ tabList }
							className="eo-side-panel__drawer"
						>
							{ panels }
						</Drawer>
					) }
				</div>
			);
		}

		if ( variant === 'overlay' ) {
			// The Drawer is the "Task panel" landmark; the strip is only its buttons.
			return (
				<div
					ref={ setRefs }
					className={ rootClass }
					style={ rootStyle }
					{ ...rest }
				>
					{ strip }
					{ withTabs(
						<Drawer
							open={ open }
							onOpenChange={ ( next ) =>
								setCollapsed( ! next, false )
							}
							modal={ false }
							title={ label }
							toolbar={ tabList }
							className="eo-side-panel__drawer"
						>
							{ panels }
						</Drawer>
					) }
				</div>
			);
		}

		return (
			<aside
				ref={ setRefs }
				aria-label={ label }
				className={ rootClass }
				style={ rootStyle }
				{ ...rest }
			>
				{ collapsed
					? strip
					: withTabs(
							<>
								<div className="eo-side-panel__head">
									{ tabList }
									<IconButton
										icon={ IconPanelClose }
										label={ messages.collapsePanel }
										aria-expanded
										className="eo-side-panel__toggle"
										onClick={ () => setCollapsed( true ) }
									/>
								</div>
								{ panels }
							</>
					  ) }
			</aside>
		);
	}
);

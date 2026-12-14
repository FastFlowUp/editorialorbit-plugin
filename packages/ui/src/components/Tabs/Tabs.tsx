/**
 * Tabs (components/tabs.md): switches between views of the same thing.
 *
 * Built on Ariakit `TabProvider`, `TabList`, `Tab` and `TabPanel`: `←`/`→` move and wrap
 * (mirrored in RTL), `Home`/`End` go to the ends, selection follows focus unless
 * `selectOnMove` is off (EO-DS-008, TC-DS-008c). A tab with `href` is a link, so every
 * view is bookmarkable; `useUrlParam()` keeps the selected tab in the query string and
 * follows the browser's Back button (principles N4).
 */
import {
	Tab as AriakitTab,
	TabList as AriakitTabList,
	TabPanel as AriakitTabPanel,
	TabProvider,
} from '@ariakit/react';
import {
	createContext,
	forwardRef,
	useCallback,
	useContext,
	useEffect,
	useId,
	useState,
} from 'react';
import type { HTMLAttributes, ReactNode } from 'react';
import { cx } from '../../internal/cx';
import { useHostDir } from '../../internal/useHostDir';
import { useControllableState } from '../../internal/useControllableState';
import { useLinkComponent } from '../../provider/OrbitProvider';
import { Badge } from '../../primitives/Badge';
import './Tabs.css';

interface TabsContextValue {
	/** DOM ids are `<base>-<id>`, so two tab sets on a page never clash. */
	base: string;
}

const TabsContext = createContext< TabsContextValue >( { base: 'eo-tabs' } );

const domId = ( base: string, id: string ) => `${ base }-${ id }`;

export interface TabsProps {
	/** Controlled selection: the `Tab` id (matches the URL value). */
	selectedId?: string;
	/** Uncontrolled start; the first tab when omitted. */
	defaultSelectedId?: string;
	/** Write the URL here. */
	onSelect?: ( id: string ) => void;
	/** `page` under the page header, `panel` (13px) in panels, drawers and cards. */
	variant?: 'page' | 'panel';
	/** `false` for heavy panels: arrows move focus, `Enter` selects. */
	selectOnMove?: boolean;
	/** `TabList` and `TabPanel` elements. */
	children?: ReactNode;
	/** Appended to `eo-tabs`, the wrapper around the list and panels. */
	className?: string;
}

export function Tabs( {
	selectedId,
	defaultSelectedId,
	onSelect,
	variant = 'page',
	selectOnMove = true,
	children,
	className,
}: TabsProps ) {
	const base = useId().replace( /:/g, '' );
	const { hostRef, dir } = useHostDir();
	const [ current, setCurrent ] = useControllableState< string | undefined >(
		selectedId,
		defaultSelectedId
	);
	const prefix = `${ base }-`;
	return (
		<TabsContext.Provider value={ { base } }>
			<TabProvider
				selectedId={
					current === undefined ? undefined : domId( base, current )
				}
				setSelectedId={ ( next ) => {
					if ( ! next || ! next.startsWith( prefix ) ) {
						return;
					}
					const id = next.slice( prefix.length );
					if ( id === current ) {
						return;
					}
					setCurrent( id );
					// Ariakit picks the first tab on mount when nothing is selected:
					// that isn't a choice, so it isn't reported.
					if ( current !== undefined ) {
						onSelect?.( id );
					}
				} }
				selectOnMove={ selectOnMove }
				rtl={ dir === 'rtl' }
			>
				<div
					className={ cx(
						'eo-tabs',
						`eo-tabs--${ variant }`,
						className
					) }
				>
					<span ref={ hostRef } hidden />
					{ children }
				</div>
			</TabProvider>
		</TabsContext.Provider>
	);
}

export interface TabListProps extends HTMLAttributes< HTMLDivElement > {
	/** Names the list ("Plan views", "Task sections"). */
	'aria-label'?: string;
	children?: ReactNode;
}

/** `role="tablist"`: the row of tabs over a 1px rule. */
export const TabList = forwardRef< HTMLDivElement, TabListProps >(
	function TabList( { className, ...rest }, ref ) {
		return (
			<AriakitTabList
				ref={ ref }
				className={ cx( 'eo-tabs__list', className ) }
				{ ...rest }
			/>
		);
	}
);

export interface TabProps extends Omit< HTMLAttributes< HTMLElement >, 'id' > {
	/** Required; matches the URL value (`?view=board` → `board`). */
	id: string;
	/** Makes the tab a link that changes the URL; the router renders the panel. */
	href?: string;
	/** Adds a quiet "Cloud" badge after the label (features that run on EditorialOrbit Cloud). */
	cloud?: boolean;
	children?: ReactNode;
}

export const Tab = forwardRef< HTMLElement, TabProps >( function Tab(
	{ id, href, cloud = false, className, children, ...rest },
	ref
) {
	const { base } = useContext( TabsContext );
	const Link = useLinkComponent();
	return (
		<AriakitTab
			ref={ ref as never }
			id={ domId( base, id ) }
			render={ href ? <Link href={ href } /> : undefined }
			className={ cx( 'eo-tabs__tab', className ) }
			{ ...rest }
		>
			<span className="eo-tabs__label">{ children }</span>
			{ cloud && <Badge variant="cloud" size="sm" /> }
		</AriakitTab>
	);
} );

export interface TabPanelProps extends HTMLAttributes< HTMLDivElement > {
	/** The `Tab` id this panel belongs to. */
	tabId: string;
	/** Keep the panel mounted while hidden (default: unmounted). */
	keepMounted?: boolean;
	children?: ReactNode;
}

export const TabPanel = forwardRef< HTMLDivElement, TabPanelProps >(
	function TabPanel(
		{ tabId, keepMounted = false, className, ...rest },
		ref
	) {
		const { base } = useContext( TabsContext );
		return (
			<AriakitTabPanel
				ref={ ref }
				tabId={ domId( base, tabId ) }
				unmountOnHide={ ! keepMounted }
				className={ cx( 'eo-tabs__panel', className ) }
				{ ...rest }
			/>
		);
	}
);

const readParam = ( name: string ): string | null =>
	typeof window === 'undefined'
		? null
		: new URLSearchParams( window.location.search ).get( name );

/**
 * A query-string value kept in sync with the URL (`&tab=details`, `?view=board`): the
 * setter pushes a history entry, and Back/Forward update the value. Use it for Tabs
 * and SideNav so a reload or a shared link opens the same view.
 */
export function useUrlParam(
	name: string,
	fallback: string
): [ string, ( value: string ) => void ] {
	const [ value, setValue ] = useState( () => readParam( name ) ?? fallback );
	useEffect( () => {
		const sync = () => setValue( readParam( name ) ?? fallback );
		window.addEventListener( 'popstate', sync );
		return () => window.removeEventListener( 'popstate', sync );
	}, [ name, fallback ] );
	const update = useCallback(
		( next: string ) => {
			setValue( next );
			const url = new URL( window.location.href );
			url.searchParams.set( name, next );
			window.history.pushState( window.history.state, '', url );
		},
		[ name ]
	);
	return [ value, update ];
}

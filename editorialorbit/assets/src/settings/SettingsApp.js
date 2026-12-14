/**
 * The Settings shell (SCR-SET-01 "settings shell", EO-SET-001, IA §1.3, patterns/settings-page.md):
 * the grouped side navigation from the boot data, the section's page header and body, the
 * sticky save bar and the unsaved-changes prompt. `&tab=` in the URL is the current section;
 * moving between sections doesn't reload the page.
 */
import {
	Component,
	Suspense,
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
	useSyncExternalStore,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Dialog,
	EmptyState,
	Page,
	PageHeader,
	SideNav,
	SkeletonText,
} from '@editorialorbit/ui';
import { SettingsContext } from './context';
import { SaveBar } from './SaveBar';
import { sectionOffMessage, tabFromSearch, urlForTab } from './form-utils';
import { sectionTile } from './section-tiles';

/**
 * Side navigation groups for SideNav from the boot data.
 *
 * @param {Object} settings Boot `settings`.
 * @return {Array<{label: string, items: Array<{id: string, label: string, href: string}>}>} Groups.
 */
export function navGroups( settings ) {
	return ( settings?.groups || [] ).map( ( group ) => ( {
		label: group.label,
		items: ( group.tabs || [] ).map( ( tab ) => ( {
			id: tab.key,
			label: tab.label,
			href: tab.url,
			...sectionTile( tab.key ),
		} ) ),
	} ) );
}

/**
 * Shows a Banner instead of a section that failed to load or render.
 */
class SectionBoundary extends Component {
	constructor( props ) {
		super( props );
		this.state = { failed: false };
	}

	static getDerivedStateFromError() {
		return { failed: true };
	}

	render() {
		if ( ! this.state.failed ) {
			return this.props.children;
		}
		return (
			<Banner
				kind="error"
				actions={
					<Button
						variant="secondary"
						onClick={ () => window.location.reload() }
					>
						{ __( 'Reload the page', 'editorialorbit' ) }
					</Button>
				}
			>
				{ __(
					'This section couldn’t load. Reload the page to try again.',
					'editorialorbit'
				) }
			</Banner>
		);
	}
}

/**
 * Loading state: the side nav is there, the body shows skeletons (SCR-SET-01 States).
 */
export function SectionSkeleton() {
	return (
		<div className="eo-settings__loading">
			<SkeletonText
				lines={ 4 }
				label={ __( 'Loading settings', 'editorialorbit' ) }
			/>
		</div>
	);
}

/**
 * A side-nav item whose screen isn't loaded on this site: the module behind it is off (Sites
 * & feeds before a site is set up, QA round R926). One sentence, no fake form.
 *
 * @param {Object} props
 * @param {string} props.label Section name.
 */
function NotBuiltYet( { label } ) {
	return <EmptyState size="inline" message={ sectionOffMessage( label ) } />;
}

/**
 * @param {Object}   props          Props.
 * @param {Object}   props.boot     Boot data.
 * @param {Object}   props.registry The section registry.
 * @param {Function} props.api      REST fetcher.
 */
/**
 * A section's page-header action: Users & roles links to WordPress Users there, beside the
 * title, instead of a link floating on its own above the table (R281).
 *
 * @param {string} tab  Current tab.
 * @param {Object} boot Boot data.
 * @return {import('react').ReactNode} The action, or undefined.
 */
function headerActions( tab, boot ) {
	if ( tab !== 'users' ) {
		return undefined;
	}
	return (
		<Button
			variant="secondary"
			render={
				// eslint-disable-next-line jsx-a11y/anchor-has-content -- Button puts its label inside the link.
				<a href={ `${ String( boot.adminUrl || '' ) }users.php` } />
			}
		>
			{ __( 'Manage people in WordPress Users', 'editorialorbit' ) }
		</Button>
	);
}

export function SettingsApp( { boot, registry, api } ) {
	const settings = useMemo( () => boot.settings || {}, [ boot.settings ] );
	const groups = useMemo( () => navGroups( settings ), [ settings ] );
	const items = useMemo(
		() => groups.flatMap( ( group ) => group.items ),
		[ groups ]
	);
	const redirects = useMemo(
		() => settings.redirects || {},
		[ settings.redirects ]
	);

	const initialTab = () =>
		tabFromSearch( window.location.search, redirects ) ||
		settings.first_tab ||
		'';
	const [ tab, setTab ] = useState( initialTab );
	const [ form, setForm ] = useState( null );
	const [ pending, setPending ] = useState( null );
	const bodyRef = useRef( null );
	const moved = useRef( false );

	useSyncExternalStore( registry.subscribe, registry.getVersion );

	const current = items.find( ( item ) => item.id === tab );
	const section = current ? registry.getTab( tab ) : undefined;

	// Land on a real URL: the first item when there is no `&tab=`, the new key for old ones.
	useEffect( () => {
		const url = new URL( window.location.href );
		if ( tab && url.searchParams.get( 'tab' ) !== tab ) {
			window.history.replaceState(
				{ tab },
				'',
				urlForTab( window.location.href, tab )
			);
		}
		// Only on first load.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	const go = useCallback( ( next, push = true ) => {
		if ( push ) {
			window.history.pushState(
				{ tab: next },
				'',
				urlForTab( window.location.href, next )
			);
		}
		moved.current = true;
		setForm( null );
		setTab( next );
	}, [] );

	const requestTab = useCallback(
		( next ) => {
			if ( next === tab ) {
				return;
			}
			if ( form?.dirty ) {
				setPending( next );
				return;
			}
			go( next );
		},
		[ form, go, tab ]
	);

	// Back and forward buttons.
	useEffect( () => {
		const onPop = () => {
			const next =
				tabFromSearch( window.location.search, redirects ) ||
				settings.first_tab ||
				'';
			if ( next === tab ) {
				return;
			}
			if ( form?.dirty ) {
				// Stay until the person answers the prompt.
				window.history.pushState(
					{ tab },
					'',
					urlForTab( window.location.href, tab )
				);
				setPending( next );
				return;
			}
			go( next, false );
		};
		window.addEventListener( 'popstate', onPop );
		return () => window.removeEventListener( 'popstate', onPop );
	}, [ form, go, redirects, settings.first_tab, tab ] );

	// Leaving wp-admin's page (menu links, reload, closing the tab) with unsaved changes.
	useEffect( () => {
		if ( ! form?.dirty ) {
			return;
		}
		const onBeforeUnload = ( event ) => {
			event.preventDefault();
			event.returnValue = '';
		};
		window.addEventListener( 'beforeunload', onBeforeUnload );
		return () =>
			window.removeEventListener( 'beforeunload', onBeforeUnload );
	}, [ form?.dirty ] );

	// After moving to another section, put focus on its heading.
	useEffect( () => {
		if ( ! moved.current ) {
			return;
		}
		const heading = bodyRef.current?.querySelector( 'h1' );
		if ( heading ) {
			heading.setAttribute( 'tabindex', '-1' );
			heading.focus();
		}
	}, [ tab ] );

	const context = useMemo( () => ( { boot, api, setForm } ), [ boot, api ] );

	const title =
		section?.title || current?.label || __( 'Settings', 'editorialorbit' );
	const SectionComponent = section?.component;

	let body;
	if ( ! current ) {
		body = (
			<EmptyState
				size="inline"
				message={ __(
					'You don’t have access to this page.',
					'editorialorbit'
				) }
			/>
		);
	} else if ( SectionComponent ) {
		body = (
			<SectionBoundary key={ tab }>
				<Suspense fallback={ <SectionSkeleton /> }>
					<SectionComponent tab={ tab } />
				</Suspense>
			</SectionBoundary>
		);
	} else {
		body = <NotBuiltYet label={ current.label } />;
	}

	return (
		<SettingsContext.Provider value={ context }>
			<div className="eo-settings">
				<SideNav
					className="eo-settings__nav"
					groups={ groups }
					currentId={ current ? tab : undefined }
					label={ __( 'Settings', 'editorialorbit' ) }
					// A select above the body under 1280px, so tables fit at 1024 (R307).
					collapseBelow={ 1280 }
					onNavigate={ ( id, event ) => {
						event.preventDefault();
						requestTab( id );
					} }
				/>
				<div className="eo-settings__body" ref={ bodyRef }>
					<Page width="form" className="eo-settings__page">
						<PageHeader
							variant="settings"
							title={ title }
							{ ...( current ? sectionTile( tab ) : {} ) }
							description={ section?.description || undefined }
							actions={ headerActions( tab, boot ) }
						/>
						{ body }
						{ form && <SaveBar form={ form } /> }
					</Page>
				</div>
			</div>
			<Dialog
				open={ pending !== null }
				onOpenChange={ ( open ) => ! open && setPending( null ) }
				title={ __( 'Save changes before leaving?', 'editorialorbit' ) }
				description={ __(
					'You changed settings on this page. Save them, or discard them and move on.',
					'editorialorbit'
				) }
				size="sm"
				primaryAction={ {
					label: __( 'Save changes', 'editorialorbit' ),
					onAction: async () => {
						const target = pending;
						const saved = await form?.save();
						if ( saved && target ) {
							go( target );
						}
					},
				} }
				footerStart={
					<Button
						variant="tertiary"
						onClick={ () => {
							const target = pending;
							form?.discard();
							setPending( null );
							if ( target ) {
								go( target );
							}
						} }
					>
						{ __( 'Discard', 'editorialorbit' ) }
					</Button>
				}
			/>
		</SettingsContext.Provider>
	);
}

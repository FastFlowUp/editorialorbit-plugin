/**
 * The Sites & feeds section (SCR-HUB-01): tabs "Sites & feeds" and "Connection problems"
 * (`&view=problems`), plus the Add a site wizard (`&view=add`, SCR-HUB-02) and one site's
 * settings (`&view=site&site={id}`, SCR-HUB-03). Views live in the URL; moving between them
 * doesn't reload the page.
 */
import {
	Suspense,
	lazy,
	useCallback,
	useEffect,
	useMemo,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Badge, SkeletonText, Tab, TabList, Tabs } from '@editorialorbit/ui';
import { apiFromBoot } from '../common/api';
import { readView, viewUrl } from './model';
import { SitesList } from './SitesList';
import { feedUrl, readFeedRoute } from './feeds/feeds-model';

const ProblemsView = lazy( () =>
	import(
		/* webpackChunkName: "sites-problems" */ '../integration-health/ProblemsView'
	)
);
const AddSiteWizard = lazy( () =>
	import( /* webpackChunkName: "sites-add" */ './AddSiteWizard' )
);
const SiteSettings = lazy( () =>
	import( /* webpackChunkName: "sites-settings" */ './SiteSettings' )
);
const FeedForm = lazy( () =>
	import( /* webpackChunkName: "sites-feed" */ './feeds/FeedForm' )
);
const FeedPreview = lazy( () =>
	import( /* webpackChunkName: "sites-feed-preview" */ './feeds/FeedPreview' )
);

/**
 * @return {import('react').ReactElement} The section.
 */
export default function SitesSection() {
	const api = useMemo( () => apiFromBoot(), [] );
	const [ route, setRoute ] = useState( () =>
		readView( window.location.search )
	);
	const [ feedRoute, setFeedRoute ] = useState( () =>
		readFeedRoute( window.location.search )
	);
	const [ openCount, setOpenCount ] = useState(
		Number( window.eorbSites?.openCount || 0 )
	);

	const go = useCallback( ( view, site = 0 ) => {
		window.history.pushState(
			{ tab: 'sites' },
			'',
			viewUrl( window.location.href, view, site )
		);
		setRoute( { view, site } );
		setFeedRoute( null );
	}, [] );

	// Feeds (M4-T31): `&feed=new`, `&feed={id}` and `&feed={id}&view=preview`; 0 is the list.
	const goFeed = useCallback( ( feed, preview = false ) => {
		window.history.pushState(
			{ tab: 'sites' },
			'',
			feedUrl( window.location.href, feed, preview )
		);
		setRoute( { view: 'sites', site: 0 } );
		setFeedRoute( feed ? { feed, preview: Boolean( preview ) } : null );
	}, [] );

	useEffect( () => {
		const onPop = () => {
			setRoute( readView( window.location.search ) );
			setFeedRoute( readFeedRoute( window.location.search ) );
		};
		window.addEventListener( 'popstate', onPop );
		return () => window.removeEventListener( 'popstate', onPop );
	}, [] );

	const fallback = (
		<SkeletonText lines={ 4 } label={ __( 'Loading', 'editorialorbit' ) } />
	);

	if ( feedRoute ) {
		return (
			<Suspense fallback={ fallback }>
				{ feedRoute.preview ? (
					<FeedPreview
						key={ feedRoute.feed }
						api={ api }
						feedId={ feedRoute.feed }
						goFeed={ goFeed }
					/>
				) : (
					<FeedForm
						key={ feedRoute.feed }
						api={ api }
						feedId={ feedRoute.feed }
						goFeed={ goFeed }
					/>
				) }
			</Suspense>
		);
	}
	if ( route.view === 'add' ) {
		return (
			<Suspense fallback={ fallback }>
				<AddSiteWizard api={ api } go={ go } />
			</Suspense>
		);
	}
	if ( route.view === 'site' && route.site ) {
		return (
			<Suspense fallback={ fallback }>
				<SiteSettings api={ api } siteId={ route.site } go={ go } />
			</Suspense>
		);
	}

	const tab = route.view === 'problems' ? 'problems' : 'sites';

	return (
		<div className="eo-sites">
			<Tabs
				selectedId={ tab }
				onSelect={ ( id ) =>
					go( id === 'problems' ? 'problems' : 'sites' )
				}
				variant="page"
			>
				<TabList
					aria-label={ __( 'Sites & feeds views', 'editorialorbit' ) }
				>
					<Tab id="sites">
						{ __( 'Sites & feeds', 'editorialorbit' ) }
					</Tab>
					<Tab id="problems">
						{ __( 'Connection problems', 'editorialorbit' ) }
						{ openCount > 0 && (
							<Badge
								variant="count"
								count={ openCount }
								className="eo-sites__count"
								aria-label={ sprintf(
									/* translators: %d: number of open problems. */
									__( '%d open', 'editorialorbit' ),
									openCount
								) }
							/>
						) }
					</Tab>
				</TabList>
			</Tabs>
			<div className="eo-sites__body">
				{ tab === 'problems' ? (
					<Suspense fallback={ fallback }>
						<ProblemsView
							api={ api }
							onOpenCount={ setOpenCount }
						/>
					</Suspense>
				) : (
					<SitesList
						api={ api }
						go={ go }
						goFeed={ goFeed }
						onOpenCount={ setOpenCount }
					/>
				) }
			</div>
		</div>
	);
}

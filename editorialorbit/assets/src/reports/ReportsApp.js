/**
 * The Reports page: header, tabs (`&tab=`), the shared range and filters, and the tab bodies.
 * Google tabs need the Reports provider set up; Team, Saved and Exports always work.
 */
import { Suspense, lazy, useCallback, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	IconChartBar,
	PageHeader,
	Tab,
	TabList,
	Tabs,
	useUrlParam,
} from '@editorialorbit/ui';
import { LoadingLayout, NotConnected, ReconnectBanner } from './parts';
import { reportTabs } from './model';
import { SaveReportDialog } from './SaveReportDialog';

const TABS = {
	overview: lazy( () =>
		import(
			/* webpackChunkName: "reports-overview" */ './tabs/OverviewTab'
		)
	),
	audience: lazy( () =>
		import(
			/* webpackChunkName: "reports-audience" */ './tabs/AudienceTab'
		)
	),
	content: lazy( () =>
		import( /* webpackChunkName: "reports-content" */ './tabs/ContentTab' )
	),
	search: lazy( () =>
		import( /* webpackChunkName: "reports-search" */ './tabs/SearchTab' )
	),
	'losing-traffic': lazy( () =>
		import(
			/* webpackChunkName: "reports-losing-traffic" */ './tabs/LosingTrafficTab'
		)
	),
	'ai-assistants': lazy( () =>
		import(
			/* webpackChunkName: "reports-ai-assistants" */ './tabs/AiAssistantsTab'
		)
	),
	goals: lazy( () =>
		import( /* webpackChunkName: "reports-goals" */ './tabs/GoalsTab' )
	),
	team: lazy( () =>
		import( /* webpackChunkName: "reports-team" */ './tabs/TeamTab' )
	),
	saved: lazy( () =>
		import( /* webpackChunkName: "reports-saved" */ './tabs/SavedTab' )
	),
	exports: lazy( () =>
		import( /* webpackChunkName: "reports-exports" */ './tabs/ExportsTab' )
	),
	post: lazy( () =>
		import( /* webpackChunkName: "reports-post" */ './tabs/PostView' )
	),
};

/**
 * The shared state from the URL (`range`, `from`, `to`, `compare`, `change`) and a saved
 * report (`saved=` state passed through `window.history.state`).
 *
 * @param {Object} reportsBoot Boot data.
 * @return {Object} State.
 */
function initialState( reportsBoot ) {
	const params = new URLSearchParams( window.location.search );
	const saved = window.history.state?.eorbReport || null;
	if ( saved ) {
		return saved;
	}
	const range =
		params.get( 'range' ) ||
		( params.get( 'from' ) ? 'custom' : 'last_28_days' );
	return {
		range,
		// A range in the address was picked: Team keeps it (teamRange()).
		rangeChosen: Boolean( params.get( 'range' ) || params.get( 'from' ) ),
		from: params.get( 'from' ) || undefined,
		to: params.get( 'to' ) || undefined,
		compare:
			params.get( 'compare' ) || reportsBoot.compareDefault || 'previous',
		change: params.get( 'change' ) || 'pct',
		filters: {},
	};
}

/**
 * @param {Object}   props
 * @param {Object}   props.boot        Screen boot data.
 * @param {Function} props.api         REST client.
 * @param {Object}   props.reportsBoot Reports boot data (`window.eorbReports`).
 */
export function ReportsApp( { boot, api, reportsBoot } ) {
	const [ tab, setTab ] = useUrlParam(
		'tab',
		reportsBoot.configured ? 'overview' : 'team'
	);
	const [ state, setStateRaw ] = useState( () =>
		initialState( reportsBoot )
	);
	const [ saving, setSaving ] = useState( false );

	const setState = useCallback( ( next ) => {
		setStateRaw( next );
		const url = new URL( window.location.href );
		[ 'range', 'from', 'to', 'compare', 'change' ].forEach( ( key ) => {
			if (
				next[ key ] &&
				! ( key === 'range' && next[ key ] === 'custom' )
			) {
				url.searchParams.set( key, next[ key ] );
			} else {
				url.searchParams.delete( key );
			}
		} );
		window.history.replaceState( window.history.state, '', url );
	}, [] );

	const tabs = reportTabs();
	const known = tab === 'post' || tabs.some( ( item ) => item.id === tab );
	const current = known ? tab : 'overview';
	const info = tabs.find( ( item ) => item.id === current );
	const Body = TABS[ current ];
	const needsGoogle = current === 'post' || ( info && info.google );
	const savable =
		! [ 'saved', 'exports', 'post', 'losing-traffic' ].includes(
			current
		) && ! ( needsGoogle && ! reportsBoot.configured );

	const updated = reportsBoot.lastUpdated
		? sprintf(
				/* translators: %s: date and time of the last update. */
				__(
					'Google Analytics and Search Console · updated %s',
					'editorialorbit'
				),
				new Intl.DateTimeFormat( undefined, {
					dateStyle: 'medium',
					timeStyle: 'short',
				} ).format( new Date( reportsBoot.lastUpdated ) )
		  )
		: __( 'How your content and your team perform', 'editorialorbit' );

	return (
		<div className="eo-reports">
			<PageHeader
				title={ __( 'Reports', 'editorialorbit' ) }
				icon={ IconChartBar }
				description={ updated }
				actions={
					savable ? (
						<Button
							variant="secondary"
							onClick={ () => setSaving( true ) }
						>
							{ __( 'Save view', 'editorialorbit' ) }
						</Button>
					) : undefined
				}
			/>
			<Tabs
				selectedId={ current === 'post' ? 'content' : current }
				onSelect={ setTab }
				variant="page"
			>
				<TabList aria-label={ __( 'Reports', 'editorialorbit' ) }>
					{ tabs.map( ( item ) => (
						<Tab key={ item.id } id={ item.id }>
							{ item.label }
						</Tab>
					) ) }
				</TabList>
			</Tabs>
			<div className="eo-reports__body">
				<ReconnectBanner reportsBoot={ reportsBoot } />
				{ needsGoogle && ! reportsBoot.configured ? (
					<NotConnected reportsBoot={ reportsBoot } />
				) : (
					<Suspense fallback={ <LoadingLayout /> }>
						<Body
							api={ api }
							boot={ boot }
							reportsBoot={ reportsBoot }
							state={ state }
							setState={ setState }
							openTab={ setTab }
						/>
					</Suspense>
				) }
			</div>
			{ saving && (
				<SaveReportDialog
					api={ api }
					screen={ current }
					state={ state }
					onClose={ () => setSaving( false ) }
				/>
			) }
		</div>
	);
}

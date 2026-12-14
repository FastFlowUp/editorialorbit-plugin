/**
 * The campaign page (SCR-PLAN-08, M1-T50; EO-PLAN-013, EO-PLAN-011, EO-PLAN-012):
 * `admin.php?page=eorb-campaigns&campaign={id}&tab=tasks|brief|content|details`.
 *
 * Breadcrumb (Campaigns › ancestors › this campaign, then its `CPN-` reference), colour and
 * title, description, the ⋯ More menu and the one primary button (Add task). Tabs Tasks and
 * Details on the left; on the right the health chip (worked out from the tasks or set by
 * hand, with where it came from and "Change" for the owner and campaign managers, M1-T104),
 * Started and Due, the done vs late bar, percent published, overdue count and counts by status, rolled up
 * across sub-campaigns unless "Include sub-campaigns" is off.
 *
 * Sub-campaigns (M1-T100, M1-T101): "Add sub-campaign" in ⋯ More and under Details › Basics
 * (disabled at the fifth level), "Move…", Delete asking what happens to sub-campaigns, a
 * warning Banner when the dates fall outside the parent's, and the roll-up (on-time rate and
 * the date range across sub-campaigns) or, with "Include sub-campaigns" off, this campaign
 * only.
 *
 * Comments, files and history (M1-T105, EO-PLAN-028): the right panel's Comments · Files
 * tabs under the progress card (`&rail=comments|attachments`, CampaignSide), ⋯ More ›
 * History (`&view=history`, the shared HistoryView with campaign wording from history.js)
 * and ⋯ More › Follow (`PUT|DELETE /campaigns/{id}/watch`).
 *
 * Hierarchy (M1-T103, EO-PLAN-026): the "Hierarchy" button opens the campaign tree drawer
 * (campaign-hierarchy/HierarchyDrawer.js) from the top-level ancestor down.
 *
 * Brief (M1-T107, EO-BRF-008): the Brief tab (campaign-brief/CampaignBrief.js); its History
 * is the campaign's. Content (M1-T106, EO-PLAN-031): every task's article and the files of the
 * tasks and campaigns, grid or list (CampaignContent.js, `&layout=list`).
 *
 * Analytics (M4-T27, EO-ANA-017): the campaign's Team and Performance reports, while the
 * Reports module is on (reports/CampaignAnalytics.js, a lazy chunk).
 */
import {
	Suspense,
	lazy,
	useCallback,
	useEffect,
	useMemo,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Avatar,
	Button,
	Card,
	EmptyState,
	IconButton,
	IconCalendar,
	IconCampaign,
	IconClock,
	IconDocument,
	IconGrid,
	IconList,
	IconMore,
	IconPlus,
	IconSuccess,
	IconWarning,
	Input,
	Menu,
	PageHeader,
	ProgressBar,
	SegmentedControl,
	Skeleton,
	Stat,
	StatGroup,
	StatusPill,
	Tab,
	TabList,
	TabPanel,
	Tabs,
	Toggle,
	useDateAdapter,
	useToast,
} from '@editorialorbit/ui';
import { DataTable } from '@editorialorbit/ui/table';
import { errorMessage } from '../common/api';
import { HealthChip } from '../common/components/HealthChip';
import { RefChip } from '../common/components/RefChip';
import { taskStatusSlug } from '../common/components/TaskCard';
import { QuickCreateDialog } from '../common/components/QuickCreate';
import { shortDate } from '../common/dates';
import { writePlanUrl } from '../common/plan-filters';
import { CampaignDialog, campaignLabelTypes } from '../common/CampaignDialog';
import { DeleteCampaignDialog } from '../common/DeleteCampaignDialog';
import { HealthDialog } from '../common/HealthDialog';
import { MoveCampaignDialog } from '../common/MoveCampaignDialog';
import { HierarchyDrawer } from '../campaign-hierarchy/HierarchyDrawer';
import { HistoryView } from '../task/HistoryView';
import { CampaignSide, RAILS } from './CampaignSide';
import { CampaignMembers } from './CampaignMembers';
import { CampaignContent, readLayout } from './CampaignContent';
import { CampaignBrief } from '../campaign-brief/CampaignBrief';
import { describeCampaignEntry } from './history';
import { TaskGrid, useTaskImages } from './TaskGrid';
import {
	DELETED_PARAM,
	MAX_DEPTH,
	campaignUrl,
	dateRange,
	healthSource,
	healthToast,
	healthUndoRequest,
	listUrl,
	outsideText,
	progressOf,
	savedToast,
	unavailableMessage,
} from '../common/campaigns';
import {
	ColorSquare,
	PersonCell,
	ProgressLegend,
	useAllCampaigns,
	usePeople,
} from '../common/parts';

const TABS = [ 'tasks', 'brief', 'content', 'details', 'analytics' ];

// The Analytics tab (SCR-ANA-08) comes with the Reports module.
const CampaignAnalytics = lazy( () =>
	import(
		/* webpackChunkName: "campaign-analytics" */ '../reports/CampaignAnalytics'
	)
);
const BUILT_IN = [
	'draft',
	'in-review',
	'needs-changes',
	'approved',
	'scheduled',
	'published',
];

/**
 * The page's state in the URL.
 *
 * @return {{id: number, tab: string, subs: boolean, rail: string, view: string|null}} State.
 */
export function readPageUrl() {
	const params = new URLSearchParams( window.location.search );
	const tab = params.get( 'tab' );
	const rail = params.get( 'rail' );
	return {
		id: parseInt( params.get( 'campaign' ) || '0', 10 ) || 0,
		tab: TABS.includes( tab ) ? tab : 'tasks',
		subs: params.get( 'subs' ) !== '0',
		rail: RAILS.includes( rail ) ? rail : 'comments',
		view: params.get( 'view' ) === 'history' ? 'history' : null,
	};
}

/**
 * Replace one URL parameter (no reload).
 *
 * @param {string}      key   Parameter.
 * @param {string|null} value Value; null removes it.
 */
function setUrlParam( key, value ) {
	const url = new URL( window.location.href );
	if ( value === null ) {
		url.searchParams.delete( key );
	} else {
		url.searchParams.set( key, value );
	}
	window.history.replaceState( window.history.state, '', url.toString() );
}

/**
 * Plain text of the stored description (it may hold a little HTML).
 *
 * @param {string} html Description.
 * @return {string} Text.
 */
export function plainText( html ) {
	if ( ! html ) {
		return '';
	}
	const doc = new window.DOMParser().parseFromString(
		String( html ),
		'text/html'
	);
	return ( doc.body.textContent || '' ).trim();
}

/**
 * "10 Nov 2026".
 *
 * @param {string|null} day `YYYY-MM-DD`.
 * @return {string} Text, or '—'.
 */
function longDay( day ) {
	if ( ! day ) {
		return '—';
	}
	try {
		return new Intl.DateTimeFormat( undefined, {
			day: 'numeric',
			month: 'short',
			year: 'numeric',
			timeZone: 'UTC',
		} ).format( new Date( `${ day }T12:00:00Z` ) );
	} catch {
		return day;
	}
}

/**
 * A task's status pill.
 *
 * @param {Object} props
 * @param {Object} props.task Task row.
 */
function TaskStatus( { task } ) {
	const slug = taskStatusSlug( task );
	return (
		<StatusPill
			status={ slug }
			label={ BUILT_IN.includes( slug ) ? undefined : task.status_label }
			size="sm"
		/>
	);
}

/**
 * A ring of the published share, beside the panel's title. Decorative: the progress bar
 * under it says the same in words.
 *
 * @param {Object} props
 * @param {number} props.value Published tasks.
 * @param {number} props.max   All tasks.
 */
function ProgressRing( { value, max } ) {
	const share = max > 0 ? Math.min( 1, value / max ) : 0;
	const radius = 20;
	const length = 2 * Math.PI * radius;
	return (
		<span className="eo-campaign-ring" aria-hidden="true">
			<svg viewBox="0 0 48 48" width="48" height="48">
				<circle
					className="eo-campaign-ring__track"
					cx="24"
					cy="24"
					r={ radius }
				/>
				<circle
					className="eo-campaign-ring__value"
					cx="24"
					cy="24"
					r={ radius }
					strokeDasharray={ `${ share * length } ${ length }` }
				/>
			</svg>
			<span className="eo-campaign-ring__text">
				{ Math.round( share * 100 ) }%
			</span>
		</span>
	);
}

/**
 * The campaign's numbers at a glance under the header (UI round 6): tasks, published,
 * overdue and on time, each with its pastel tile (R869).
 *
 * @param {Object}  props
 * @param {Object}  props.campaign Campaign.
 * @param {boolean} props.subs     Roll up sub-campaigns.
 */
function CampaignKpis( { campaign, subs } ) {
	const stats = ( subs ? campaign.rollup : campaign.own ) || {};
	const rate = stats.on_time_rate;
	return (
		<StatGroup className="eo-campaign-hero__kpis">
			<Stat
				label={ __( 'Tasks', 'editorialorbit' ) }
				value={ stats.tasks_total || 0 }
				icon={ IconDocument }
				tint="sky"
			/>
			<Stat
				label={ __( 'Published', 'editorialorbit' ) }
				value={ stats.published || 0 }
				icon={ IconSuccess }
				tint="mint"
			/>
			<Stat
				label={ __( 'Overdue', 'editorialorbit' ) }
				value={ stats.overdue || 0 }
				icon={ IconWarning }
				tint="pink"
			/>
			<Stat
				label={ __( 'On time', 'editorialorbit' ) }
				value={ typeof rate === 'number' ? rate : '—' }
				unit={ typeof rate === 'number' ? '%' : undefined }
				icon={ IconClock }
				tint="lilac"
			/>
		</StatGroup>
	);
}

/**
 * The right panel: health, dates, progress and counts (EO-PLAN-013).
 *
 * @param {Object}   props
 * @param {Object}   props.campaign         Campaign.
 * @param {boolean}  props.subs             Roll up sub-campaigns.
 * @param {Array}    props.tasks            The listed tasks (for custom status labels).
 * @param {Function} [props.onChangeHealth] Opens the health dialog (owner and managers).
 */
function ProgressPanel( { campaign, subs, tasks, onChangeHealth } ) {
	const stats = ( subs ? campaign.rollup : campaign.own ) || {};
	const total = stats.tasks_total || 0;
	const late = stats.overdue || 0;
	const done = stats.published || 0;
	const progress = progressOf( {
		progress: { done, late, total },
	} );
	const labels = {};
	( tasks || [] ).forEach( ( task ) => {
		labels[ task.status ] = task.status_label;
	} );
	const byStatus = Object.entries( stats.by_status || {} ).sort(
		( a, b ) => b[ 1 ] - a[ 1 ]
	);

	return (
		<Card
			as="aside"
			className="eo-campaign-panel"
			aria-label={ __( 'Campaign progress', 'editorialorbit' ) }
		>
			<div className="eo-campaign-panel__head">
				<ProgressRing value={ done } max={ total } />
				<div className="eo-campaign-panel__head-text">
					<h2 className="eo-campaign-panel__title">
						{ __( 'Progress', 'editorialorbit' ) }
					</h2>
					<span className="eo-campaign-panel__subtitle">
						{ sprintf(
							/* translators: 1: published tasks, 2: all tasks. */
							__( '%1$d of %2$d published', 'editorialorbit' ),
							done,
							total
						) }
					</span>
				</div>
			</div>
			{ campaign.health && (
				<div className="eo-campaign-panel__health">
					<div className="eo-campaign-panel__health-row">
						<HealthChip
							health={ campaign.health }
							manual={ campaign.health_manual }
							note={ campaign.health_note }
							size="md"
						/>
						{ onChangeHealth && (
							<Button
								variant="tertiary"
								size="sm"
								onClick={ onChangeHealth }
							>
								{ __( 'Change', 'editorialorbit' ) }
							</Button>
						) }
					</div>
					<p className="eo-campaign-panel__health-source">
						{ healthSource( campaign ) }
					</p>
					{ campaign.health_manual && campaign.health_note && (
						<p className="eo-campaign-panel__health-note">
							{ campaign.health_note }
						</p>
					) }
				</div>
			) }
			<dl className="eo-campaign-panel__dates">
				<div>
					<dt>{ __( 'Started', 'editorialorbit' ) }</dt>
					<dd>{ longDay( campaign.start_date ) }</dd>
				</div>
				<div>
					<dt>{ __( 'Due', 'editorialorbit' ) }</dt>
					<dd>{ longDay( campaign.end_date ) }</dd>
				</div>
			</dl>
			<div className="eo-campaign-progress">
				<ProgressBar
					variant="split"
					size="md"
					value={ done }
					late={ late }
					max={ Math.max( 1, total ) }
					label={ __( 'Campaign progress', 'editorialorbit' ) }
					valueText={ progress.label }
				/>
				<span
					className="eo-campaign-progress__count"
					aria-hidden="true"
				>
					{ progress.text }
				</span>
			</div>
			<ProgressLegend counts={ progress } />
			<p className="eo-campaign-panel__summary">
				{ sprintf(
					/* translators: 1: percent of tasks published, 2: number of overdue tasks. */
					_n(
						'%1$d%% published · %2$d overdue',
						'%1$d%% published · %2$d overdue',
						late,
						'editorialorbit'
					),
					stats.published_pct || 0,
					late
				) }
				{ typeof stats.on_time_rate === 'number' &&
					` · ${ sprintf(
						/* translators: %d: percent of published tasks that went out on or before their planned date. */
						__( '%d%% on time', 'editorialorbit' ),
						stats.on_time_rate
					) }` }
			</p>
			<p className="eo-campaign-panel__scope">
				{ subs && campaign.child_count > 0
					? __( 'Including sub-campaigns', 'editorialorbit' )
					: __( 'This campaign only', 'editorialorbit' ) }
				{ subs &&
					campaign.child_count > 0 &&
					( stats.date_range?.start !== campaign.start_date ||
						stats.date_range?.end !== campaign.end_date ) &&
					` · ${ sprintf(
						/* translators: %s: a date range such as "15 Sep – 15 Jan". */
						__( 'all dates %s', 'editorialorbit' ),
						dateRange(
							stats.date_range?.start,
							stats.date_range?.end
						)
					) }` }
			</p>
			{ byStatus.length > 0 && (
				<ul
					className="eo-campaign-panel__stats"
					aria-label={ __( 'Tasks by status', 'editorialorbit' ) }
				>
					{ byStatus.map( ( [ status, count ] ) => (
						<li key={ status }>
							<StatusPill
								status={ status }
								label={
									BUILT_IN.includes( status )
										? undefined
										: labels[ status ] || status
								}
								size="sm"
							/>
							<span>{ count }</span>
						</li>
					) ) }
				</ul>
			) }
		</Card>
	);
}

/**
 * @param {Object}   props
 * @param {Object}   props.boot Boot data.
 * @param {Function} props.api  REST client.
 */
export function CampaignPage( { boot, api } ) {
	const canManage = !! boot.can?.manage_campaigns;
	const canCreate = !! boot.can?.create_tasks;
	const toast = useToast();
	const dates = useDateAdapter();
	const initial = useMemo( readPageUrl, [] );
	const id = initial.id;
	const [ tab, setTab ] = useState( initial.tab );
	const reportsOn = ( boot.menu || [] ).some(
		( item ) => item.slug === 'eorb-reports'
	);
	const [ subs, setSubs ] = useState( initial.subs );
	const [ rail, setRail ] = useState( initial.rail );
	const [ view, setView ] = useState( initial.view );
	const [ layout, setLayout ] = useState( () =>
		readLayout( window.location.search )
	);
	const [ watching, setWatching ] = useState( false );
	const [ campaign, setCampaign ] = useState( null );
	const [ children, setChildren ] = useState( [] );
	const [ status, setStatus ] = useState( 'loading' );
	const [ failure, setFailure ] = useState( '' );
	const [ version, setVersion ] = useState( 0 );
	const [ search, setSearch ] = useState( '' );
	const [ dialog, setDialog ] = useState( null );
	const [ adding, setAdding ] = useState( false );
	const [ deleting, setDeleting ] = useState( false );
	const [ moving, setMoving ] = useState( false );
	const [ healthOpen, setHealthOpen ] = useState( false );
	const [ treeOpen, setTreeOpen ] = useState( false );
	const people = usePeople( api );
	const all = useAllCampaigns( api, version );

	const reload = useCallback(
		() => setVersion( ( value ) => value + 1 ),
		[]
	);

	useEffect( () => {
		let live = true;
		if ( ! campaign ) {
			setStatus( 'loading' );
		}
		Promise.all( [
			api( `/campaigns/${ id }`, {
				query: {
					include: [ 'tasks', 'ancestors', 'watchers' ],
					include_sub_campaigns: subs ? '1' : '0',
				},
			} ),
			api( '/campaigns', {
				query: { parent: id, status: 'all', per_page: 500 },
			} ).catch( () => [] ),
		] )
			.then( ( [ data, kids ] ) => {
				if ( ! live ) {
					return;
				}
				setCampaign( data );
				setWatching( Boolean( data.watching ) );
				setChildren( Array.isArray( kids ) ? kids : [] );
				setStatus( 'ready' );
				document.title = document.title.replace(
					/^[^‹]*‹/,
					`${ data.title } ‹`
				);
			} )
			.catch( ( error ) => {
				if ( ! live ) {
					return;
				}
				setStatus(
					error?.data?.status === 404 ||
						error?.code === 'eorb_not_found'
						? 'gone'
						: 'error'
				);
				setFailure(
					errorMessage(
						error,
						__(
							'Couldn’t load the campaign. Check your connection and try again.',
							'editorialorbit'
						)
					)
				);
			} );
		return () => {
			live = false;
		};
		// `campaign` only decides whether to show the skeleton.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ api, id, subs, version ] );

	const chooseTab = ( next ) => {
		setTab( next );
		setUrlParam( 'tab', next === 'tasks' ? null : next );
	};

	const chooseRail = ( next ) => {
		setRail( next );
		setUrlParam( 'rail', next === 'comments' ? null : next );
	};

	const chooseLayout = ( next ) => {
		setLayout( next );
		setUrlParam( 'layout', next === 'grid' ? null : next );
	};

	const chooseView = ( next ) => {
		setView( next );
		setUrlParam( 'view', next );
	};

	const chooseSubs = ( next ) => {
		setSubs( next );
		setUrlParam( 'subs', next ? null : '0' );
	};

	const tasks = useMemo( () => campaign?.tasks || [], [ campaign ] );
	const images = useTaskImages(
		api,
		id,
		subs,
		version,
		status === 'ready' && tab === 'tasks' && layout === 'grid'
	);
	const shown = useMemo( () => {
		const query = search.trim().toLowerCase();
		if ( ! query ) {
			return tasks;
		}
		return tasks.filter(
			( task ) =>
				( task.title || '' ).toLowerCase().includes( query ) ||
				( task.ref || '' ).toLowerCase() === query
		);
	}, [ tasks, search ] );

	const historyCalls = useMemo(
		() => ( {
			history: ( campaignId, page ) =>
				api.list( '/activity', {
					query: {
						object_type: 'campaign',
						object_id: campaignId,
						page,
						per_page: 20,
					},
				} ),
		} ),
		[ api ]
	);

	const subTitles = useMemo( () => {
		const map = {};
		all.forEach( ( item ) => {
			map[ item.id ] = item.title;
		} );
		return map;
	}, [ all ] );

	const describeEntry = useCallback(
		( entry ) =>
			describeCampaignEntry(
				entry,
				( campaignId ) => subTitles[ campaignId ]
			),
		[ subTitles ]
	);

	const planUrl = writePlanUrl(
		new URL(
			`${ boot.adminUrl || '/wp-admin/' }admin.php?page=eorb-plan`,
			window.location.href
		).toString(),
		{ view: 'list', filters: { campaign: [ String( id ) ] } }
	);

	if ( status === 'loading' ) {
		return (
			<div className="eo-campaign-page" aria-busy="true">
				<Skeleton variant="text" width="40%" />
				<Skeleton variant="text" width="60%" />
				<Skeleton variant="block" height={ 320 } />
			</div>
		);
	}

	if ( status === 'gone' || status === 'error' ) {
		return (
			<div className="eo-campaign-page">
				<PageHeader
					title={ __( 'Campaign', 'editorialorbit' ) }
					breadcrumb={ [
						{
							label: __( 'Campaigns', 'editorialorbit' ),
							href: listUrl( boot.adminUrl ),
						},
					] }
				/>
				{ status === 'gone' ? (
					<EmptyState
						size="page"
						message={ unavailableMessage() }
						action={
							<Button
								variant="secondary"
								onClick={ () =>
									window.location.assign(
										listUrl( boot.adminUrl )
									)
								}
							>
								{ __( 'Back to campaigns', 'editorialorbit' ) }
							</Button>
						}
					/>
				) : (
					<Banner
						kind="error"
						actions={
							<Button variant="secondary" onClick={ reload }>
								{ __( 'Try again', 'editorialorbit' ) }
							</Button>
						}
					>
						{ failure }
					</Banner>
				) }
			</div>
		);
	}

	const markStatus = ( next ) =>
		api( `/campaigns/${ id }`, {
			method: 'PATCH',
			data: { status: next },
		} )
			.then( () => {
				toast.show( {
					variant: 'success',
					message:
						next === 'completed'
							? __( 'Marked completed', 'editorialorbit' )
							: __( 'Marked active', 'editorialorbit' ),
				} );
				reload();
			} )
			.catch( ( error ) =>
				toast.show( {
					variant: 'error',
					message: errorMessage(
						error,
						__( 'Couldn’t save the campaign.', 'editorialorbit' )
					),
				} )
			);

	const deepest = ( campaign.depth || 0 ) >= MAX_DEPTH;
	const depthReason = __(
		'Campaigns can be nested 5 levels deep',
		'editorialorbit'
	);
	const toggleFollow = () => {
		const next = ! watching;
		setWatching( next );
		api( `/campaigns/${ id }/watch`, { method: next ? 'PUT' : 'DELETE' } )
			.then( ( result ) => {
				setWatching( Boolean( result?.watching ) );
				toast.show( {
					variant: 'success',
					message: next
						? __( 'Following this campaign', 'editorialorbit' )
						: __(
								'Stopped following this campaign',
								'editorialorbit'
						  ),
				} );
			} )
			.catch( ( error ) => {
				setWatching( ! next );
				toast.show( {
					variant: 'error',
					message: errorMessage(
						error,
						__( 'Couldn’t change following.', 'editorialorbit' )
					),
				} );
			} );
	};

	const moreItems = [
		{
			id: 'history',
			label: __( 'History', 'editorialorbit' ),
			onSelect: () => chooseView( 'history' ),
		},
		{
			id: 'follow',
			label: watching
				? __( 'Stop following', 'editorialorbit' )
				: __( 'Follow', 'editorialorbit' ),
			onSelect: toggleFollow,
		},
		{
			id: 'plan',
			label: __( 'Open in Plan', 'editorialorbit' ),
			onSelect: () => window.location.assign( planUrl ),
		},
	];
	if ( canManage ) {
		moreItems.push(
			'separator',
			{
				id: 'edit',
				label: __( 'Edit', 'editorialorbit' ),
				onSelect: () => setDialog( { mode: 'edit' } ),
			},
			{
				id: 'sub',
				label: __( 'Add sub-campaign', 'editorialorbit' ),
				disabled: deepest,
				description: deepest ? depthReason : undefined,
				onSelect: deepest
					? undefined
					: () => setDialog( { mode: 'new' } ),
			},
			{
				id: 'move',
				label: __( 'Move…', 'editorialorbit' ),
				onSelect: () => setMoving( true ),
			},
			// SCR-PLAN-15 (M1-T110): the templates bundle opens the dialog.
			...( window.editorialOrbit?.templates?.openSave
				? [
						{
							id: 'save-template',
							label: __( 'Save as template…', 'editorialorbit' ),
							onSelect: () =>
								window.editorialOrbit.templates.openSave( {
									type: 'campaign',
									id: campaign.id,
									title: campaign.title,
									tasks: campaign.rollup?.tasks_total || 0,
									subCampaigns: campaign.child_count || 0,
								} ),
						},
				  ]
				: [] ),
			campaign.status === 'completed'
				? {
						id: 'active',
						label: __( 'Mark active', 'editorialorbit' ),
						onSelect: () => markStatus( 'active' ),
				  }
				: {
						id: 'complete',
						label: __( 'Mark completed', 'editorialorbit' ),
						onSelect: () => markStatus( 'completed' ),
				  }
		);
		moreItems.push( 'separator', {
			id: 'delete',
			label: __( 'Delete', 'editorialorbit' ),
			tone: 'danger',
			onSelect: () => setDeleting( true ),
		} );
	}

	const breadcrumb = [
		{
			label: __( 'Campaigns', 'editorialorbit' ),
			href: listUrl( boot.adminUrl ),
		},
		...( campaign.ancestors || [] ).map( ( ancestor ) => ( {
			label: ancestor.title,
			href: campaignUrl( boot.adminUrl, ancestor.id ),
			color: ancestor.color,
		} ) ),
		{ label: campaign.title },
	];

	const columns = [
		{
			id: 'title',
			header: __( 'Title', 'editorialorbit' ),
			minWidth: 260,
			cell: ( { row } ) => {
				const task = row.original;
				const from =
					task.campaign_id && task.campaign_id !== id
						? subTitles[ task.campaign_id ]
						: '';
				return (
					<span className="eo-campaign-tasks__name">
						<a
							className="eo-campaign-tasks__title"
							href={ task.page_url }
						>
							{ task.title || __( 'Untitled', 'editorialorbit' ) }
						</a>
						<RefChip value={ task.ref } />
						{ from && (
							<span className="eo-campaign-muted">
								{ sprintf(
									/* translators: %s: sub-campaign title. */
									__( 'in %s', 'editorialorbit' ),
									from
								) }
							</span>
						) }
					</span>
				);
			},
		},
		{
			id: 'status',
			header: __( 'Status', 'editorialorbit' ),
			minWidth: 140,
			cell: ( { row } ) => <TaskStatus task={ row.original } />,
		},
		{
			id: 'assignee',
			header: __( 'Assignee', 'editorialorbit' ),
			minWidth: 160,
			cell: ( { row } ) => (
				<PersonCell
					person={ row.original.assignee }
					empty={ __( 'Unassigned', 'editorialorbit' ) }
				/>
			),
		},
		{
			id: 'due',
			header: __( 'Due', 'editorialorbit' ),
			minWidth: 96,
			cell: ( { row } ) => {
				const text = shortDate( dates, row.original.due_at ) || '—';
				return row.original.is_overdue ? (
					<span className="eo-campaign-tasks__overdue">
						{ text }
						<span className="screen-reader-text">
							{ __( '(overdue)', 'editorialorbit' ) }
						</span>
					</span>
				) : (
					text
				);
			},
		},
	];

	const addTask = canCreate ? (
		<Button
			variant="primary"
			icon={ IconPlus }
			onClick={ () => setAdding( true ) }
		>
			{ __( 'Add task', 'editorialorbit' ) }
		</Button>
	) : undefined;

	const hidden = tasks.length - shown.length;
	const description = plainText( campaign.description );
	const parent = ( campaign.ancestors || [] ).slice( -1 )[ 0 ];
	const parentFull = parent
		? all.find( ( item ) => item.id === parent.id )
		: null;
	const labelGroups = Object.entries( campaign.labels || {} );
	const labelNames = Object.fromEntries(
		campaignLabelTypes().map( ( type ) => [ type.slug, type.name ] )
	);

	return (
		<div
			className="eo-campaign-page"
			style={ {
				'--eo-campaign-color':
					campaign.color || 'var(--eo-color-accent)',
			} }
		>
			<section
				className="eo-campaign-hero"
				aria-label={ __( 'Campaign summary', 'editorialorbit' ) }
			>
				<PageHeader
					breadcrumb={ breadcrumb }
					title={
						<span className="eo-campaign-page__title">
							<span
								className="eo-campaign-hero__mark"
								aria-hidden="true"
							>
								<IconCampaign
									size={ 22 }
									strokeWidth={ 1.75 }
								/>
							</span>
							{ campaign.title }
						</span>
					}
					meta={
						<span className="eo-campaign-hero__meta">
							<RefChip value={ campaign.ref } />
							{ campaign.status === 'completed' && (
								<StatusPill
									status="published"
									label={ __(
										'Completed',
										'editorialorbit'
									) }
									size="sm"
								/>
							) }
							<HealthChip
								health={ campaign.health }
								manual={ campaign.health_manual }
								note={ campaign.health_note }
							/>
							{ ( campaign.start_date || campaign.end_date ) && (
								<span className="eo-campaign-hero__chip">
									<IconCalendar size={ 14 } aria-hidden />
									{ dateRange(
										campaign.start_date,
										campaign.end_date
									) }
								</span>
							) }
							{ campaign.owner && (
								<span className="eo-campaign-hero__chip">
									<Avatar
										name={ campaign.owner.name }
										id={ campaign.owner.id }
										size="xs"
										decorative
									/>
									{ campaign.owner.name }
								</span>
							) }
						</span>
					}
					description={ description || undefined }
					actions={
						<>
							<Button
								variant="secondary"
								onClick={ () => setTreeOpen( true ) }
							>
								{ __( 'Hierarchy', 'editorialorbit' ) }
							</Button>
							<Menu
								placement="bottom-end"
								trigger={
									<IconButton
										variant="bordered"
										icon={ IconMore }
										label={ __(
											'More actions',
											'editorialorbit'
										) }
									/>
								}
								items={ moreItems }
							/>
						</>
					}
					primaryAction={ addTask }
				/>
				<CampaignKpis campaign={ campaign } subs={ subs } />
			</section>
			{ campaign.outside_parent_dates && parent && (
				<Banner kind="warning" className="eo-campaign-page__warning">
					{ outsideText( parent.title ) }
					{ parentFull &&
						`: ${ sprintf(
							/* translators: 1: this campaign's dates, 2: parent title, 3: parent's dates. */
							__(
								'this campaign runs %1$s, %2$s runs %3$s.',
								'editorialorbit'
							),
							dateRange( campaign.start_date, campaign.end_date ),
							parent.title,
							dateRange(
								parentFull.start_date,
								parentFull.end_date
							)
						) }` }
				</Banner>
			) }
			<div className="eo-campaign-page__body">
				{ view === 'history' ? (
					<HistoryView
						objectType="campaign"
						objectId={ id }
						calls={ historyCalls }
						onBack={ () => chooseView( null ) }
						describe={ describeEntry }
					/>
				) : (
					<Tabs selectedId={ tab } onSelect={ chooseTab }>
						<div>
							<TabList
								className="eo-campaign-page__tabs"
								aria-label={ __(
									'Campaign sections',
									'editorialorbit'
								) }
							>
								<Tab id="tasks">
									{ __( 'Tasks', 'editorialorbit' ) }
								</Tab>
								<Tab id="brief">
									{ __( 'Brief', 'editorialorbit' ) }
								</Tab>
								<Tab id="content">
									{ __( 'Content', 'editorialorbit' ) }
								</Tab>
								<Tab id="details">
									{ __( 'Details', 'editorialorbit' ) }
								</Tab>
								{ reportsOn && (
									<Tab id="analytics">
										{ __( 'Analytics', 'editorialorbit' ) }
									</Tab>
								) }
							</TabList>
							<TabPanel tabId="tasks">
								<div className="eo-campaign-tasks__toolbar">
									<Input
										variant="search"
										className="eo-campaign-tasks__search"
										aria-label={ __(
											'Search tasks',
											'editorialorbit'
										) }
										placeholder={ __(
											'Search tasks',
											'editorialorbit'
										) }
										value={ search }
										onChange={ setSearch }
									/>
									<span className="eo-campaign-tasks__spring" />
									<Toggle
										label={ __(
											'Include sub-campaigns',
											'editorialorbit'
										) }
										checked={ subs }
										onChange={ chooseSubs }
									/>
									<SegmentedControl
										label={ __(
											'Show as',
											'editorialorbit'
										) }
										variant="icon-text"
										size="sm"
										value={ layout }
										onChange={ chooseLayout }
										options={ [
											{
												value: 'grid',
												label: __(
													'Grid',
													'editorialorbit'
												),
												icon: IconGrid,
											},
											{
												value: 'list',
												label: __(
													'List',
													'editorialorbit'
												),
												icon: IconList,
											},
										] }
									/>
								</div>
								{ layout === 'grid' && shown.length > 0 ? (
									<TaskGrid
										tasks={ shown }
										images={ images }
										campaignId={ id }
										subTitles={ subTitles }
										dates={ dates }
										label={ sprintf(
											/* translators: %s: campaign title. */
											__(
												'Tasks in %s',
												'editorialorbit'
											),
											campaign.title
										) }
									/>
								) : (
									<DataTable
										caption={ sprintf(
											/* translators: %s: campaign title. */
											__(
												'Tasks in %s',
												'editorialorbit'
											),
											campaign.title
										) }
										columns={ columns }
										data={ shown }
										getRowId={ ( task ) =>
											String( task.id )
										}
										empty={
											search.trim() ? (
												<EmptyState
													kind="filtered"
													message={ __(
														'No tasks match this search.',
														'editorialorbit'
													) }
													onClearFilters={ () =>
														setSearch( '' )
													}
												/>
											) : (
												<EmptyState
													message={ __(
														'No tasks in this campaign yet.',
														'editorialorbit'
													) }
													action={
														canCreate ? (
															<Button
																variant="secondary"
																icon={
																	IconPlus
																}
																onClick={ () =>
																	setAdding(
																		true
																	)
																}
															>
																{ __(
																	'Add task',
																	'editorialorbit'
																) }
															</Button>
														) : undefined
													}
												/>
											)
										}
									/>
								) }
								<div className="eo-campaign-tasks__footer">
									<span>
										{ hidden > 0
											? sprintf(
													/* translators: 1: tasks shown, 2: all tasks, 3: tasks hidden. */
													__(
														'%1$d of %2$d tasks · %3$d hidden by filters',
														'editorialorbit'
													),
													shown.length,
													tasks.length,
													hidden
											  )
											: sprintf(
													/* translators: %d: number of tasks. */
													_n(
														'%d task',
														'%d tasks',
														tasks.length,
														'editorialorbit'
													),
													tasks.length
											  ) }
									</span>
									<a href={ planUrl }>
										{ __(
											'Open in Plan',
											'editorialorbit'
										) }
									</a>
								</div>
							</TabPanel>
							<TabPanel tabId="brief">
								{ tab === 'brief' && (
									<CampaignBrief
										campaignId={ id }
										api={ api }
										boot={ boot }
										uploads={
											window.editorialOrbitCampaigns
												?.uploads
										}
										onOpenHistory={ () =>
											chooseView( 'history' )
										}
										// R565: no request (and no 404) for a campaign without a brief.
										start={ {
											hasBrief: campaign.has_brief,
											templates: campaign.brief_templates,
											canEdit: Boolean(
												campaign.can?.edit
											),
										} }
										onChanged={ () =>
											setCampaign( ( current ) =>
												current
													? {
															...current,
															has_brief: true,
													  }
													: current
											)
										}
									/>
								) }
							</TabPanel>
							<TabPanel tabId="content">
								{ tab === 'content' && (
									<CampaignContent
										campaignId={ id }
										api={ api }
										subs={ subs }
										onSubs={ chooseSubs }
										layout={ layout }
										onLayout={ chooseLayout }
										version={ version }
										onAdd={
											canCreate
												? () => setAdding( true )
												: undefined
										}
									/>
								) }
							</TabPanel>
							<TabPanel tabId="details">
								<Card
									title={ __( 'Basics', 'editorialorbit' ) }
									headingLevel={ 2 }
								>
									<dl className="eo-campaign-details">
										<dt>
											{ __( 'Owner', 'editorialorbit' ) }
										</dt>
										<dd>
											<PersonCell
												person={ campaign.owner }
												empty={ __(
													'No owner',
													'editorialorbit'
												) }
											/>
										</dd>
										<dt>
											{ __( 'Inside', 'editorialorbit' ) }
										</dt>
										<dd>
											{ parent ? (
												<a
													href={ campaignUrl(
														boot.adminUrl,
														parent.id
													) }
												>
													{ parent.title }
												</a>
											) : (
												__(
													'Top level',
													'editorialorbit'
												)
											) }
										</dd>
										<dt>
											{ __(
												'Sub-campaigns',
												'editorialorbit'
											) }
										</dt>
										<dd>
											{ children.length ? (
												<ul className="eo-campaign-details__list">
													{ children.map(
														( child ) => (
															<li
																key={ child.id }
															>
																<ColorSquare
																	color={
																		child.color
																	}
																/>
																<a
																	href={ campaignUrl(
																		boot.adminUrl,
																		child.id
																	) }
																>
																	{
																		child.title
																	}
																</a>
															</li>
														)
													) }
												</ul>
											) : (
												__( 'None', 'editorialorbit' )
											) }
											{ canManage && (
												<Button
													variant="secondary"
													size="sm"
													icon={ IconPlus }
													className="eo-campaign-details__add"
													disabled={ deepest }
													disabledReason={
														deepest
															? depthReason
															: undefined
													}
													onClick={ () =>
														setDialog( {
															mode: 'new',
														} )
													}
												>
													{ __(
														'Add sub-campaign',
														'editorialorbit'
													) }
												</Button>
											) }
										</dd>
										<dt>
											{ __( 'Dates', 'editorialorbit' ) }
										</dt>
										<dd>
											{ dateRange(
												campaign.start_date,
												campaign.end_date
											) }
										</dd>
										<dt>
											{ __( 'Status', 'editorialorbit' ) }
										</dt>
										<dd>
											{ campaign.status === 'completed'
												? sprintf(
														/* translators: %s: date. */
														__(
															'Completed %s',
															'editorialorbit'
														),
														shortDate(
															dates,
															campaign.completed_at
														)
												  )
												: __(
														'Active',
														'editorialorbit'
												  ) }
										</dd>
										{ labelGroups.map(
											( [ slug, terms ] ) => (
												<div
													key={ slug }
													style={ {
														display: 'contents',
													} }
												>
													<dt>
														{ labelNames[ slug ] ||
															slug }
													</dt>
													<dd>
														{ terms
															.map(
																( term ) =>
																	term.name
															)
															.join( ', ' ) }
													</dd>
												</div>
											)
										) }
										<dt>
											{ __(
												'Created',
												'editorialorbit'
											) }
										</dt>
										<dd>
											{ shortDate(
												dates,
												campaign.created_at
											) }
										</dd>
									</dl>
								</Card>
							</TabPanel>
							{ reportsOn && (
								<TabPanel tabId="analytics">
									{ tab === 'analytics' && (
										<Suspense
											fallback={
												<Skeleton className="eo-campaign-analytics__loading" />
											}
										>
											<CampaignAnalytics
												api={ api }
												boot={ boot }
												campaignId={ id }
											/>
										</Suspense>
									) }
								</TabPanel>
							) }
						</div>
					</Tabs>
				) }
				<div className="eo-campaign-page__side">
					{ canManage && (
						<CampaignMembers
							campaign={ campaign }
							api={ api }
							people={ people }
							onChanged={ reload }
						/>
					) }
					<ProgressPanel
						campaign={ campaign }
						subs={ subs }
						tasks={ tasks }
						onChangeHealth={
							campaign.can?.set_health
								? () => setHealthOpen( true )
								: undefined
						}
					/>
					<CampaignSide
						campaignId={ id }
						boot={ boot }
						api={ api }
						canManage={ canManage }
						uploads={ window.editorialOrbitCampaigns?.uploads }
						rail={ rail }
						onRail={ chooseRail }
					/>
				</div>
			</div>
			{ canCreate && (
				<QuickCreateDialog
					open={ adding }
					onOpenChange={ setAdding }
					defaults={ { campaign_id: id } }
					onCreated={ ( task ) => {
						setAdding( false );
						reload();
						toast.show( {
							variant: 'success',
							message: __( 'Task created', 'editorialorbit' ),
							action: task?.page_url
								? {
										label: __( 'Open', 'editorialorbit' ),
										onAction: () =>
											window.location.assign(
												task.page_url
											),
								  }
								: undefined,
						} );
					} }
				/>
			) }
			{ canManage && (
				<CampaignDialog
					open={ !! dialog }
					onOpenChange={ ( open ) => ! open && setDialog( null ) }
					api={ api }
					campaign={ dialog?.mode === 'edit' ? campaign : undefined }
					defaults={ { parent_id: id } }
					campaigns={ all }
					people={ people }
					onSaved={ ( saved, created ) => {
						setDialog( null );
						reload();
						toast.show( {
							...savedToast( saved, created ),
							action:
								created && saved?.id
									? {
											label: __(
												'Open',
												'editorialorbit'
											),
											onAction: () =>
												window.location.assign(
													campaignUrl(
														boot.adminUrl,
														saved.id
													)
												),
									  }
									: undefined,
						} );
					} }
				/>
			) }
			{ canManage && (
				<MoveCampaignDialog
					open={ moving }
					onOpenChange={ setMoving }
					api={ api }
					campaign={ campaign }
					campaigns={ all }
					onMoved={ ( moved, parentTitle ) => {
						setMoving( false );
						reload();
						toast.show( {
							variant: 'success',
							message: parentTitle
								? sprintf(
										/* translators: %s: campaign title. */
										__( 'Moved to %s', 'editorialorbit' ),
										parentTitle
								  )
								: __(
										'Moved to the top level',
										'editorialorbit'
								  ),
						} );
					} }
				/>
			) }
			{ campaign.can?.set_health && (
				<HealthDialog
					open={ healthOpen }
					onOpenChange={ setHealthOpen }
					api={ api }
					campaign={ campaign }
					onSaved={ ( saved, before ) => {
						setHealthOpen( false );
						reload();
						toast.show( {
							variant: 'undo',
							message: healthToast( saved ),
							action: {
								label: __( 'Undo', 'editorialorbit' ),
								onAction: () =>
									api( `/campaigns/${ id }`, {
										method: 'PATCH',
										data: healthUndoRequest( before ),
									} ).then( reload, ( error ) =>
										toast.show( {
											variant: 'error',
											message: errorMessage(
												error,
												__(
													'Couldn’t undo the change.',
													'editorialorbit'
												)
											),
										} )
									),
							},
						} );
					} }
				/>
			) }
			<HierarchyDrawer
				open={ treeOpen }
				onOpenChange={ setTreeOpen }
				api={ api }
				campaignId={ id }
				version={ version }
				onAddSub={
					canManage
						? () => {
								setTreeOpen( false );
								setDialog( { mode: 'new' } );
						  }
						: undefined
				}
				addSubDisabled={ deepest }
				onMove={
					canManage
						? () => {
								setTreeOpen( false );
								setMoving( true );
						  }
						: undefined
				}
			/>
			{ canManage && (
				<DeleteCampaignDialog
					open={ deleting }
					onOpenChange={ setDeleting }
					api={ api }
					campaign={ campaign }
					campaigns={ all }
					onDeleted={ () =>
						window.location.assign(
							listUrl( boot.adminUrl, { [ DELETED_PARAM ]: '1' } )
						)
					}
				/>
			) }
		</div>
	);
}

export default CampaignPage;

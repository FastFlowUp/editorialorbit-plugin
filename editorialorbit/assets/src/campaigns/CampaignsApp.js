/**
 * Campaigns (SCR-PLAN-07, M1-T50; EO-PLAN-011, EO-PLAN-012, EO-PLAN-013):
 * `admin.php?page=eorb-campaigns&status=active|completed|all&tree=1`.
 *
 * Page header with the one primary button (New campaign, for `eorb_manage_campaigns`), then
 * Active | Completed | All, Any health, Any owner, "Show hierarchy" and the search; then the campaigns as
 * a tree table (24px per level, chevron and "2 sub" on parents, the collapsed parents
 * remembered in this browser). Each row: owner, dates, health (worked out or set by hand, M1-T104),
 * done vs late progress across sub-campaigns, and a ⋯ menu.
 *
 * Sub-campaigns (M1-T100, M1-T101): "Add sub-campaign" (disabled at the fifth level), "Move
 * to…" and Delete, which asks what happens to sub-campaigns; a sub-campaign whose dates fall
 * outside its parent's carries a warning badge in Dates.
 *
 * Any health keeps the campaigns with that health and their ancestors (M1-T104). Seam for a
 * later task: "Save as template" (M1-T110) is not in the menu yet.
 */
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Banner,
	Button,
	EmptyState,
	IconButton,
	IconCampaign,
	IconChevronDown,
	IconChevronRight,
	IconMore,
	IconPlus,
	IconSuccess,
	IconWarning,
	Input,
	Menu,
	PageHeader,
	SegmentedControl,
	Select,
	Stat,
	StatGroup,
	Toggle,
	useToast,
} from '@editorialorbit/ui';
import { DataTable } from '@editorialorbit/ui/table';
import { HealthChip } from '../common/components/HealthChip';
import { errorMessage } from '../common/api';
import { CampaignDialog } from '../common/CampaignDialog';
import { DeleteCampaignDialog } from '../common/DeleteCampaignDialog';
import { MoveCampaignDialog } from '../common/MoveCampaignDialog';
import {
	DELETED_PARAM,
	MAX_DEPTH,
	campaignUrl,
	countTree,
	dateRange,
	filterTree,
	flattenTree,
	HEALTH_VALUES,
	healthLabel,
	outsideText,
	progressOf,
	savedToast,
	subLabel,
	treeToList,
} from '../common/campaigns';
import {
	PersonCell,
	ProgressCell,
	ProgressLegend,
	useAllCampaigns,
	usePeople,
} from '../common/parts';

const STATUSES = [ 'active', 'completed', 'all' ];
const COLLAPSED_KEY = 'eorb-campaigns-collapsed';

/**
 * The list's state in the URL.
 *
 * @return {{status: string, tree: boolean, search: string, owner: string, health: string, isNew: boolean}} State.
 */
export function readListUrl() {
	const params = new URLSearchParams( window.location.search );
	const status = params.get( 'status' );
	return {
		status: STATUSES.includes( status ) ? status : 'active',
		tree: params.get( 'tree' ) !== '0',
		search: params.get( 'search' ) || '',
		owner: params.get( 'owner' ) || '',
		health: HEALTH_VALUES.includes( params.get( 'health' ) )
			? params.get( 'health' )
			: '',
		isNew: params.get( 'new' ) === '1',
	};
}

/**
 * Write the list's state to the URL (replace, no reload).
 *
 * @param {Object} state `{status, tree, search, owner, health}`.
 */
function writeListUrl( state ) {
	const url = new URL( window.location.href );
	const set = ( key, value, fallback ) => {
		if ( value === fallback || value === '' ) {
			url.searchParams.delete( key );
		} else {
			url.searchParams.set( key, value );
		}
	};
	set( 'status', state.status, 'active' );
	set( 'tree', state.tree ? '1' : '0', '1' );
	set( 'search', state.search, '' );
	set( 'owner', state.owner, '' );
	set( 'health', state.health, '' );
	url.searchParams.delete( 'new' );
	window.history.replaceState( window.history.state, '', url.toString() );
}

/**
 * Collapsed parents, remembered in this browser.
 *
 * @return {Set<number>} IDs.
 */
function readCollapsed() {
	try {
		const list = JSON.parse(
			window.localStorage.getItem( COLLAPSED_KEY ) || '[]'
		);
		return new Set( Array.isArray( list ) ? list.map( Number ) : [] );
	} catch {
		return new Set();
	}
}

/**
 * @param {Object}   props
 * @param {Object}   props.boot Boot data.
 * @param {Function} props.api  REST client.
 */
export function CampaignsApp( { boot, api } ) {
	const canManage = !! boot.can?.manage_campaigns;
	const toast = useToast();
	const [ state, setState ] = useState( readListUrl );
	const [ campaigns, setCampaigns ] = useState( [] );
	const [ loading, setLoading ] = useState( true );
	const [ error, setError ] = useState( '' );
	const [ version, setVersion ] = useState( 0 );
	const [ collapsed, setCollapsed ] = useState( readCollapsed );
	const [ dialog, setDialog ] = useState( () =>
		canManage && readListUrl().isNew ? { mode: 'new' } : null
	);
	const [ deleting, setDeleting ] = useState( null );
	const [ moving, setMoving ] = useState( null );
	const people = usePeople( api );
	const all = useAllCampaigns( api, version );

	// Back from a deleted campaign's page: say so once.
	useEffect( () => {
		const url = new URL( window.location.href );
		if ( url.searchParams.get( DELETED_PARAM ) === '1' ) {
			toast.show( {
				variant: 'success',
				message: __( 'Campaign deleted', 'editorialorbit' ),
			} );
			url.searchParams.delete( DELETED_PARAM );
			window.history.replaceState(
				window.history.state,
				'',
				url.toString()
			);
		}
	}, [ toast ] );

	const update = useCallback( ( changes ) => {
		setState( ( current ) => {
			const next = { ...current, ...changes };
			writeListUrl( next );
			return next;
		} );
	}, [] );

	// Debounce the search box into the request.
	const [ text, setText ] = useState( state.search );
	useEffect( () => {
		if ( text === state.search ) {
			return undefined;
		}
		const timer = window.setTimeout(
			() => update( { search: text } ),
			250
		);
		return () => window.clearTimeout( timer );
	}, [ text, state.search, update ] );

	useEffect( () => {
		let live = true;
		setLoading( true );
		setError( '' );
		api( '/campaigns', {
			query: {
				status: state.status,
				tree: state.tree,
				search: state.search,
				per_page: 500,
			},
		} )
			.then( ( data ) => {
				if ( live ) {
					setCampaigns( Array.isArray( data ) ? data : [] );
				}
			} )
			.catch( ( failure ) => {
				if ( live ) {
					setError(
						errorMessage(
							failure,
							__(
								'Couldn’t load campaigns. Check your connection and try again.',
								'editorialorbit'
							)
						)
					);
				}
			} )
			.finally( () => live && setLoading( false ) );
		return () => {
			live = false;
		};
	}, [ api, state.status, state.tree, state.search, version ] );

	const reload = () => setVersion( ( value ) => value + 1 );

	const toggle = ( id ) => {
		setCollapsed( ( current ) => {
			const next = new Set( current );
			if ( next.has( id ) ) {
				next.delete( id );
			} else {
				next.add( id );
			}
			try {
				window.localStorage.setItem(
					COLLAPSED_KEY,
					JSON.stringify( [ ...next ] )
				);
			} catch {}
			return next;
		} );
	};

	const owners = useMemo( () => {
		const map = new Map();
		treeToList( campaigns ).forEach( ( campaign ) => {
			if ( campaign.owner ) {
				map.set( String( campaign.owner.id ), campaign.owner.name );
			}
		} );
		return [ ...map.entries() ]
			.map( ( [ value, label ] ) => ( { value, label } ) )
			.sort( ( a, b ) => a.label.localeCompare( b.label ) );
	}, [ campaigns ] );

	const visible = useMemo(
		() =>
			state.owner || state.health
				? filterTree(
						campaigns,
						( campaign ) =>
							( ! state.owner ||
								String( campaign.owner?.id || '' ) ===
									state.owner ) &&
							( ! state.health ||
								campaign.health === state.health )
				  )
				: campaigns,
		[ campaigns, state.owner, state.health ]
	);

	const rows = useMemo(
		() =>
			state.tree
				? flattenTree( visible, collapsed )
				: visible.map( ( campaign ) => ( {
						campaign,
						level: 0,
						hasChildren: false,
						expanded: false,
				  } ) ),
		[ visible, collapsed, state.tree ]
	);

	const counts = useMemo( () => countTree( visible ), [ visible ] );

	// The KPI tiles (UI round 6): every campaign in this status, by health.
	const healthCounts = useMemo( () => {
		const out = { all: 0, on_track: 0, at_risk: 0, off_track: 0 };
		treeToList( campaigns ).forEach( ( campaign ) => {
			out.all++;
			if ( campaign.health in out ) {
				out[ campaign.health ]++;
			}
		} );
		return out;
	}, [ campaigns ] );

	const healthHref = ( health ) => {
		const url = new URL( window.location.href );
		url.searchParams.set( 'health', health );
		return url.toString();
	};

	const titles = useMemo( () => {
		const map = {};
		all.forEach( ( item ) => {
			map[ item.id ] = item.title;
		} );
		return map;
	}, [ all ] );

	const setStatus = ( campaign, status ) =>
		api( `/campaigns/${ campaign.id }`, {
			method: 'PATCH',
			data: { status },
		} )
			.then( () => {
				toast.show( {
					variant: 'success',
					message:
						status === 'completed'
							? __( 'Marked completed', 'editorialorbit' )
							: __( 'Marked active', 'editorialorbit' ),
				} );
				reload();
			} )
			.catch( ( failure ) =>
				toast.show( {
					variant: 'error',
					message: errorMessage(
						failure,
						__( 'Couldn’t save the campaign.', 'editorialorbit' )
					),
				} )
			);

	const rowMenu = ( campaign ) => {
		const open = {
			id: 'open',
			label: __( 'Open', 'editorialorbit' ),
			onSelect: () =>
				window.location.assign(
					campaignUrl( boot.adminUrl, campaign.id )
				),
		};
		if ( ! canManage ) {
			return [ open ];
		}
		const items = [
			open,
			{
				id: 'edit',
				label: __( 'Edit', 'editorialorbit' ),
				onSelect: () => setDialog( { mode: 'edit', campaign } ),
			},
		];
		const deepest = ( campaign.depth || 0 ) >= MAX_DEPTH;
		items.push(
			{
				id: 'sub',
				label: __( 'Add sub-campaign', 'editorialorbit' ),
				disabled: deepest,
				description: deepest
					? __(
							'Campaigns can be nested 5 levels deep',
							'editorialorbit'
					  )
					: undefined,
				onSelect: deepest
					? undefined
					: () => setDialog( { mode: 'new', parentId: campaign.id } ),
			},
			{
				id: 'move',
				label: __( 'Move to…', 'editorialorbit' ),
				onSelect: () => setMoving( campaign ),
			}
		);
		items.push(
			campaign.status === 'completed'
				? {
						id: 'active',
						label: __( 'Mark active', 'editorialorbit' ),
						onSelect: () => setStatus( campaign, 'active' ),
				  }
				: {
						id: 'complete',
						label: __( 'Mark completed', 'editorialorbit' ),
						onSelect: () => setStatus( campaign, 'completed' ),
				  }
		);
		items.push( 'separator', {
			id: 'delete',
			label: __( 'Delete', 'editorialorbit' ),
			tone: 'danger',
			onSelect: () => setDeleting( campaign ),
		} );
		return items;
	};

	const columns = [
		{
			id: 'campaign',
			header: __( 'Campaign', 'editorialorbit' ),
			minWidth: 220,
			cell: ( { row } ) => {
				const { campaign, level, hasChildren, expanded } = row.original;
				return (
					<span
						className="eo-campaigns__name"
						style={ { paddingInlineStart: `${ level * 24 }px` } }
					>
						{ hasChildren ? (
							<IconButton
								size="sm"
								icon={
									expanded
										? IconChevronDown
										: IconChevronRight
								}
								label={
									expanded
										? sprintf(
												/* translators: %s: campaign title. */
												__(
													'Hide sub-campaigns of %s',
													'editorialorbit'
												),
												campaign.title
										  )
										: sprintf(
												/* translators: %s: campaign title. */
												__(
													'Show sub-campaigns of %s',
													'editorialorbit'
												),
												campaign.title
										  )
								}
								aria-expanded={ expanded }
								tooltip={ false }
								onClick={ () => toggle( campaign.id ) }
							/>
						) : (
							state.tree && (
								<span
									className="eo-campaigns__spacer"
									aria-hidden="true"
								/>
							)
						) }
						<span
							className="eo-campaigns__mark"
							style={ {
								'--eo-campaign-color':
									campaign.color ||
									'var(--eo-color-line-strong)',
							} }
							aria-hidden="true"
						/>
						<span className="eo-campaigns__text">
							<span className="eo-campaigns__line">
								<a
									className="eo-campaigns__title"
									href={ campaignUrl(
										boot.adminUrl,
										campaign.id
									) }
								>
									{ campaign.title }
								</a>
								{ campaign.child_count > 0 && (
									<Badge size="sm">
										{ subLabel( campaign.child_count ) }
									</Badge>
								) }
							</span>
							<span className="eo-campaigns__sub">
								{ [
									campaign.ref,
									sprintf(
										/* translators: %d: number of tasks. */
										_n(
											'%d task',
											'%d tasks',
											progressOf( campaign ).total,
											'editorialorbit'
										),
										progressOf( campaign ).total
									),
								]
									.filter( Boolean )
									.join( ' · ' ) }
							</span>
						</span>
					</span>
				);
			},
		},
		{
			id: 'owner',
			header: __( 'Owner', 'editorialorbit' ),
			minWidth: 160,
			// Gives way first on narrow screens (filter by owner above, R307).
			hideBelow: 880,
			cell: ( { row } ) => (
				<PersonCell person={ row.original.campaign.owner } />
			),
		},
		{
			id: 'dates',
			header: __( 'Dates', 'editorialorbit' ),
			minWidth: 140,
			wrap: true,
			cell: ( { row } ) => {
				const { campaign } = row.original;
				const range = dateRange(
					campaign.start_date,
					campaign.end_date
				);
				if ( ! campaign.outside_parent_dates ) {
					return range;
				}
				const parentTitle = titles[ campaign.parent_id ] || '';
				return (
					<span className="eo-campaigns__dates">
						{ range }
						<Badge
							variant="result"
							tone="warn"
							size="sm"
							title={ outsideText( parentTitle ) }
						>
							{ __( 'Outside parent', 'editorialorbit' ) }
							<span className="screen-reader-text">
								{ `: ${ outsideText( parentTitle ) }` }
							</span>
						</Badge>
					</span>
				);
			},
		},
		{
			id: 'health',
			header: __( 'Health', 'editorialorbit' ),
			minWidth: 110,
			cell: ( { row } ) =>
				row.original.campaign.health ? (
					<HealthChip
						health={ row.original.campaign.health }
						manual={ row.original.campaign.health_manual }
						note={ row.original.campaign.health_note }
					/>
				) : (
					<span className="eo-campaign-muted">—</span>
				),
		},
		{
			id: 'progress',
			header: __( 'Progress', 'editorialorbit' ),
			minWidth: 168,
			cell: ( { row } ) => (
				<ProgressCell campaign={ row.original.campaign } />
			),
		},
		{
			id: 'actions',
			header: () => (
				<span className="screen-reader-text">
					{ __( 'Actions', 'editorialorbit' ) }
				</span>
			),
			minWidth: 48,
			cell: ( { row } ) => (
				<Menu
					placement="bottom-end"
					trigger={
						<IconButton
							size="sm"
							icon={ IconMore }
							label={ sprintf(
								/* translators: %s: campaign title. */
								__( 'Actions for %s', 'editorialorbit' ),
								row.original.campaign.title
							) }
						/>
					}
					items={ rowMenu( row.original.campaign ) }
				/>
			),
		},
	];

	const filtered = !! ( state.search || state.owner || state.health );
	const newButton = canManage ? (
		<Button
			variant="primary"
			icon={ IconPlus }
			onClick={ () => setDialog( { mode: 'new' } ) }
		>
			{ __( 'New campaign', 'editorialorbit' ) }
		</Button>
	) : undefined;

	let empty;
	if ( filtered ) {
		empty = (
			<EmptyState
				kind="filtered"
				message={ __(
					'No campaigns match these filters.',
					'editorialorbit'
				) }
				onClearFilters={ () => {
					setText( '' );
					update( { search: '', owner: '', health: '' } );
				} }
			/>
		);
	} else if ( state.status === 'completed' ) {
		empty = (
			<EmptyState
				message={ __(
					'No completed campaigns yet.',
					'editorialorbit'
				) }
			/>
		);
	} else {
		empty = (
			<EmptyState
				message={ __(
					'No campaigns yet. Group related tasks into a campaign.',
					'editorialorbit'
				) }
				action={
					canManage ? (
						<Button
							variant="secondary"
							icon={ IconPlus }
							onClick={ () => setDialog( { mode: 'new' } ) }
						>
							{ __( 'New campaign', 'editorialorbit' ) }
						</Button>
					) : undefined
				}
			/>
		);
	}

	const summary = () => {
		if ( state.status === 'completed' ) {
			return sprintf(
				/* translators: %d: number of campaigns. */
				_n(
					'%d completed campaign',
					'%d completed campaigns',
					counts.top,
					'editorialorbit'
				),
				counts.top
			);
		}
		const top =
			state.status === 'all'
				? sprintf(
						/* translators: %d: number of campaigns. */
						_n(
							'%d campaign',
							'%d campaigns',
							counts.top,
							'editorialorbit'
						),
						counts.top
				  )
				: sprintf(
						/* translators: %d: number of campaigns. */
						_n(
							'%d active campaign',
							'%d active campaigns',
							counts.top,
							'editorialorbit'
						),
						counts.top
				  );
		if ( ! state.tree || ! counts.sub ) {
			return top;
		}
		return `${ top } · ${ sprintf(
			/* translators: %d: number of sub-campaigns. */
			_n(
				'%d sub-campaign',
				'%d sub-campaigns',
				counts.sub,
				'editorialorbit'
			),
			counts.sub
		) }`;
	};

	return (
		<div className="eo-campaigns">
			<PageHeader
				title={ __( 'Campaigns', 'editorialorbit' ) }
				icon={ IconCampaign }
				description={ __(
					'Group related tasks, track progress and see what’s at risk.',
					'editorialorbit'
				) }
				primaryAction={ newButton }
			/>
			{ campaigns.length > 0 && (
				<StatGroup className="eo-campaigns__kpis">
					<Stat
						label={
							state.status === 'completed'
								? __( 'Completed', 'editorialorbit' )
								: __( 'Campaigns', 'editorialorbit' )
						}
						value={ healthCounts.all }
						icon={ IconCampaign }
						tint="lilac"
					/>
					<Stat
						label={ healthLabel( 'on_track' ) }
						value={ healthCounts.on_track }
						icon={ IconSuccess }
						tint="mint"
						href={ healthHref( 'on_track' ) }
					/>
					<Stat
						label={ healthLabel( 'at_risk' ) }
						value={ healthCounts.at_risk }
						icon={ IconWarning }
						tint="yellow"
						href={ healthHref( 'at_risk' ) }
					/>
					<Stat
						label={ healthLabel( 'off_track' ) }
						value={ healthCounts.off_track }
						icon={ IconWarning }
						tint="pink"
						href={ healthHref( 'off_track' ) }
					/>
				</StatGroup>
			) }
			<div
				className="eo-campaigns__toolbar"
				role="search"
				aria-label={ __( 'Filter campaigns', 'editorialorbit' ) }
			>
				<SegmentedControl
					label={ __( 'Campaign status', 'editorialorbit' ) }
					value={ state.status }
					onChange={ ( status ) => update( { status } ) }
					options={ [
						{
							value: 'active',
							label: __( 'Active', 'editorialorbit' ),
						},
						{
							value: 'completed',
							label: __( 'Completed', 'editorialorbit' ),
						},
						{
							value: 'all',
							label: __( 'All', 'editorialorbit' ),
						},
					] }
				/>
				<Select
					className="eo-campaigns__health"
					value={ state.health }
					onChange={ ( health ) => update( { health } ) }
					aria-label={ __( 'Health', 'editorialorbit' ) }
					options={ [
						{
							value: '',
							label: __( 'Any health', 'editorialorbit' ),
						},
						...HEALTH_VALUES.map( ( value ) => ( {
							value,
							label: healthLabel( value ),
						} ) ),
					] }
				/>
				<Select
					className="eo-campaigns__owner"
					value={ state.owner }
					onChange={ ( owner ) => update( { owner } ) }
					aria-label={ __( 'Owner', 'editorialorbit' ) }
					options={ [
						{
							value: '',
							label: __( 'Any owner', 'editorialorbit' ),
						},
						...owners,
					] }
				/>
				<span className="eo-campaigns__spring" />
				<Toggle
					label={ __( 'Show hierarchy', 'editorialorbit' ) }
					checked={ state.tree }
					onChange={ ( tree ) => update( { tree } ) }
				/>
				<Input
					variant="search"
					className="eo-campaigns__search"
					aria-label={ __( 'Search campaigns', 'editorialorbit' ) }
					placeholder={ __( 'Search campaigns', 'editorialorbit' ) }
					value={ text }
					onChange={ setText }
				/>
			</div>
			<DataTable
				className="eo-campaigns__table"
				caption={ __( 'Campaigns', 'editorialorbit' ) }
				columns={ columns }
				data={ rows }
				getRowId={ ( row ) => String( row.campaign.id ) }
				busy={ loading && ! rows.length }
				error={
					error ? (
						<Banner
							kind="error"
							actions={
								<Button variant="secondary" onClick={ reload }>
									{ __( 'Try again', 'editorialorbit' ) }
								</Button>
							}
						>
							{ error }
						</Banner>
					) : undefined
				}
				empty={ empty }
			/>
			{ rows.length > 0 && (
				<div className="eo-campaigns__footer">
					<span>{ summary() }</span>
					<ProgressLegend />
				</div>
			) }
			{ canManage && (
				<CampaignDialog
					open={ !! dialog }
					onOpenChange={ ( open ) => ! open && setDialog( null ) }
					api={ api }
					campaign={
						dialog?.mode === 'edit' ? dialog.campaign : undefined
					}
					defaults={ { parent_id: dialog?.parentId } }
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
					open={ !! moving }
					onOpenChange={ ( open ) => ! open && setMoving( null ) }
					api={ api }
					campaign={ moving || undefined }
					campaigns={ all }
					onMoved={ ( moved, parentTitle ) => {
						setMoving( null );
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
			{ canManage && (
				<DeleteCampaignDialog
					open={ !! deleting }
					onOpenChange={ ( open ) => ! open && setDeleting( null ) }
					api={ api }
					campaign={ deleting || undefined }
					campaigns={ all }
					onDeleted={ () => {
						setDeleting( null );
						reload();
						toast.show( {
							variant: 'success',
							message: __( 'Campaign deleted', 'editorialorbit' ),
						} );
					} }
				/>
			) }
		</div>
	);
}

export default CampaignsApp;

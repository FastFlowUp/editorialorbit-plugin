/**
 * Reports › Losing traffic (SCR-ANA-12, EO-ANA-024, EO-ANA-025): posts whose search clicks or
 * page views fell, biggest drop first, with "Create refresh task" and Dismiss. Filters:
 * status, campaign, label, site (connected sites) and author (M4-T42).
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';
import {
	Badge,
	Button,
	Dialog,
	EmptyState,
	FormField,
	RadioGroup,
	SegmentedControl,
	Select,
	Textarea,
	useToast,
} from '@editorialorbit/ui';
import { DataTable } from '@editorialorbit/ui/table';
import { errorMessage } from '../../common/api';
import { useAllCampaigns, usePeople } from '../../common/parts';
import {
	BeforeNow,
	ChangeArrow,
	ChartCard,
	LoadError,
	LoadingLayout,
	PostTitle,
	useReport,
} from '../parts';
import { downloadCsv, formatNumber, shortDay, toCsv } from '../model';

/**
 * The Label and Site choices of the filter row (M4-T42, SCR-ANA-12 "[All labels ▾] [All
 * sites ▾]"): every label of every label type, grouped by type, by term ID (`wp/v2`), and the
 * connected sites (none while the Sites module is off, so the Site filter hides).
 *
 * @param {Function} api REST client.
 * @return {{labels: Array, sites: Array}} Select options without the "All" entry.
 */
export function useDecayChoices( api ) {
	const [ choices, setChoices ] = useState( { labels: [], sites: [] } );
	useEffect( () => {
		let live = true;
		const safe = ( promise ) => promise.catch( () => [] );
		( async () => {
			const [ types, sites ] = await Promise.all( [
				safe( api( '/label-types' ) ),
				safe( api( '/sites' ) ),
			] );
			const groups = await Promise.all(
				( Array.isArray( types ) ? types : [] ).map( async ( type ) => {
					if ( ! type?.rest_base ) {
						return [];
					}
					const terms = await safe(
						apiFetch( {
							path: `/wp/v2/${ type.rest_base }?per_page=100&_fields=id,name`,
						} )
					);
					return ( Array.isArray( terms ) ? terms : [] ).map(
						( term ) => ( {
							value: String( term.id ),
							label: term.name,
							group: type.name,
						} )
					);
				} )
			);
			if ( live ) {
				setChoices( {
					labels: groups.flat(),
					sites: ( Array.isArray( sites ) ? sites : [] )
						.filter( ( site ) => site && site.id )
						.map( ( site ) => ( {
							value: String( site.id ),
							label: site.name || site.host || site.url || '',
						} ) ),
				} );
			}
		} )();
		return () => {
			live = false;
		};
	}, [ api ] );
	return choices;
}

/**
 * @param {Object}   props
 * @param {Function} props.api  REST client.
 * @param {Object}   props.boot Boot data.
 */
export default function LosingTrafficTab( { api, boot } ) {
	const toast = useToast();
	const [ status, setStatus ] = useState( 'open' );
	const [ campaign, setCampaign ] = useState( '' );
	const [ author, setAuthor ] = useState( '' );
	const [ label, setLabel ] = useState( '' );
	const [ site, setSite ] = useState( '' );
	const campaigns = useAllCampaigns( api );
	const choices = useDecayChoices( api );
	const people = usePeople( api );
	const { data, error, loading, reload } = useReport(
		api,
		'/analytics/decay',
		null,
		{
			status,
			per_page: 100,
			campaign: campaign || undefined,
			label: label || undefined,
			site: site || undefined,
			author: author || undefined,
		}
	);
	const [ dismissing, setDismissing ] = useState( null );
	const [ dismissFor, setDismissFor ] = useState( '90_days' );
	const [ reason, setReason ] = useState( '' );
	const [ busy, setBusy ] = useState( 0 );

	const refresh = async ( row ) => {
		setBusy( row.id );
		try {
			const result = await api(
				`/analytics/decay/${ row.id }/refresh-task`,
				{ method: 'POST' }
			);
			toast.show( {
				variant: 'success',
				message: sprintf(
					/* translators: %s: task reference. */ __(
						'Refresh task %s created',
						'editorialorbit'
					),
					result.task?.ref || ''
				),
				action: {
					label: __( 'Open task', 'editorialorbit' ),
					onClick: () =>
						window.location.assign(
							`${ boot.adminUrl }admin.php?page=eorb-task&id=${ result.task.id }`
						),
				},
			} );
			reload();
		} catch ( failed ) {
			toast.show( { variant: 'error', message: errorMessage( failed ) } );
		}
		setBusy( 0 );
	};

	const act = async ( row, path, body = {} ) => {
		try {
			await api( `/analytics/decay/${ row.id }/${ path }`, {
				method: 'POST',
				data: body,
			} );
			toast.show( {
				variant: 'success',
				message:
					path === 'dismiss'
						? __( 'Dismissed', 'editorialorbit' )
						: __( 'Back on the list', 'editorialorbit' ),
			} );
			reload();
		} catch ( failed ) {
			toast.show( { variant: 'error', message: errorMessage( failed ) } );
		}
	};

	const columns = useMemo(
		() => [
			{
				id: 'title',
				header: __( 'Post', 'editorialorbit' ),
				minWidth: 220,
				wrap: true,
				cell: ( { row } ) => (
					<span className="eo-reports__post-cell">
						<PostTitle
							row={ row.original }
							adminUrl={ boot.adminUrl }
						/>
						<span className="eo-reports__muted">
							{ sprintf(
								/* translators: 1: publish date, 2: last-updated date. */
								__(
									'Published %1$s · updated %2$s',
									'editorialorbit'
								),
								shortDay( row.original.published_at ),
								shortDay( row.original.modified_at )
							) }
						</span>
						{ row.original.seasonal && (
							<Badge>
								{ __( 'Seasonal', 'editorialorbit' ) }
							</Badge>
						) }
					</span>
				),
			},
			{
				id: 'clicks',
				header: __( 'Search clicks', 'editorialorbit' ),
				align: 'end',
				cell: ( { row } ) => (
					<span className="eo-reports__num">
						<BeforeNow
							before={ formatNumber(
								row.original.clicks_before
							) }
							now={ formatNumber( row.original.clicks_now ) }
						/>
						{ row.original.flagged_on === 'clicks' && (
							<span className="eo-reports__change eo-reports__change--down">
								<ChangeArrow direction="down" />
								{ formatNumber(
									Math.abs( row.original.change_pct )
								) }
								%
							</span>
						) }
					</span>
				),
			},
			{
				id: 'views',
				header: __( 'Page views', 'editorialorbit' ),
				align: 'end',
				hideBelow: 700,
				cell: ( { row } ) => (
					<span className="eo-reports__num">
						<BeforeNow
							before={ formatNumber( row.original.views_before ) }
							now={ formatNumber( row.original.views_now ) }
						/>
						{ row.original.flagged_on === 'views' && (
							<span className="eo-reports__change eo-reports__change--down">
								<ChangeArrow direction="down" />
								{ formatNumber(
									Math.abs( row.original.change_pct )
								) }
								%
							</span>
						) }
					</span>
				),
			},
			{
				id: 'position',
				header: __( 'Average position', 'editorialorbit' ),
				align: 'end',
				hideBelow: 800,
				cell: ( { row } ) =>
					row.original.position_before === null ? (
						'—'
					) : (
						<BeforeNow
							before={ formatNumber(
								row.original.position_before,
								{ decimals: 1 }
							) }
							now={ formatNumber( row.original.position_now, {
								decimals: 1,
							} ) }
						/>
					),
			},
			{
				id: 'queries',
				header: __( 'Queries that lost most', 'editorialorbit' ),
				minWidth: 180,
				wrap: true,
				hideBelow: 960,
				cell: ( { row } ) =>
					( row.original.queries || [] )
						.slice( 0, 3 )
						.map( ( query ) => (
							<span key={ query.q } className="eo-reports__query">
								{ query.q }{ ' ' }
								<span className="eo-reports__muted">
									<BeforeNow
										before={ query.clicks_before }
										now={ query.clicks_now }
									/>
								</span>
							</span>
						) ),
			},
			{
				id: 'actions',
				header: (
					<span className="eo-visually-hidden">
						{ __( 'Actions', 'editorialorbit' ) }
					</span>
				),
				align: 'end',
				cell: ( { row } ) => {
					const item = row.original;
					if ( item.refresh_task ) {
						return (
							<a
								href={ item.refresh_task.url }
								className="eo-reports__link"
							>
								{ sprintf(
									/* translators: %s: task reference. */ __(
										'Refresh planned · %s',
										'editorialorbit'
									),
									item.refresh_task.ref
								) }
							</a>
						);
					}
					if ( ! data?.can_act ) {
						return null;
					}
					if ( item.status === 'dismissed' ) {
						return (
							<Button
								size="sm"
								variant="ghost"
								onClick={ () => act( item, 'undismiss' ) }
							>
								{ __( 'Undo', 'editorialorbit' ) }
							</Button>
						);
					}
					return (
						<span className="eo-reports__actions">
							<Button
								size="sm"
								variant="secondary"
								loading={ busy === item.id }
								onClick={ () => refresh( item ) }
							>
								{ __(
									'Create refresh task',
									'editorialorbit'
								) }
							</Button>
							<Button
								size="sm"
								variant="ghost"
								onClick={ () => setDismissing( item ) }
							>
								{ __( 'Dismiss', 'editorialorbit' ) }
							</Button>
						</span>
					);
				},
			},
		],
		// eslint-disable-next-line react-hooks/exhaustive-deps -- handlers read current state.
		[ boot.adminUrl, data, busy ]
	);

	const exportCsv = () => {
		const rows = [
			[
				__( 'Post', 'editorialorbit' ),
				__( 'Address', 'editorialorbit' ),
				__( 'Search clicks before', 'editorialorbit' ),
				__( 'Search clicks now', 'editorialorbit' ),
				__( 'Page views before', 'editorialorbit' ),
				__( 'Page views now', 'editorialorbit' ),
				__( 'Change %', 'editorialorbit' ),
				__( 'Position before', 'editorialorbit' ),
				__( 'Position now', 'editorialorbit' ),
				__( 'Seasonal', 'editorialorbit' ),
				__( 'Queries that lost most', 'editorialorbit' ),
			],
			...( data?.rows || [] ).map( ( row ) => [
				row.title,
				row.url,
				row.clicks_before,
				row.clicks_now,
				row.views_before,
				row.views_now,
				row.change_pct,
				row.position_before,
				row.position_now,
				row.seasonal ? __( 'Yes', 'editorialorbit' ) : '',
				( row.queries || [] ).map( ( q ) => q.q ).join( '; ' ),
			] ),
		];
		downloadCsv( `losing-traffic-${ status }.csv`, toCsv( rows ) );
	};

	if ( error ) {
		return <LoadError error={ error } retry={ reload } />;
	}

	const counts = data?.counts || {};
	return (
		<div className="eo-reports__tab">
			<div className="eo-reports__range">
				<SegmentedControl
					size="sm"
					label={ __( 'Show', 'editorialorbit' ) }
					value={ status }
					onChange={ setStatus }
					options={ [
						{
							value: 'open',
							label: sprintf(
								/* translators: %d: count. */ __(
									'Losing traffic · %d',
									'editorialorbit'
								),
								counts.open || 0
							),
						},
						{
							value: 'seasonal',
							label: __( 'Seasonal', 'editorialorbit' ),
						},
						{
							value: 'refresh_planned',
							label: __( 'Refresh planned', 'editorialorbit' ),
						},
						{
							value: 'dismissed',
							label: __( 'Dismissed', 'editorialorbit' ),
						},
						{
							value: 'recovered',
							label: __( 'Recovered', 'editorialorbit' ),
						},
					] }
				/>
				{ data?.window && (
					<span className="eo-reports__muted">
						{ sprintf(
							/* translators: 1: start of the latest window, 2: its end, 3: start of the window before, 4: its end. */
							__(
								'Compares %1$s – %2$s with %3$s – %4$s',
								'editorialorbit'
							),
							shortDay( data.window.now[ 0 ] ),
							shortDay( data.window.now[ 1 ] ),
							shortDay( data.window.before[ 0 ] ),
							shortDay( data.window.before[ 1 ] )
						) }
					</span>
				) }
				<Select
					variant="compact"
					size="sm"
					inlineLabel={ __( 'Campaign', 'editorialorbit' ) }
					value={ campaign }
					onChange={ setCampaign }
					options={ [
						{ value: '', label: __( 'Any', 'editorialorbit' ) },
						...campaigns.map( ( item ) => ( {
							value: String( item.id ),
							label: item.title,
						} ) ),
					] }
				/>
				{ choices.labels.length > 0 && (
					<Select
						variant="compact"
						size="sm"
						inlineLabel={ __( 'Label', 'editorialorbit' ) }
						value={ label }
						onChange={ setLabel }
						options={ [
							{ value: '', label: __( 'Any', 'editorialorbit' ) },
							...choices.labels,
						] }
					/>
				) }
				{ choices.sites.length > 0 && (
					<Select
						variant="compact"
						size="sm"
						inlineLabel={ __( 'Site', 'editorialorbit' ) }
						value={ site }
						onChange={ setSite }
						options={ [
							{
								value: '',
								label: __( 'All sites', 'editorialorbit' ),
							},
							...choices.sites,
						] }
					/>
				) }
				<Select
					variant="compact"
					size="sm"
					inlineLabel={ __( 'Author', 'editorialorbit' ) }
					value={ author }
					onChange={ setAuthor }
					options={ [
						{ value: '', label: __( 'Anyone', 'editorialorbit' ) },
						...people.map( ( person ) => ( {
							value: String( person.id ),
							label: person.name,
						} ) ),
					] }
				/>
				<Button
					size="sm"
					variant="secondary"
					onClick={ exportCsv }
					disabled={ ! data?.rows?.length }
				>
					{ __( 'Export CSV', 'editorialorbit' ) }
				</Button>
			</div>
			{ loading && <LoadingLayout /> }
			{ data && data.total === 0 && status === 'open' && (
				<EmptyState
					size="page"
					illustration="empty-state"
					title={ __(
						'Nothing is losing traffic right now',
						'editorialorbit'
					) }
					message={ __( 'We check every Monday.', 'editorialorbit' ) }
				/>
			) }
			{ data && ( data.total > 0 || status !== 'open' ) && (
				<ChartCard title={ __( 'Posts', 'editorialorbit' ) }>
					<DataTable
						caption={ __(
							'Posts losing traffic, biggest drop first',
							'editorialorbit'
						) }
						columns={ columns }
						data={ data.rows }
						getRowId={ ( row ) => String( row.id ) }
						empty={ __( 'No posts here.', 'editorialorbit' ) }
					/>
				</ChartCard>
			) }
			{ dismissing && (
				<Dialog
					open
					onOpenChange={ ( open ) => ! open && setDismissing( null ) }
					title={ __( 'Dismiss this post?', 'editorialorbit' ) }
					description={ dismissing.title }
					size="sm"
					primaryAction={ {
						label: __( 'Dismiss', 'editorialorbit' ),
						onAction: async () => {
							await act( dismissing, 'dismiss', {
								for: dismissFor,
								reason,
							} );
							setDismissing( null );
							setReason( '' );
						},
					} }
				>
					<RadioGroup
						label={ __( 'For how long', 'editorialorbit' ) }
						value={ dismissFor }
						onChange={ setDismissFor }
						options={ [
							{
								value: '90_days',
								label: __( 'For 90 days', 'editorialorbit' ),
							},
							{
								value: 'good',
								label: __( 'For good', 'editorialorbit' ),
							},
						] }
					/>
					<FormField
						label={ __( 'Why', 'editorialorbit' ) }
						optional
						counter={ { value: reason.length, max: 500 } }
					>
						<Textarea
							value={ reason }
							maxLength={ 500 }
							onChange={ ( value ) => setReason( value ) }
						/>
					</FormField>
				</Dialog>
			) }
		</div>
	);
}

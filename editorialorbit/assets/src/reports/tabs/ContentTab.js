/**
 * Reports › Content (SCR-ANA-03, EO-ANA-008): performance grouped by post, campaign, label,
 * author or workflow, sortable, with change against the comparison period and CSV export.
 */
import { useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Select, useToast } from '@editorialorbit/ui';
import { LineChart, Sparkline } from '@editorialorbit/ui/chart';
import { DataTable } from '@editorialorbit/ui/table';
import {
	ChangeCell,
	ChartCard,
	KpiStrip,
	LoadError,
	LoadingLayout,
	PostTitle,
	RangeBar,
	metricLabels,
	useReport,
} from '../parts';
import { changeText, formatMetric, stateQuery, trendData } from '../model';
import { runExport } from '../exports';

const NUMBERS = [
	'pageviews',
	'users',
	'pageviews_per_user',
	'avg_engagement_seconds',
	'engagement_rate',
	'key_events',
	'clicks',
	'impressions',
	'ctr',
	'position',
];
const SORTABLE = {
	pageviews: 'pageviews',
	users: 'users',
	avg_engagement_seconds: 'avg_engagement',
	key_events: 'key_events',
	clicks: 'clicks',
	impressions: 'impressions',
	ctr: 'ctr',
	position: 'position',
};

/**
 * @param {Object}   props
 * @param {Function} props.api      REST client.
 * @param {Object}   props.boot     Boot data.
 * @param {Object}   props.state    Shared state.
 * @param {Function} props.setState Change it.
 */
export default function ContentTab( { api, boot, state, setState } ) {
	const toast = useToast();
	const [ groupBy, setGroupBy ] = useState( 'post' );
	const [ sorting, setSorting ] = useState( [
		{ id: 'pageviews', desc: true },
	] );
	const [ page, setPage ] = useState( 1 );
	const sort = sorting[ 0 ] || { id: 'pageviews', desc: true };
	const options = {
		group_by: groupBy,
		orderby: SORTABLE[ sort.id ] || 'pageviews',
		order: sort.desc ? 'desc' : 'asc',
		page,
		per_page: 25,
	};
	const { data, error, loading, reload } = useReport(
		api,
		'/reports/content',
		state,
		options
	);
	const labels = metricLabels();
	labels.users = __( 'Visitors (sum of daily)', 'editorialorbit' );

	const columns = useMemo(
		() => [
			{
				id: 'group',
				header: {
					post: __( 'Post', 'editorialorbit' ),
					campaign: __( 'Campaign', 'editorialorbit' ),
					label: __( 'Label', 'editorialorbit' ),
					author: __( 'Author', 'editorialorbit' ),
					workflow: __( 'Workflow', 'editorialorbit' ),
				}[ groupBy ],
				minWidth: 240,
				wrap: true,
				enableSorting: false,
				cell: ( { row } ) =>
					groupBy === 'post' ? (
						<span className="eo-reports__post-cell">
							<PostTitle
								row={ {
									...row.original.post,
									post_id: row.original.group_id,
								} }
								adminUrl={ boot.adminUrl }
							/>
							<Sparkline
								values={ ( row.original.trend || [] ).map(
									( point ) => point.pageviews
								) }
								label={ sprintf(
									/* translators: %s: post title. */ __(
										'Daily page views of %s',
										'editorialorbit'
									),
									row.original.group_label
								) }
								width={ 80 }
								height={ 20 }
							/>
						</span>
					) : (
						row.original.group_label
					),
			},
			...NUMBERS.map( ( key ) => ( {
				id: key,
				header: labels[ key ] || key,
				align: 'end',
				enableSorting: !! SORTABLE[ key ],
				hideBelow: [
					'pageviews_per_user',
					'impressions',
					'ctr',
					'engagement_rate',
				].includes( key )
					? 900
					: undefined,
				accessorFn: ( row ) => row[ key ],
				cell: ( { row } ) => (
					<span className="eo-reports__num">
						{ formatMetric( key, row.original[ key ] ) }
						{ row.original.change &&
							[ 'pageviews', 'clicks' ].includes( key ) && (
								<ChangeCell
									change={ changeText(
										row.original.change[ key ],
										state.change,
										key === 'position'
									) }
								/>
							) }
					</span>
				),
			} ) ),
		],
		// eslint-disable-next-line react-hooks/exhaustive-deps -- labels are static.
		[ groupBy, boot.adminUrl, state.change ]
	);

	if ( error ) {
		return <LoadError error={ error } retry={ reload } />;
	}

	const pages = data ? Math.max( 1, Math.ceil( data.total / 25 ) ) : 1;

	return (
		<div className="eo-reports__tab">
			<RangeBar
				api={ api }
				state={ state }
				onChange={ setState }
				range={ data?.range }
			/>
			{ loading ? (
				<LoadingLayout />
			) : (
				<>
					<KpiStrip
						keys={ [
							'pageviews',
							'users',
							'avg_engagement_seconds',
							'engagement_rate',
							'key_events',
							'clicks',
						] }
						kpis={ data.totals }
						mode={ state.change }
					/>
					<ChartCard
						chart
						title={ __(
							'Page views and search clicks',
							'editorialorbit'
						) }
					>
						<LineChart
							title={ __( 'Page views', 'editorialorbit' ) }
							data={ trendData( data.trend, 'pageviews' ).map(
								( point, i ) => ( {
									x: point.x,
									pageviews: point.current,
									clicks: data.trend[ i ].clicks,
								} )
							) }
							series={ [
								{
									id: 'pageviews',
									label: __( 'Page views', 'editorialorbit' ),
								},
								{
									id: 'clicks',
									label: __(
										'Search clicks',
										'editorialorbit'
									),
								},
							] }
							height="md"
							empty={ __(
								'No page views in this period.',
								'editorialorbit'
							) }
						/>
					</ChartCard>
					<ChartCard
						title={ __( 'Content performance', 'editorialorbit' ) }
						actions={
							<span className="eo-reports__actions">
								<Select
									variant="compact"
									size="sm"
									inlineLabel={ __(
										'Group by',
										'editorialorbit'
									) }
									value={ groupBy }
									onChange={ ( value ) => {
										setGroupBy( value );
										setPage( 1 );
									} }
									options={ [
										{
											value: 'post',
											label: __(
												'Post',
												'editorialorbit'
											),
										},
										{
											value: 'campaign',
											label: __(
												'Campaign',
												'editorialorbit'
											),
										},
										{
											value: 'label',
											label: __(
												'Label',
												'editorialorbit'
											),
										},
										{
											value: 'author',
											label: __(
												'Author',
												'editorialorbit'
											),
										},
										{
											value: 'workflow',
											label: __(
												'Workflow',
												'editorialorbit'
											),
										},
									] }
								/>
								<Button
									size="sm"
									variant="secondary"
									onClick={ () =>
										runExport(
											api,
											'/reports/content/export',
											{
												...stateQuery( state ),
												group_by: groupBy,
												orderby: options.orderby,
												order: options.order,
											},
											toast
										)
									}
								>
									{ __( 'Export CSV', 'editorialorbit' ) }
								</Button>
							</span>
						}
					>
						<DataTable
							caption={ __(
								'Content performance',
								'editorialorbit'
							) }
							columns={ columns }
							data={ data.rows || [] }
							getRowId={ ( row ) => String( row.group_id ) }
							sorting={ sorting }
							onSortingChange={ ( next ) => {
								setSorting( next );
								setPage( 1 );
							} }
							empty={ __(
								'No analytics yet. Connect Google in Settings › Analytics connection.',
								'editorialorbit'
							) }
						/>
						{ pages > 1 && (
							<div className="eo-reports__pager">
								<Button
									size="sm"
									variant="ghost"
									disabled={ page <= 1 }
									onClick={ () => setPage( page - 1 ) }
								>
									{ __( 'Previous', 'editorialorbit' ) }
								</Button>
								<span>
									{ sprintf(
										/* translators: 1: page, 2: pages. */ __(
											'Page %1$d of %2$d',
											'editorialorbit'
										),
										page,
										pages
									) }
								</span>
								<Button
									size="sm"
									variant="ghost"
									disabled={ page >= pages }
									onClick={ () => setPage( page + 1 ) }
								>
									{ __( 'Next', 'editorialorbit' ) }
								</Button>
							</div>
						) }
						{ data.unmatched && data.unmatched.pageviews > 0 && (
							<p className="eo-reports__note">
								{ sprintf(
									/* translators: %s: page views. */
									__(
										'%s page views were on pages that aren’t posts (home, archives, search).',
										'editorialorbit'
									),
									formatMetric(
										'pageviews',
										data.unmatched.pageviews
									)
								) }
							</p>
						) }
					</ChartCard>
				</>
			) }
		</div>
	);
}

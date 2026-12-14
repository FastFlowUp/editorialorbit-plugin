/**
 * Post analytics (SCR-ANA-04, EO-ANA-012, EO-ANA-026): one post over time, how readers found
 * it, how far they read, goals, search queries, per-site figures and AI assistant visits.
 */
import { useMemo } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Card, EmptyState } from '@editorialorbit/ui';
import { BarChart, LineChart } from '@editorialorbit/ui/chart';
import { DataTable } from '@editorialorbit/ui/table';
import {
	ChartCard,
	KpiStrip,
	LoadError,
	LoadingLayout,
	RangeBar,
	metricLabels,
	useReport,
} from '../parts';
import { formatMetric, formatNumber, formatPercent, trendData } from '../model';

/**
 * @param {Object}   props
 * @param {Function} props.api      REST client.
 * @param {Object}   props.state    Shared state.
 * @param {Function} props.setState Change it.
 */
export default function PostView( { api, state, setState } ) {
	const postId = Number(
		new URLSearchParams( window.location.search ).get( 'post_id' ) || 0
	);
	const { data, error, loading, reload } = useReport(
		api,
		postId ? `/reports/posts/${ postId }` : '',
		state
	);
	const labels = metricLabels();
	const queryColumns = useMemo(
		() => [
			{
				id: 'query',
				header: __( 'Query', 'editorialorbit' ),
				minWidth: 180,
				wrap: true,
				accessorFn: ( row ) => row.query,
			},
			...[ 'clicks', 'impressions', 'ctr', 'position' ].map(
				( key ) => ( {
					id: key,
					header: labels[ key ],
					align: 'end',
					accessorFn: ( row ) => row[ key ],
					cell: ( { getValue } ) => formatMetric( key, getValue() ),
				} )
			),
		],
		// eslint-disable-next-line react-hooks/exhaustive-deps -- labels are static.
		[]
	);

	if ( ! postId ) {
		return (
			<EmptyState
				size="page"
				illustration="no-results"
				title={ __( 'Choose a post', 'editorialorbit' ) }
				message={ __(
					'Open a post from Content or from its task page.',
					'editorialorbit'
				) }
			/>
		);
	}
	if ( error ) {
		return <LoadError error={ error } retry={ reload } />;
	}

	return (
		<div className="eo-reports__tab">
			{ data && (
				<div className="eo-reports__post-head">
					<h2 className="eo-reports__post-heading">
						{ data.post.title }
					</h2>
					{ data.post.url && (
						<a href={ data.post.url } className="eo-reports__link">
							{ __( 'View post', 'editorialorbit' ) }
						</a>
					) }
					{ data.post.task && (
						<a
							href={ `admin.php?page=eorb-task&id=${ data.post.task.id }` }
							className="eo-reports__link"
						>
							{ data.post.task.ref }
						</a>
					) }
				</div>
			) }
			<RangeBar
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
							'attention_seconds',
							'engagement_rate',
							'key_events',
							'clicks',
						] }
						kpis={ data.kpis }
						compare={ data.compare }
						mode={ state.change }
					/>
					<ChartCard
						chart
						title={ __( 'Page views', 'editorialorbit' ) }
					>
						<LineChart
							title={ __( 'Page views', 'editorialorbit' ) }
							data={ trendData( data.trend, 'pageviews' ) }
							series={ [
								{
									id: 'current',
									label: __(
										'This period',
										'editorialorbit'
									),
								},
								...( data.compare
									? [
											{
												id: 'previous',
												label: __(
													'Previous period',
													'editorialorbit'
												),
												kind: 'comparison',
											},
									  ]
									: [] ),
							] }
							height="md"
							empty={ __(
								'No page views in this period.',
								'editorialorbit'
							) }
						/>
					</ChartCard>
					<div className="eo-reports__grid">
						<ChartCard
							chart
							title={ __(
								'How readers found it',
								'editorialorbit'
							) }
						>
							<BarChart
								title={ __(
									'Visits by channel',
									'editorialorbit'
								) }
								horizontal
								xLabel={ __( 'Channel', 'editorialorbit' ) }
								data={ data.channels.map( ( row ) => ( {
									x: row.label,
									visits: row.visits,
								} ) ) }
								series={ [
									{
										id: 'visits',
										label: __( 'Visits', 'editorialorbit' ),
									},
								] }
								empty={ __(
									'No channel data in this period.',
									'editorialorbit'
								) }
							/>
						</ChartCard>
						<Card
							className="eo-reports__card"
							title={ __( 'Readers', 'editorialorbit' ) }
							headingLevel={ 2 }
						>
							<dl className="eo-reports__facts">
								<div>
									<dt>
										{ __(
											'New visitors',
											'editorialorbit'
										) }
									</dt>
									<dd>
										{ formatNumber(
											data.new_vs_returning.new
										) }{ ' ' }
										·{ ' ' }
										{ formatPercent(
											data.new_vs_returning.share
										) }
									</dd>
								</div>
								<div>
									<dt>
										{ __(
											'Returning visitors',
											'editorialorbit'
										) }
									</dt>
									<dd>
										{ formatNumber(
											data.new_vs_returning.returning
										) }
									</dd>
								</div>
								<div>
									<dt>
										{ __(
											'Read to the end',
											'editorialorbit'
										) }
									</dt>
									<dd>
										{ data.scroll_90_rate === null
											? __(
													'Scroll depth not tracked',
													'editorialorbit'
											  )
											: sprintf(
													/* translators: %s: percentage. */ __(
														'%s reached 90%%',
														'editorialorbit'
													),
													formatPercent(
														data.scroll_90_rate
													)
											  ) }
									</dd>
								</div>
							</dl>
						</Card>
						<Card
							className="eo-reports__card"
							title={ __( 'Goals', 'editorialorbit' ) }
							headingLevel={ 2 }
						>
							{ data.events.length ? (
								<dl className="eo-reports__facts">
									{ data.events.map( ( event ) => (
										<div key={ event.event_name }>
											<dt>{ event.label }</dt>
											<dd>
												{ formatNumber(
													event.key_events
												) }
											</dd>
										</div>
									) ) }
								</dl>
							) : (
								<p className="eo-reports__muted">
									{ __(
										'No goals in this period.',
										'editorialorbit'
									) }
								</p>
							) }
						</Card>
						<Card
							className="eo-reports__card"
							title={ __(
								'From AI assistants',
								'editorialorbit'
							) }
							headingLevel={ 2 }
						>
							{ data.ai_assistants.visits > 0 ? (
								<dl className="eo-reports__facts">
									{ data.ai_assistants.assistants.map(
										( item ) => (
											<div key={ item.key }>
												<dt>{ item.label }</dt>
												<dd>
													{ formatNumber(
														item.visits
													) }
												</dd>
											</div>
										)
									) }
								</dl>
							) : (
								<p className="eo-reports__muted">
									{ __(
										'No visits from AI assistants in this period.',
										'editorialorbit'
									) }
								</p>
							) }
						</Card>
					</div>
					<ChartCard
						title={ __( 'Search queries', 'editorialorbit' ) }
					>
						<DataTable
							caption={ __(
								'Top Search Console queries for this post',
								'editorialorbit'
							) }
							columns={ queryColumns }
							data={ data.queries }
							getRowId={ ( row ) => row.query }
							empty={ __(
								'No search queries in this period.',
								'editorialorbit'
							) }
						/>
					</ChartCard>
					{ data.by_site.length > 1 && (
						<ChartCard title={ __( 'By site', 'editorialorbit' ) }>
							<DataTable
								caption={ __(
									'Figures per site address',
									'editorialorbit'
								) }
								data={ data.by_site }
								getRowId={ ( row ) => row.host }
								columns={ [
									{
										id: 'url',
										header: __(
											'Address',
											'editorialorbit'
										),
										minWidth: 220,
										wrap: true,
										accessorFn: ( row ) => row.url,
									},
									{
										id: 'pageviews',
										header: labels.pageviews,
										align: 'end',
										accessorFn: ( row ) => row.pageviews,
										cell: ( { getValue } ) =>
											formatNumber( getValue() ),
									},
									{
										id: 'clicks',
										header: labels.clicks,
										align: 'end',
										accessorFn: ( row ) => row.clicks,
										cell: ( { getValue } ) =>
											formatNumber( getValue() ),
									},
								] }
							/>
						</ChartCard>
					) }
				</>
			) }
		</div>
	);
}

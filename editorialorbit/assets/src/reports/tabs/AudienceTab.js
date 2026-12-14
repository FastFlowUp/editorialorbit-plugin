/**
 * Reports › Audience (SCR-ANA-10, EO-ANA-020): new vs returning visitors, engagement rate and
 * time on page over time, and the article table.
 */
import { useMemo, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { SegmentedControl } from '@editorialorbit/ui';
import { BarChart, LineChart } from '@editorialorbit/ui/chart';
import { DataTable } from '@editorialorbit/ui/table';
import {
	ChartCard,
	KpiStrip,
	LoadError,
	LoadingLayout,
	PostTitle,
	RangeBar,
	metricLabels,
	useReport,
} from '../parts';
import { formatMetric, formatPercent } from '../model';

const ARTICLE = [
	'pageviews',
	'users',
	'pageviews_per_user',
	'attention_seconds',
	'engagement_rate',
	'key_events',
];

/**
 * @param {Object}   props
 * @param {Function} props.api      REST client.
 * @param {Object}   props.boot     Boot data.
 * @param {Object}   props.state    Shared state.
 * @param {Function} props.setState Change it.
 */
export default function AudienceTab( { api, boot, state, setState } ) {
	const [ interval, setInterval ] = useState( 'week' );
	const { data, error, loading, reload } = useReport(
		api,
		'/reports/audience',
		state,
		{ interval }
	);
	const labels = metricLabels();

	const columns = useMemo(
		() => [
			{
				id: 'title',
				header: __( 'Article', 'editorialorbit' ),
				minWidth: 240,
				wrap: true,
				cell: ( { row } ) => (
					<PostTitle
						row={ row.original }
						adminUrl={ boot.adminUrl }
					/>
				),
			},
			...ARTICLE.map( ( key ) => ( {
				id: key,
				header: labels[ key ],
				align: 'end',
				accessorFn: ( row ) => row[ key ],
				cell: ( { getValue } ) => formatMetric( key, getValue() ),
			} ) ),
		],
		// eslint-disable-next-line react-hooks/exhaustive-deps -- labels are static.
		[ boot.adminUrl ]
	);

	if ( error ) {
		return <LoadError error={ error } retry={ reload } />;
	}

	const nvr = data?.new_vs_returning;
	const total = nvr ? nvr.new + nvr.returning : 0;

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
							'users',
							'engagement_rate',
							'attention_seconds',
							'pageviews_per_user',
							'engaged_sessions',
						] }
						kpis={ data.kpis }
						mode={ state.change }
					/>
					<div className="eo-reports__grid">
						<ChartCard
							chart
							title={ __(
								'New and returning visitors',
								'editorialorbit'
							) }
						>
							<BarChart
								title={ __(
									'New and returning visitors',
									'editorialorbit'
								) }
								horizontal
								stacked
								xLabel={ __( 'Visitors', 'editorialorbit' ) }
								data={
									total > 0
										? [
												{
													x: __(
														'Visitors',
														'editorialorbit'
													),
													new: nvr.new,
													returning: nvr.returning,
												},
										  ]
										: []
								}
								series={ [
									{
										id: 'new',
										label: __(
											'New visitors',
											'editorialorbit'
										),
									},
									{
										id: 'returning',
										label: __(
											'Returning visitors',
											'editorialorbit'
										),
									},
								] }
								height="sm"
								summary={
									total > 0
										? `${ formatPercent(
												nvr.share
										  ) } ${ __(
												'new visitors',
												'editorialorbit'
										  ) }`
										: undefined
								}
								empty={ __(
									'No visitor data in this period.',
									'editorialorbit'
								) }
							/>
							{ total > 0 && (
								<dl className="eo-reports__legend-values">
									<div>
										<dt>
											{ __( 'New', 'editorialorbit' ) }
										</dt>
										<dd>
											{ formatMetric( 'users', nvr.new ) }{ ' ' }
											· { formatPercent( nvr.share ) }
										</dd>
									</div>
									<div>
										<dt>
											{ __(
												'Returning',
												'editorialorbit'
											) }
										</dt>
										<dd>
											{ formatMetric(
												'users',
												nvr.returning
											) }{ ' ' }
											·{ ' ' }
											{ formatPercent(
												1 - ( nvr.share || 0 )
											) }
										</dd>
									</div>
								</dl>
							) }
						</ChartCard>
						<ChartCard
							chart
							title={ __(
								'Engagement over time',
								'editorialorbit'
							) }
							actions={
								<SegmentedControl
									size="sm"
									label={ __( 'Show by', 'editorialorbit' ) }
									value={ interval }
									onChange={ setInterval }
									options={ [
										{
											value: 'day',
											label: __(
												'Day',
												'editorialorbit'
											),
										},
										{
											value: 'week',
											label: __(
												'Week',
												'editorialorbit'
											),
										},
										{
											value: 'month',
											label: __(
												'Month',
												'editorialorbit'
											),
										},
									] }
								/>
							}
						>
							<LineChart
								title={ __( 'Time on page', 'editorialorbit' ) }
								data={ ( data.series || [] ).map(
									( point ) => ( {
										x: point.date,
										attention: point.attention_seconds,
									} )
								) }
								series={ [
									{
										id: 'attention',
										label: __(
											'Time on page (seconds)',
											'editorialorbit'
										),
									},
								] }
								height="md"
								empty={ __(
									'No visits in this period.',
									'editorialorbit'
								) }
							/>
							<LineChart
								title={ __(
									'Engagement rate',
									'editorialorbit'
								) }
								data={ ( data.series || [] ).map(
									( point ) => ( {
										x: point.date,
										rate:
											point.engagement_rate === null
												? null
												: point.engagement_rate * 100,
									} )
								) }
								series={ [
									{
										id: 'rate',
										label: __(
											'Engagement rate (%)',
											'editorialorbit'
										),
									},
								] }
								height="sm"
								empty={ __(
									'No visits in this period.',
									'editorialorbit'
								) }
							/>
						</ChartCard>
					</div>
					<ChartCard title={ __( 'Articles', 'editorialorbit' ) }>
						<DataTable
							caption={ __(
								'Articles by page views',
								'editorialorbit'
							) }
							columns={ columns }
							data={ data.articles || [] }
							getRowId={ ( row ) => String( row.post_id ) }
							empty={ __(
								'No articles had visits in this period.',
								'editorialorbit'
							) }
						/>
					</ChartCard>
				</>
			) }
		</div>
	);
}

/**
 * A campaign's Analytics tab (SCR-ANA-08, EO-ANA-017): Team figures and Performance, rolled
 * up across sub-campaigns unless "This campaign only" is on.
 */
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { SegmentedControl, Toggle } from '@editorialorbit/ui';
import { BarChart, LineChart } from '@editorialorbit/ui/chart';
import { DataTable } from '@editorialorbit/ui/table';
import {
	ChartCard,
	KpiStrip,
	LoadError,
	LoadingLayout,
	PostTitle,
	RangeBar,
	useReport,
} from './parts';
import { formatNumber } from './model';
import TeamTab from './tabs/TeamTab';
import './reports.scss';

/**
 * @param {Object}   props
 * @param {Function} props.api        REST client.
 * @param {Object}   props.boot       Boot data.
 * @param {number}   props.campaignId Campaign.
 */
export default function CampaignAnalytics( { api, boot, campaignId } ) {
	const [ view, setView ] = useState( 'performance' );
	const [ only, setOnly ] = useState( false );
	const [ state, setState ] = useState( {
		range: 'last_28_days',
		compare: 'previous',
		change: 'pct',
		filters: {},
	} );
	const report = useReport(
		api,
		view === 'performance' ? `/reports/campaigns/${ campaignId }` : '',
		state,
		{ include_sub_campaigns: only ? 0 : 1 }
	);
	const perf = report.data?.performance;

	return (
		<div className="eo-reports eo-campaign-analytics">
			<div className="eo-reports__range">
				<SegmentedControl
					label={ __( 'Analytics view', 'editorialorbit' ) }
					value={ view }
					onChange={ setView }
					options={ [
						{
							value: 'performance',
							label: __( 'Performance', 'editorialorbit' ),
						},
						{
							value: 'team',
							label: __( 'Team', 'editorialorbit' ),
						},
					] }
				/>
				<Toggle
					size="sm"
					checked={ only }
					onChange={ setOnly }
					label={ __( 'This campaign only', 'editorialorbit' ) }
				/>
			</div>
			{ view === 'team' ? (
				<TeamTab
					api={ api }
					state={ state }
					setState={ setState }
					campaign={ campaignId }
					includeSub={ ! only }
				/>
			) : (
				<div className="eo-reports__tab">
					<RangeBar
						state={ state }
						onChange={ setState }
						range={ report.data?.performance?.range }
					/>
					{ report.error && (
						<LoadError
							error={ report.error }
							retry={ report.reload }
						/>
					) }
					{ report.loading && <LoadingLayout /> }
					{ perf && ! perf.connected && (
						<p className="eo-reports__note">
							{ __(
								'Connect Google in Settings › Analytics connection to see visits and searches for this campaign.',
								'editorialorbit'
							) }
						</p>
					) }
					{ perf && perf.connected && (
						<>
							<KpiStrip
								keys={ [
									'pageviews',
									'users',
									'attention_seconds',
									'key_events',
									'clicks',
								] }
								kpis={ perf.totals }
								mode={ state.change }
							/>
							<ChartCard chart>
								<LineChart
									title={ __(
										'Page views',
										'editorialorbit'
									) }
									data={ perf.trend.map( ( point ) => ( {
										x: point.date,
										pageviews: point.pageviews,
										previous:
											point.previous_pageviews ?? null,
									} ) ) }
									series={ [
										{
											id: 'pageviews',
											label: __(
												'This period',
												'editorialorbit'
											),
										},
										...( state.compare !== 'none'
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
									title={ __(
										'Top 5 posts',
										'editorialorbit'
									) }
								>
									<DataTable
										caption={ __(
											'Top 5 posts in this campaign',
											'editorialorbit'
										) }
										data={ perf.top_posts }
										getRowId={ ( row ) =>
											String( row.post_id )
										}
										empty={ __(
											'No posts had page views in this period.',
											'editorialorbit'
										) }
										columns={ [
											{
												id: 'title',
												header: __(
													'Post',
													'editorialorbit'
												),
												minWidth: 200,
												wrap: true,
												cell: ( { row } ) => (
													<PostTitle
														row={ row.original }
														adminUrl={
															boot.adminUrl
														}
													/>
												),
											},
											{
												id: 'pageviews',
												header: __(
													'Page views',
													'editorialorbit'
												),
												align: 'end',
												accessorFn: ( row ) =>
													row.pageviews,
												cell: ( { getValue } ) =>
													formatNumber( getValue() ),
											},
										] }
									/>
								</ChartCard>
								<ChartCard chart>
									<BarChart
										title={ __(
											'Visits by channel',
											'editorialorbit'
										) }
										horizontal
										xLabel={ __(
											'Channel',
											'editorialorbit'
										) }
										data={ perf.channels.map( ( row ) => ( {
											x: row.label,
											visits: row.visits,
										} ) ) }
										series={ [
											{
												id: 'visits',
												label: __(
													'Visits',
													'editorialorbit'
												),
											},
										] }
										empty={ __(
											'No channel data in this period.',
											'editorialorbit'
										) }
									/>
								</ChartCard>
								<ChartCard
									title={ __( 'Goals', 'editorialorbit' ) }
								>
									{ perf.conversions.length ? (
										<dl className="eo-reports__facts">
											{ perf.conversions.map(
												( event ) => (
													<div
														key={ event.event_name }
													>
														<dt>{ event.label }</dt>
														<dd>
															{ formatNumber(
																event.total
															) }
														</dd>
													</div>
												)
											) }
										</dl>
									) : (
										<p className="eo-reports__muted">
											{ __(
												'No goals in this period.',
												'editorialorbit'
											) }
										</p>
									) }
								</ChartCard>
							</div>
						</>
					) }
				</div>
			) }
		</div>
	);
}

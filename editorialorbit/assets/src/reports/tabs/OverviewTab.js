/**
 * Reports › Overview (SCR-ANA-01, EO-ANA-011): KPIs with change, the trend, traffic by
 * channel, top content and page views by a label type.
 */
import { useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { IconArrowRight, SegmentedControl, Select } from '@editorialorbit/ui';
import { BarChart, LineChart, Sparkline } from '@editorialorbit/ui/chart';
import { DataTable } from '@editorialorbit/ui/table';
import {
	ChangeCell,
	ChartCard,
	KpiStrip,
	LoadError,
	LoadingLayout,
	NoDataYet,
	PostTitle,
	RangeBar,
	useReport,
} from '../parts';
import { changeText, formatNumber, reportsUrl, trendData } from '../model';

/**
 * @param {Object}   props
 * @param {Function} props.api         REST client.
 * @param {Object}   props.boot        Boot data.
 * @param {Object}   props.reportsBoot Reports boot data.
 * @param {Object}   props.state       Shared state.
 * @param {Function} props.setState    Change it.
 */
export default function OverviewTab( {
	api,
	boot,
	reportsBoot,
	state,
	setState,
} ) {
	const [ interval, setInterval ] = useState( 'day' );
	const [ labelType, setLabelType ] = useState( '' );
	const { data, error, loading, reload } = useReport(
		api,
		'/reports/overview',
		state,
		{
			interval,
			label_type: labelType || undefined,
		}
	);

	const trend = useMemo(
		() => trendData( data?.trend, 'pageviews' ),
		[ data ]
	);
	const comparing = state.compare !== 'none' && !! data?.compare;

	const columns = useMemo(
		() => [
			{
				id: 'title',
				header: __( 'Content', 'editorialorbit' ),
				minWidth: 240,
				wrap: true,
				cell: ( { row } ) => (
					<PostTitle
						row={ row.original }
						adminUrl={ boot.adminUrl }
					/>
				),
			},
			{
				id: 'pageviews',
				header: __( 'Page views', 'editorialorbit' ),
				align: 'end',
				accessorFn: ( row ) => row.pageviews,
				cell: ( { getValue } ) => formatNumber( getValue() ),
			},
			{
				id: 'change',
				header: __( 'Change', 'editorialorbit' ),
				align: 'end',
				hideBelow: 520,
				cell: ( { row } ) => (
					<ChangeCell
						change={ changeText(
							row.original.change,
							state.change
						) }
					/>
				),
			},
			{
				id: 'trend',
				header: __( 'Trend', 'editorialorbit' ),
				hideBelow: 640,
				cell: ( { row } ) => (
					<Sparkline
						values={ row.original.sparkline || [] }
						label={ sprintf(
							/* translators: %s: post title. */
							__( 'Daily page views of %s', 'editorialorbit' ),
							row.original.title
						) }
						width={ 96 }
						height={ 24 }
					/>
				),
			},
		],
		[ boot.adminUrl, state.change ]
	);

	if ( error ) {
		return <LoadError error={ error } retry={ reload } />;
	}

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
							'attention_seconds',
							'engagement_rate',
							'clicks',
							'key_events',
						] }
						kpis={ data.kpis }
						compare={ data.compare }
						mode={ state.change }
					/>
					{ ! data.has_data && <NoDataYet /> }
					<div className="eo-reports__grid">
						<ChartCard
							chart
							title={ __( 'Page views', 'editorialorbit' ) }
							className="eo-reports__card--wide"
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
								title={ __( 'Page views', 'editorialorbit' ) }
								data={ trend }
								series={ [
									{
										id: 'current',
										label: __(
											'This period',
											'editorialorbit'
										),
									},
									...( comparing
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
								height="lg"
								empty={ __(
									'No page views in this period.',
									'editorialorbit'
								) }
							/>
						</ChartCard>
						<ChartCard
							chart
							title={ __(
								'Visits by channel',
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
								data={ ( data.channels || [] ).map(
									( row ) => ( {
										x: row.label,
										visits: row.visits,
									} )
								) }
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
						<ChartCard
							chart
							title={ __(
								'Page views by label',
								'editorialorbit'
							) }
							actions={
								data.by_label?.label_types?.length ? (
									<Select
										variant="compact"
										size="sm"
										inlineLabel={ __(
											'Label',
											'editorialorbit'
										) }
										value={
											data.by_label.label_type?.slug || ''
										}
										options={ data.by_label.label_types.map(
											( type ) => ( {
												value: type.slug,
												label: type.name,
											} )
										) }
										onChange={ setLabelType }
									/>
								) : undefined
							}
						>
							<BarChart
								title={ __(
									'Page views by label',
									'editorialorbit'
								) }
								horizontal
								xLabel={ __( 'Label', 'editorialorbit' ) }
								data={ ( data.by_label?.rows || [] ).map(
									( row ) => ( {
										x: row.label,
										pageviews: row.pageviews,
									} )
								) }
								series={ [
									{
										id: 'pageviews',
										label: __(
											'Page views',
											'editorialorbit'
										),
									},
								] }
								empty={ __(
									'No labelled content had page views in this period.',
									'editorialorbit'
								) }
							/>
						</ChartCard>
						<ChartCard
							title={ __( 'Top content', 'editorialorbit' ) }
							className="eo-reports__card--wide"
							actions={
								<a
									href={ reportsUrl(
										boot.adminUrl,
										'content'
									) }
									className="eo-reports__link"
								>
									{ __( 'Open Content', 'editorialorbit' ) }
									<IconArrowRight
										size={ 14 }
										className="eo-icon-inline"
										aria-hidden="true"
									/>
								</a>
							}
						>
							<DataTable
								caption={ __(
									'Top 10 content by page views',
									'editorialorbit'
								) }
								columns={ columns }
								data={ data.top_content || [] }
								getRowId={ ( row ) => String( row.post_id ) }
								empty={ __(
									'No content had page views in this period.',
									'editorialorbit'
								) }
							/>
							{ reportsBoot.losingTraffic > 0 && (
								<a
									className="eo-reports__link eo-reports__losing"
									href={ reportsUrl(
										boot.adminUrl,
										'losing-traffic'
									) }
								>
									{ sprintf(
										/* translators: %d: number of posts. */
										__(
											'Posts losing traffic · %d',
											'editorialorbit'
										),
										reportsBoot.losingTraffic
									) }
								</a>
							) }
						</ChartCard>
					</div>
				</>
			) }
		</div>
	);
}

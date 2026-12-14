/**
 * Reports › AI assistants (SCR-ANA-13, EO-ANA-026): visits from ChatGPT, Perplexity, Gemini,
 * Copilot and other assistants, their share of all visits, the trend by assistant, and the
 * posts they send readers to.
 */
import { useMemo } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { LineChart } from '@editorialorbit/ui/chart';
import { DataTable } from '@editorialorbit/ui/table';
import {
	ChartCard,
	InlineEmpty,
	KpiStrip,
	LoadError,
	LoadingLayout,
	PostTitle,
	RangeBar,
	useReport,
} from '../parts';
import { formatMetric, formatNumber } from '../model';

/**
 * @param {Object}   props
 * @param {Function} props.api      REST client.
 * @param {Object}   props.boot     Boot data.
 * @param {Object}   props.state    Shared state.
 * @param {Function} props.setState Change it.
 */
export default function AiAssistantsTab( { api, boot, state, setState } ) {
	const { data, error, loading, reload } = useReport(
		api,
		'/analytics/ai-referrals',
		state
	);

	const series = useMemo(
		() =>
			( data?.assistants || [] ).map( ( item ) => ( {
				id: item.key,
				label: item.label,
			} ) ),
		[ data ]
	);
	const trend = useMemo(
		() =>
			( data?.trend || [] ).map( ( point ) => {
				const row = { x: point.date };
				series.forEach( ( item ) => {
					row[ item.id ] = point.by_assistant?.[ item.id ] ?? 0;
				} );
				return row;
			} ),
		[ data, series ]
	);
	const labels = useMemo(
		() =>
			Object.fromEntries(
				( data?.assistants || [] ).map( ( item ) => [
					item.key,
					item.label,
				] )
			),
		[ data ]
	);

	if ( error ) {
		return <LoadError error={ error } retry={ reload } />;
	}

	const helper = (
		<p className="eo-reports__note">
			{ __(
				'Visits from a copied link have no source, so Google Analytics counts them as “(direct)”, not as AI. Google’s AI Overviews arrive as Google search.',
				'editorialorbit'
			) }
		</p>
	);

	return (
		<div className="eo-reports__tab">
			<RangeBar
				api={ api }
				state={ state }
				onChange={ setState }
				range={ data?.range }
			/>
			{ loading && <LoadingLayout /> }
			{ data && ! data.has_data && (
				<>
					<InlineEmpty
						title={ __(
							'No visits from AI assistants yet in this period.',
							'editorialorbit'
						) }
						message={ `${ __(
							'We look for',
							'editorialorbit'
						) } ${ data.looked_for
							.map( ( item ) => item.label )
							.join( ', ' ) }.` }
					/>
					{ helper }
				</>
			) }
			{ data && data.has_data && (
				<>
					<KpiStrip
						keys={ [
							'visits',
							'share_of_all',
							'engaged',
							'pageviews',
							'key_events',
						] }
						kpis={ data.kpis }
						mode={ state.change }
						labels={ {
							pageviews: __( 'Page views', 'editorialorbit' ),
							key_events: __( 'Goals', 'editorialorbit' ),
						} }
					/>
					{ helper }
					<ChartCard
						chart
						title={ __( 'Visits by assistant', 'editorialorbit' ) }
					>
						<LineChart
							title={ __(
								'Visits by assistant',
								'editorialorbit'
							) }
							data={ trend }
							series={ series }
							height="lg"
							empty={ __(
								'No visits from AI assistants in this period.',
								'editorialorbit'
							) }
						/>
					</ChartCard>
					<div className="eo-reports__grid">
						<ChartCard
							title={ __( 'Assistants', 'editorialorbit' ) }
						>
							<DataTable
								caption={ __(
									'Visits per assistant',
									'editorialorbit'
								) }
								columns={ [
									{
										id: 'label',
										header: __(
											'Assistant',
											'editorialorbit'
										),
										minWidth: 160,
										wrap: true,
										cell: ( { row } ) => (
											<span>
												{ row.original.label }
												{ row.original.raw_sources && (
													<span className="eo-reports__muted">
														{ ' ' }
														·{ ' ' }
														{ row.original.raw_sources.join(
															', '
														) }
													</span>
												) }
											</span>
										),
									},
									...[
										'visits',
										'engaged',
										'pageviews',
										'key_events',
									].map( ( key ) => ( {
										id: key,
										header: {
											visits: __(
												'Visits',
												'editorialorbit'
											),
											engaged: __(
												'Engaged visits',
												'editorialorbit'
											),
											pageviews: __(
												'Page views',
												'editorialorbit'
											),
											key_events: __(
												'Goals',
												'editorialorbit'
											),
										}[ key ],
										align: 'end',
										accessorFn: ( row ) => row[ key ],
										cell: ( { getValue } ) =>
											formatMetric( key, getValue() ),
									} ) ),
								] }
								data={ data.assistants }
								getRowId={ ( row ) => row.key }
							/>
						</ChartCard>
						<ChartCard
							title={ __( 'Top posts', 'editorialorbit' ) }
						>
							<DataTable
								caption={ __(
									'Posts with the most AI visits',
									'editorialorbit'
								) }
								columns={ [
									{
										id: 'title',
										header: __( 'Post', 'editorialorbit' ),
										minWidth: 200,
										wrap: true,
										cell: ( { row } ) => (
											<PostTitle
												row={ row.original }
												adminUrl={ boot.adminUrl }
											/>
										),
									},
									{
										id: 'visits',
										header: __(
											'Visits',
											'editorialorbit'
										),
										align: 'end',
										accessorFn: ( row ) => row.visits,
										cell: ( { getValue } ) =>
											formatNumber( getValue() ),
									},
									{
										id: 'split',
										header: __(
											'By assistant',
											'editorialorbit'
										),
										hideBelow: 640,
										wrap: true,
										cell: ( { row } ) =>
											Object.entries(
												row.original.by_assistant || {}
											)
												.map(
													( [ key, visits ] ) =>
														`${
															labels[ key ] || key
														} ${ formatNumber(
															visits
														) }`
												)
												.join( ' · ' ),
									},
								] }
								data={ data.top_posts }
								getRowId={ ( row ) => String( row.post_id ) }
							/>
						</ChartCard>
					</div>
				</>
			) }
		</div>
	);
}

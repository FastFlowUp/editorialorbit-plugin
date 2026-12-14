/**
 * Reports › Search (SCR-ANA-05, EO-ANA-013): Search Console figures with change, the trend
 * (days Google hasn't reported yet are marked), top posts and top queries; a query opens the
 * posts that ranked for it.
 */
import { useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Drawer } from '@editorialorbit/ui';
import { LineChart } from '@editorialorbit/ui/chart';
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
import { formatMetric, shortDay, stateQuery } from '../model';

const QUERY_COLUMNS = [ 'clicks', 'impressions', 'ctr', 'position' ];

/**
 * @param {Object}   props
 * @param {Function} props.api      REST client.
 * @param {Object}   props.boot     Boot data.
 * @param {Object}   props.state    Shared state.
 * @param {Function} props.setState Change it.
 */
export default function SearchTab( { api, boot, state, setState } ) {
	const { data, error, loading, reload } = useReport(
		api,
		'/reports/search',
		state
	);
	const [ query, setQuery ] = useState( null );
	const [ ranked, setRanked ] = useState( null );
	const labels = metricLabels();

	const open = ( text ) => {
		setQuery( text );
		setRanked( null );
		api( '/reports/search/queries', {
			query: { ...stateQuery( state ), query: text },
		} )
			.then( setRanked )
			.catch( () => setRanked( [] ) );
	};

	const numbers = useMemo(
		() =>
			QUERY_COLUMNS.map( ( key ) => ( {
				id: key,
				header: labels[ key ],
				align: 'end',
				accessorFn: ( row ) => row[ key ],
				cell: ( { getValue } ) => formatMetric( key, getValue() ),
			} ) ),
		// eslint-disable-next-line react-hooks/exhaustive-deps -- labels are static.
		[]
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
						keys={ [ 'clicks', 'impressions', 'ctr', 'position' ] }
						kpis={ data.kpis }
						mode={ state.change }
					/>
					<ChartCard
						chart
						title={ __( 'Search clicks', 'editorialorbit' ) }
					>
						<LineChart
							title={ __( 'Search clicks', 'editorialorbit' ) }
							data={ ( data.trend || [] ).map( ( point ) => ( {
								x: point.date,
								clicks: point.clicks,
								previous: point.previous_clicks ?? null,
							} ) ) }
							series={ [
								{
									id: 'clicks',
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
							height="lg"
							empty={ __(
								'No search clicks in this period.',
								'editorialorbit'
							) }
						/>
						{ data.unavailable_days?.length > 0 && (
							<p className="eo-reports__note">
								{ sprintf(
									/* translators: 1: first day, 2: last day. */
									__(
										'Not yet available: %1$s – %2$s. Search Console reports 2–3 days late.',
										'editorialorbit'
									),
									shortDay( data.unavailable_days[ 0 ] ),
									shortDay(
										data.unavailable_days[
											data.unavailable_days.length - 1
										]
									)
								) }
							</p>
						) }
					</ChartCard>
					<div className="eo-reports__grid">
						<ChartCard
							title={ __( 'Top posts', 'editorialorbit' ) }
						>
							<DataTable
								caption={ __(
									'Top posts by search clicks',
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
									...numbers,
								] }
								data={ data.top_posts || [] }
								getRowId={ ( row ) => String( row.post_id ) }
								empty={ __(
									'No posts had search clicks in this period.',
									'editorialorbit'
								) }
							/>
						</ChartCard>
						<ChartCard
							title={ __( 'Top queries', 'editorialorbit' ) }
						>
							<DataTable
								caption={ __(
									'Top search queries',
									'editorialorbit'
								) }
								columns={ [
									{
										id: 'query',
										header: __( 'Query', 'editorialorbit' ),
										minWidth: 180,
										wrap: true,
										cell: ( { row } ) => (
											<Button
												variant="link"
												onClick={ () =>
													open( row.original.query )
												}
											>
												{ row.original.query }
											</Button>
										),
									},
									...numbers,
								] }
								data={ data.top_queries || [] }
								getRowId={ ( row ) => row.query }
								empty={ __(
									'No search queries in this period.',
									'editorialorbit'
								) }
							/>
						</ChartCard>
					</div>
				</>
			) }
			<Drawer
				open={ null !== query }
				onOpenChange={ ( next ) => ! next && setQuery( null ) }
				title={ sprintf(
					/* translators: %s: search query. */ __(
						'Posts for “%s”',
						'editorialorbit'
					),
					query || ''
				) }
			>
				<DataTable
					caption={ __(
						'Posts that ranked for this query',
						'editorialorbit'
					) }
					columns={ [
						{
							id: 'title',
							header: __( 'Post', 'editorialorbit' ),
							minWidth: 180,
							wrap: true,
							cell: ( { row } ) => (
								<PostTitle
									row={ row.original }
									adminUrl={ boot.adminUrl }
								/>
							),
						},
						...numbers,
					] }
					data={ ranked || [] }
					busy={ null === ranked }
					getRowId={ ( row ) => String( row.post_id ) }
					empty={ __(
						'No posts ranked for this query in this period.',
						'editorialorbit'
					) }
				/>
			</Drawer>
		</div>
	);
}

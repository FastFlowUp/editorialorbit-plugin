/**
 * Reports › Team (SCR-ANA-07, EO-ANA-001, 015, 016): how the process performs — KPIs, the
 * operations chart templates and the question charts. EditorialOrbit's own data only.
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	Card,
	SegmentedControl,
	Select,
	Stat,
	StatGroup,
	useToast,
} from '@editorialorbit/ui';
import { BarChart } from '@editorialorbit/ui/chart';
import { DataTable } from '@editorialorbit/ui/table';
import {
	ChartCard,
	LoadError,
	InlineEmpty,
	LoadingLayout,
	RangeBar,
	useReport,
} from '../parts';
import {
	formatNumber,
	formatPercent,
	shortDay,
	stateQuery,
	teamRange,
} from '../model';
import { runExport } from '../exports';
import { kpiTile } from '../kpi-tiles';

/**
 * KPI tiles and how each is shown.
 *
 * @return {Array<Object>} Tiles.
 */
function tiles() {
	const days = ( value ) =>
		value === null || value === undefined
			? '—'
			: sprintf(
					/* translators: %s: number of days. */ __(
						'%s days',
						'editorialorbit'
					),
					formatNumber( value, { decimals: 1 } )
			  );
	return [
		{
			key: 'tasks_completed',
			label: __( 'Tasks completed', 'editorialorbit' ),
			show: ( v ) => formatNumber( v ),
		},
		{
			key: 'avg_task_duration_days',
			label: __( 'Average task duration', 'editorialorbit' ),
			show: days,
			lower: true,
		},
		{
			key: 'avg_task_delay_days',
			label: __( 'Average task delay', 'editorialorbit' ),
			show: days,
			lower: true,
		},
		{
			key: 'avg_steps_per_task',
			label: __( 'Average steps per task', 'editorialorbit' ),
			show: ( v ) => formatNumber( v, { decimals: 1 } ),
		},
		{
			key: 'on_time_rate',
			label: __( 'On time', 'editorialorbit' ),
			show: formatPercent,
		},
		{
			key: 'median_brief_to_publish_days',
			label: __( 'Brief to publish (median)', 'editorialorbit' ),
			show: days,
			lower: true,
		},
	];
}

/**
 * @param {Object}   props
 * @param {Function} props.api        REST client.
 * @param {Object}   props.state      Shared state.
 * @param {Function} props.setState   Change it.
 * @param {number}   props.campaign   Limit to a campaign (campaign page).
 * @param {boolean}  props.includeSub Include sub-campaigns.
 */
export default function TeamTab( {
	api,
	state,
	setState,
	campaign = 0,
	includeSub = true,
} ) {
	const toast = useToast();
	const teamState = useMemo(
		() => ( {
			...state,
			range: teamRange( state, Boolean( campaign ) ),
			compare: state.compare === 'none' ? 'none' : 'previous',
			filters: campaign
				? {
						...( state.filters || {} ),
						campaign: [ campaign ],
						include_sub_campaigns: includeSub,
				  }
				: state.filters,
		} ),
		[ state, campaign, includeSub ]
	);
	const { data, error, loading, reload } = useReport(
		api,
		'/reports/operations',
		teamState
	);
	const [ template, setTemplate ] = useState( 'tasks_completed' );
	const [ interval, setInterval ] = useState( 'week' );
	const [ groupBy, setGroupBy ] = useState( 'status' );
	const chart = useReport(
		api,
		`/reports/operations/charts/${ template }`,
		teamState,
		{ interval, group_by: groupBy }
	);

	const [ labelType, setLabelType ] = useState( '' );
	const [ term, setTerm ] = useState( 0 );
	const types = useMemo( () => data?.label_types || [], [ data ] );
	useEffect( () => {
		if ( ! labelType && types.length ) {
			setLabelType( types[ 0 ].slug );
		}
	}, [ types, labelType ] );
	const perLabel = useReport(
		api,
		labelType ? '/reports/operations/questions' : '',
		teamState,
		{ question: 'produced_per_label', label_type: labelType }
	);
	const forValue = useReport(
		api,
		term ? '/reports/operations/questions' : '',
		teamState,
		{ question: 'produced_for_value', label_type: labelType, term }
	);

	if ( error ) {
		return <LoadError error={ error } retry={ reload } />;
	}

	const series = chart.data?.series || [];
	const chartData = ( () => {
		const byX = new Map();
		series.forEach( ( one ) =>
			one.points.forEach( ( point ) => {
				const row = byX.get( point.x ) || { x: point.x };
				row[ one.key ] = point.y;
				byX.set( point.x, row );
			} )
		);
		return [ ...byX.values() ];
	} )();
	const previous = data?.kpis?.previous;
	const templates = Object.entries( data?.templates || {} );

	return (
		<div className="eo-reports__tab">
			<RangeBar
				api={ api }
				state={ teamState }
				onChange={ ( next ) =>
					setState( {
						...next,
						filters: campaign ? state.filters : next.filters,
					} )
				}
				range={ data?.range }
			/>
			{ loading ? (
				<LoadingLayout />
			) : (
				<>
					<Card className="eo-reports__kpis" padding="none">
						{ [ tiles().slice( 0, 3 ), tiles().slice( 3 ) ].map(
							( row ) => (
								<StatGroup key={ row[ 0 ].key }>
									{ row.map( ( tile ) => {
										const value = data.kpis[ tile.key ];
										const before = previous
											? previous[ tile.key ]
											: undefined;
										let delta;
										if (
											previous &&
											before !== null &&
											value !== null &&
											before !== 0 &&
											before !== undefined
										) {
											delta =
												tile.key === 'on_time_rate'
													? value - before
													: ( value - before ) /
													  before;
										}
										return (
											<Stat
												key={ tile.key }
												label={ tile.label }
												{ ...kpiTile( tile.key ) }
												value={ tile.show( value ) }
												delta={ delta }
												deltaMode={
													tile.key === 'on_time_rate'
														? 'value'
														: 'percent'
												}
												lowerIsBetter={ !! tile.lower }
												comparison={
													previous
														? __(
																'vs previous period',
																'editorialorbit'
														  )
														: undefined
												}
											/>
										);
									} ) }
								</StatGroup>
							)
						) }
					</Card>
					{ data.empty && (
						<InlineEmpty
							title={ __(
								'No tasks were published in this range.',
								'editorialorbit'
							) }
							message={ __(
								'Pick a longer range, or check back once tasks are published.',
								'editorialorbit'
							) }
						/>
					) }
					<ChartCard
						chart
						title={
							data.templates?.[ template ] ||
							__( 'Chart', 'editorialorbit' )
						}
						actions={
							<span className="eo-reports__actions">
								<Select
									variant="compact"
									size="sm"
									inlineLabel={ __(
										'Chart',
										'editorialorbit'
									) }
									value={ template }
									onChange={ setTemplate }
									options={ templates.map(
										( [ value, label ] ) => ( {
											value,
											label,
										} )
									) }
								/>
								{ template === 'tasks_by_status' ? (
									<Select
										variant="compact"
										size="sm"
										inlineLabel={ __(
											'By',
											'editorialorbit'
										) }
										value={ groupBy }
										onChange={ setGroupBy }
										options={ [
											{
												value: 'status',
												label: __(
													'Status',
													'editorialorbit'
												),
											},
											{
												value: 'step',
												label: __(
													'Step',
													'editorialorbit'
												),
											},
											{
												value: 'assignee',
												label: __(
													'Assignee',
													'editorialorbit'
												),
											},
										] }
									/>
								) : (
									chart.data?.shape === 'time' && (
										<SegmentedControl
											size="sm"
											label={ __(
												'Show by',
												'editorialorbit'
											) }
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
									)
								) }
								<Button
									size="sm"
									variant="secondary"
									onClick={ () =>
										runExport(
											api,
											`/reports/operations/charts/${ template }/export`,
											{
												...stateQuery( teamState ),
												interval,
												group_by: groupBy,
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
						<BarChart
							title={ data.templates?.[ template ] || '' }
							data={
								chart.data && ! chart.data.empty
									? chartData
									: []
							}
							series={ series.map( ( one ) => ( {
								id: one.key,
								label: one.label,
							} ) ) }
							horizontal={ chart.data?.shape === 'category' }
							stacked={ template === 'on_time' }
							xLabel={
								chart.data?.shape === 'time'
									? __( 'Date', 'editorialorbit' )
									: __( 'Name', 'editorialorbit' )
							}
							xFormat={
								chart.data?.shape === 'time'
									? ( value ) => shortDay( String( value ) )
									: undefined
							}
							busy={ chart.loading }
							height="md"
							empty={ __(
								'Nothing to show for this range.',
								'editorialorbit'
							) }
						/>
					</ChartCard>
					{ types.length > 0 && (
						<div className="eo-reports__grid">
							<ChartCard
								chart
								title={ __(
									'How much content did we produce for each…',
									'editorialorbit'
								) }
								actions={
									<Select
										variant="compact"
										size="sm"
										inlineLabel={ __(
											'Label',
											'editorialorbit'
										) }
										value={ labelType }
										onChange={ ( value ) => {
											setLabelType( value );
											setTerm( 0 );
										} }
										options={ types.map( ( type ) => ( {
											value: type.slug,
											label: type.name,
										} ) ) }
									/>
								}
							>
								<BarChart
									title={ __(
										'Content produced per label value',
										'editorialorbit'
									) }
									horizontal
									xLabel={ __( 'Value', 'editorialorbit' ) }
									data={ ( perLabel.data?.rows || [] ).map(
										( row ) => ( {
											x: row.label,
											count: row.count,
										} )
									) }
									series={ [
										{
											id: 'count',
											label: __(
												'Tasks published',
												'editorialorbit'
											),
										},
									] }
									busy={ perLabel.loading }
									empty={ __(
										'Nothing with this label was published in this range.',
										'editorialorbit'
									) }
								/>
							</ChartCard>
							<ChartCard
								title={ __(
									'What content was produced for…',
									'editorialorbit'
								) }
								actions={
									<Select
										variant="compact"
										size="sm"
										inlineLabel={ __(
											'Value',
											'editorialorbit'
										) }
										value={ term ? String( term ) : '' }
										placeholder={ __(
											'Choose a value',
											'editorialorbit'
										) }
										onChange={ ( value ) =>
											setTerm( Number( value ) )
										}
										options={ (
											perLabel.data?.rows || []
										).map( ( row ) => ( {
											value: String( row.term ),
											label: row.label,
										} ) ) }
									/>
								}
							>
								<DataTable
									caption={ __(
										'Tasks published for the chosen value',
										'editorialorbit'
									) }
									columns={ [
										{
											id: 'ref',
											header: __(
												'Task',
												'editorialorbit'
											),
											mono: true,
											accessorFn: ( row ) => row.ref,
										},
										{
											id: 'title',
											header: __(
												'Title',
												'editorialorbit'
											),
											minWidth: 200,
											wrap: true,
											accessorFn: ( row ) => row.title,
										},
										{
											id: 'published_at',
											header: __(
												'Published',
												'editorialorbit'
											),
											accessorFn: ( row ) =>
												shortDay( row.published_at ),
										},
									] }
									data={
										term ? forValue.data?.tasks || [] : []
									}
									busy={ !! term && forValue.loading }
									getRowId={ ( row ) => String( row.id ) }
									empty={
										term
											? __(
													'No tasks for this value in this range.',
													'editorialorbit'
											  )
											: __(
													'Choose a value to list its tasks.',
													'editorialorbit'
											  )
									}
								/>
							</ChartCard>
						</div>
					) }
					{ data.workflows && data.step_lead_time?.length > 0 && (
						<ChartCard
							chart
							title={ __(
								'Time spent in each step (median hours)',
								'editorialorbit'
							) }
						>
							<BarChart
								title={ __(
									'Median hours per step',
									'editorialorbit'
								) }
								horizontal
								xLabel={ __( 'Step', 'editorialorbit' ) }
								data={ data.step_lead_time.map( ( step ) => ( {
									x: step.name,
									hours: step.median_hours,
								} ) ) }
								series={ [
									{
										id: 'hours',
										label: __(
											'Median hours',
											'editorialorbit'
										),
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

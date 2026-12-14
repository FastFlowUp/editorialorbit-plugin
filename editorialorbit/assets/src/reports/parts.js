/**
 * Reports: shared hooks and pieces (the KPI strip, the range bar, chart cards, empty states).
 */
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Banner,
	Button,
	Card,
	EmptyState,
	IconArrowDown,
	IconArrowRight,
	IconArrowUp,
	SegmentedControl,
	Select,
	Skeleton,
	Stat,
	StatGroup,
	Toggle,
} from '@editorialorbit/ui';
import { errorMessage } from '../common/api';
import { FiltersDrawer } from './FiltersDrawer';
import {
	comparisonLabel,
	filterCount,
	kpiRows,
	deltaProps,
	formatMetric,
	rangePresets,
	stateQuery,
} from './model';
import { kpiTile } from './kpi-tiles';

/**
 * Load a report for the shared state; reloads when the path, state or extra query changes.
 *
 * @param {Function} api   REST client.
 * @param {string}   path  Route (falsy: load nothing).
 * @param {Object}   state Range, compare and filters (null: don't send them).
 * @param {Object}   extra Extra query.
 * @return {{data: Object|null, error: string, loading: boolean, reload: Function}} Result.
 */
export function useReport( api, path, state, extra = {} ) {
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ version, setVersion ] = useState( 0 );
	const query = useMemo(
		() => ( { ...( state ? stateQuery( state ) : {} ), ...extra } ),
		// eslint-disable-next-line react-hooks/exhaustive-deps -- compared by value.
		[ JSON.stringify( state ), JSON.stringify( extra ) ]
	);

	useEffect( () => {
		let live = true;
		setData( null );
		setError( '' );
		if ( ! path ) {
			return undefined;
		}
		api( path, { query } )
			.then( ( result ) => live && setData( result ) )
			.catch(
				( failed ) =>
					live &&
					setError(
						errorMessage(
							failed,
							__( 'Couldn’t load this report.', 'editorialorbit' )
						)
					)
			);
		return () => {
			live = false;
		};
	}, [ api, path, query, version ] );

	return {
		data,
		error,
		loading: ! data && ! error,
		reload: () => setVersion( ( v ) => v + 1 ),
	};
}

/**
 * Metric labels in plain words (R48 UX pass).
 *
 * @return {Object<string, string>} Labels.
 */
export function metricLabels() {
	return {
		pageviews: __( 'Page views', 'editorialorbit' ),
		users: __( 'Visitors', 'editorialorbit' ),
		attention_seconds: __( 'Time on page', 'editorialorbit' ),
		avg_engagement_seconds: __( 'Time on page', 'editorialorbit' ),
		engagement_rate: __( 'Engagement rate', 'editorialorbit' ),
		key_events: __( 'Goals', 'editorialorbit' ),
		clicks: __( 'Search clicks', 'editorialorbit' ),
		impressions: __( 'Impressions', 'editorialorbit' ),
		ctr: __( 'Click rate', 'editorialorbit' ),
		position: __( 'Average position', 'editorialorbit' ),
		pageviews_per_user: __( 'Pages per visitor', 'editorialorbit' ),
		new_user_share: __( 'New visitors', 'editorialorbit' ),
		engaged_sessions: __( 'Engaged visits', 'editorialorbit' ),
		visits: __( 'Visits from AI assistants', 'editorialorbit' ),
		engaged: __( 'Engaged visits', 'editorialorbit' ),
		share_of_all: __( 'Share of all visits', 'editorialorbit' ),
	};
}

/**
 * One strip of KPI tiles sharing a card (data-visualisation pattern: hairline cells).
 *
 * @param {Object}        props
 * @param {Array<string>} props.keys    Metric keys, in order.
 * @param {Object|null}   props.kpis    KPIs from the API (null while loading).
 * @param {Object|null}   props.compare Comparison window.
 * @param {string}        props.mode    `pct` or `value`.
 * @param {Object}        props.labels  Label overrides.
 */
export function KpiStrip( { keys, kpis, compare, mode = 'pct', labels = {} } ) {
	const names = { ...metricLabels(), ...labels };
	const against = comparisonLabel( compare );
	return (
		<Card className="eo-reports__kpis" padding="none">
			{ kpiRows( keys ).map( ( row ) => (
				<StatGroup key={ row.join( ',' ) }>
					{ row.map( ( key ) => {
						const kpi = kpis?.[ key ];
						const change = deltaProps( key, kpi, mode );
						return (
							<Stat
								key={ key }
								label={ names[ key ] || key }
								{ ...kpiTile( key ) }
								value={
									kpi ? formatMetric( key, kpi.value ) : ''
								}
								loading={ ! kpis }
								delta={ change.delta }
								deltaMode={ change.deltaMode }
								lowerIsBetter={ change.lowerIsBetter }
								comparison={
									change.isNew
										? __(
												'New this period',
												'editorialorbit'
										  )
										: against || undefined
								}
							/>
						);
					} ) }
				</StatGroup>
			) ) }
		</Card>
	);
}

/**
 * Range, comparison and Value/% (SCR-ANA-01 header row).
 *
 * @param {Object}   props
 * @param {Object}   props.state    State.
 * @param {Function} props.onChange Called with the next state.
 * @param {boolean}  props.compare  Whether the comparison controls show.
 * @param {Object}   props.range    `{from, to}` the server used.
 * @param {Function} props.api      REST client; adds the Filters button when given.
 */
export function RangeBar( { state, onChange, compare = true, range, api } ) {
	const [ filtering, setFiltering ] = useState( false );
	const count = filterCount( state.filters );
	const presets = rangePresets();
	const options = [
		...presets.map( ( preset ) => ( {
			value: preset.value,
			label: preset.label,
		} ) ),
		{ value: 'custom', label: __( 'Custom dates', 'editorialorbit' ) },
	];
	return (
		<div
			className="eo-reports__range"
			role="group"
			aria-label={ __( 'Report range', 'editorialorbit' ) }
		>
			<Select
				variant="compact"
				inlineLabel={ __( 'Range', 'editorialorbit' ) }
				value={ state.range || 'custom' }
				options={ options }
				onChange={ ( value ) =>
					onChange( {
						...state,
						range: value,
						rangeChosen: true,
						from:
							value === 'custom'
								? range?.from || state.from
								: undefined,
						to:
							value === 'custom'
								? range?.to || state.to
								: undefined,
					} )
				}
			/>
			{ state.range === 'custom' && (
				<span className="eo-reports__dates">
					<input
						type="date"
						aria-label={ __( 'From', 'editorialorbit' ) }
						className="eo-reports__date"
						value={ state.from || '' }
						max={ state.to || undefined }
						onChange={ ( event ) =>
							onChange( { ...state, from: event.target.value } )
						}
					/>
					<span aria-hidden="true">–</span>
					<input
						type="date"
						aria-label={ __( 'To', 'editorialorbit' ) }
						className="eo-reports__date"
						value={ state.to || '' }
						min={ state.from || undefined }
						onChange={ ( event ) =>
							onChange( { ...state, to: event.target.value } )
						}
					/>
				</span>
			) }
			{ compare && (
				<>
					<Toggle
						size="sm"
						checked={ state.compare !== 'none' }
						label={ __( 'Compare', 'editorialorbit' ) }
						onChange={ ( on ) =>
							onChange( {
								...state,
								compare: on ? 'previous' : 'none',
							} )
						}
					/>
					{ state.compare !== 'none' && (
						<Select
							variant="compact"
							size="sm"
							aria-label={ __(
								'Compare with',
								'editorialorbit'
							) }
							value={ state.compare }
							options={ [
								{
									value: 'previous',
									label: __(
										'Previous period',
										'editorialorbit'
									),
								},
								{
									value: 'last_year',
									label: __(
										'Same period last year',
										'editorialorbit'
									),
								},
							] }
							onChange={ ( value ) =>
								onChange( { ...state, compare: value } )
							}
						/>
					) }
					{ state.compare !== 'none' && (
						<SegmentedControl
							size="sm"
							label={ __( 'Change as', 'editorialorbit' ) }
							value={ state.change || 'pct' }
							options={ [
								{
									value: 'value',
									label: __( 'Value', 'editorialorbit' ),
								},
								{ value: 'pct', label: '%' },
							] }
							onChange={ ( value ) =>
								onChange( { ...state, change: value } )
							}
						/>
					) }
				</>
			) }
			{ api && (
				<Button
					variant="secondary"
					size="sm"
					onClick={ () => setFiltering( true ) }
				>
					{ count
						? sprintf(
								/* translators: %d: number of filters set. */
								__( 'Filters · %d', 'editorialorbit' ),
								count
						  )
						: __( 'Filters', 'editorialorbit' ) }
				</Button>
			) }
			{ api && (
				<FiltersDrawer
					api={ api }
					open={ filtering }
					filters={ state.filters || {} }
					onClose={ () => setFiltering( false ) }
					onApply={ ( filters ) => {
						setFiltering( false );
						onChange( { ...state, filters } );
					} }
				/>
			) }
		</div>
	);
}

/**
 * A report block: a raised card with a title for tables and facts; for a chart (which draws
 * its own card, title and "Show as table") only the actions row above it, so nothing is
 * framed or titled twice.
 *
 * @param {Object}  props
 * @param {string}  props.title     Title.
 * @param {*}       props.actions   Header end.
 * @param {*}       props.children  Content.
 * @param {boolean} props.chart     Whether the content is a chart.
 * @param {string}  props.className Extra class.
 */
export function ChartCard( {
	title,
	actions,
	children,
	chart = false,
	className = '',
} ) {
	if ( chart ) {
		return (
			<div className={ `eo-reports__chart ${ className }` }>
				{ actions && (
					<div className="eo-reports__chart-actions">{ actions }</div>
				) }
				{ children }
			</div>
		);
	}
	return (
		<Card
			className={ `eo-reports__card ${ className }` }
			title={ title }
			headingLevel={ 2 }
			actions={ actions }
		>
			{ children }
		</Card>
	);
}

/**
 * Error with Retry, skeletons while loading.
 *
 * @param {Object}   props
 * @param {string}   props.error Error text.
 * @param {Function} props.retry Retry.
 */
export function LoadError( { error, retry } ) {
	return (
		<Banner
			kind="error"
			actions={
				<Button size="sm" onClick={ retry }>
					{ __( 'Try again', 'editorialorbit' ) }
				</Button>
			}
		>
			{ error }
		</Banner>
	);
}

/**
 * Loading placeholder at the real layout: a KPI strip and two charts.
 */
export function LoadingLayout() {
	return (
		<div className="eo-reports__loading" aria-busy="true">
			<Skeleton className="eo-reports__skeleton-strip" />
			<div className="eo-reports__grid">
				<Skeleton className="eo-reports__skeleton-chart" />
				<Skeleton className="eo-reports__skeleton-chart" />
			</div>
		</div>
	);
}

/**
 * "Google isn't connected" (SCR-ANA-01 states): one sentence and Connect Google for people
 * who manage integrations; others are told to ask an administrator.
 *
 * @param {Object} props
 * @param {Object} props.reportsBoot Reports boot data.
 */
export function NotConnected( { reportsBoot } ) {
	return (
		<EmptyState
			size="page"
			illustration="reports-not-connected"
			title={ __(
				'Connect Google to see visits and searches',
				'editorialorbit'
			) }
			message={
				reportsBoot.canManage
					? __(
							'Traffic, search and goals for every post appear here once Google is connected. Team reports work without it.',
							'editorialorbit'
					  )
					: __(
							'Ask an administrator to connect Google in Settings › Analytics connection. Team reports work without it.',
							'editorialorbit'
					  )
			}
			action={
				reportsBoot.canManage ? (
					<Button
						variant="primary"
						// eslint-disable-next-line jsx-a11y/anchor-has-content -- Button puts its label inside.
						render={ <a href={ reportsBoot.settingsUrl } /> }
					>
						{ __( 'Connect Google', 'editorialorbit' ) }
					</Button>
				) : undefined
			}
		/>
	);
}

/**
 * An inline empty state. Inline EmptyStates show one sentence and no heading, so the title
 * leads the sentence instead of being dropped (TC-ANA-001g, TC-ANA-026e, R662).
 *
 * @param {Object} props
 * @param {string} props.title     What is missing.
 * @param {string} [props.message] What to do about it.
 */
export function InlineEmpty( { title, message } ) {
	return (
		<EmptyState
			size="inline"
			message={ message ? `${ title } ${ message }` : title }
		/>
	);
}

/**
 * "Your first numbers are on the way."
 */
export function NoDataYet() {
	return (
		<InlineEmpty
			title={ __(
				'Your first numbers are on the way.',
				'editorialorbit'
			) }
			message={ __(
				'This usually takes a few minutes after Google is connected.',
				'editorialorbit'
			) }
		/>
	);
}

/**
 * The reconnect banner (EO-ANA-010): the last numbers still show.
 *
 * @param {Object} props
 * @param {Object} props.reportsBoot Reports boot data.
 */
export function ReconnectBanner( { reportsBoot } ) {
	if ( ! reportsBoot.needsReconnect ) {
		return null;
	}
	return (
		<Banner
			kind="error"
			title={ __( 'Reports stopped updating', 'editorialorbit' ) }
			actions={
				reportsBoot.canManage ? (
					<Button
						size="sm"
						// eslint-disable-next-line jsx-a11y/anchor-has-content -- Button puts its label inside.
						render={ <a href={ reportsBoot.settingsUrl } /> }
					>
						{ __( 'Reconnect Google', 'editorialorbit' ) }
					</Button>
				) : undefined
			}
		>
			{ __(
				'Google was disconnected, so new numbers can’t be fetched. The last numbers still show.',
				'editorialorbit'
			) }
		</Banner>
	);
}

/**
 * The Lucide arrow before a change: up or down, never a text triangle (R960).
 *
 * @param {Object} props
 * @param {string} [props.direction] `up` or `down`; nothing for New or no change.
 */
export function ChangeArrow( { direction } ) {
	if ( direction !== 'up' && direction !== 'down' ) {
		return null;
	}
	const Arrow = direction === 'up' ? IconArrowUp : IconArrowDown;
	return (
		<Arrow
			size={ 12 }
			strokeWidth={ 2.25 }
			className="eo-reports__change-arrow"
			aria-hidden="true"
		/>
	);
}

/**
 * "120 → 80": the number before, an arrow icon, the number now (R960).
 *
 * @param {Object}        props
 * @param {string|number} props.before The earlier number.
 * @param {string|number} props.now    The number now.
 */
export function BeforeNow( { before, now } ) {
	return (
		<span className="eo-reports__before-now">
			{ before }
			<IconArrowRight
				size={ 12 }
				className="eo-reports__before-now-arrow"
				aria-hidden="true"
			/>
			<span className="eo-visually-hidden">
				{ ` ${ __( 'to', 'editorialorbit' ) } ` }
			</span>
			{ now }
		</span>
	);
}

/**
 * A change cell for tables.
 *
 * @param {Object} props
 * @param {Object} props.change `{text, tone, direction}`.
 */
export function ChangeCell( { change } ) {
	if ( ! change || ! change.text ) {
		return <span className="eo-reports__muted">—</span>;
	}
	return (
		<span
			className={ `eo-reports__change eo-reports__change--${ change.tone }` }
		>
			<ChangeArrow direction={ change.direction } />
			{ change.text }
		</span>
	);
}

/**
 * The post title linking to Post analytics, with its task chip.
 *
 * @param {Object} props
 * @param {Object} props.row      Row with `post_id`, `title`, `task`.
 * @param {string} props.adminUrl Admin root.
 */
export function PostTitle( { row, adminUrl } ) {
	const url = new URL( 'admin.php', adminUrl || window.location.href );
	url.searchParams.set( 'page', 'eorb-reports' );
	url.searchParams.set( 'tab', 'post' );
	url.searchParams.set( 'post_id', String( row.post_id ) );
	return (
		<span className="eo-reports__post">
			<a href={ url.toString() } className="eo-reports__post-title">
				{ row.title ||
					sprintf(
						/* translators: %d: post ID. */ __(
							'Post %d',
							'editorialorbit'
						),
						row.post_id
					) }
			</a>
			{ row.task?.ref && (
				<span className="eo-reports__ref">{ row.task.ref }</span>
			) }
		</span>
	);
}

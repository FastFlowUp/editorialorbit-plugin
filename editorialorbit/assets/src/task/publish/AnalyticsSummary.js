/**
 * The task page's Analytics summary (M4-T08, EO-ANA-008, TC-ANA-008e/k, R620): the linked
 * post's last 28 days against the 28 before, from the `metrics` key `GET /tasks/{id}` carries
 * while the Reports module is on and the viewer can see analytics. No `metrics`: nothing
 * shows (TC-ANA-008f). It sits on the Publish tab under "Where to publish", where the post's
 * live state is, and links to Post analytics (EO-ANA-012).
 */
import { __, sprintf } from '@wordpress/i18n';
import { Card, IconArrowRight, Stat, StatGroup } from '@editorialorbit/ui';
import {
	comparisonLabel,
	deltaProps,
	formatMetric,
	shortDay,
} from '../../reports/model';

/** The figures shown, in order (two rows of three). */
export const SUMMARY_KEYS = [
	'pageviews',
	'users',
	'attention_seconds',
	'clicks',
	'position',
	'key_events',
];

/** Figures that get a daily sparkline from `metrics.trend`. */
const SPARKLINES = [ 'pageviews', 'clicks' ];

/**
 * The figure names, in the words the Reports screens use.
 *
 * @return {Object<string, string>} Labels.
 */
export function summaryLabels() {
	return {
		pageviews: __( 'Page views', 'editorialorbit' ),
		users: __( 'Visitors', 'editorialorbit' ),
		attention_seconds: __( 'Time on page', 'editorialorbit' ),
		clicks: __( 'Search clicks', 'editorialorbit' ),
		position: __( 'Average position', 'editorialorbit' ),
		key_events: __( 'Goals', 'editorialorbit' ),
	};
}

/**
 * A metric's daily values for a sparkline; null when there's nothing to draw.
 *
 * @param {Array<Object>} trend  `metrics.trend`.
 * @param {string}        metric Metric key.
 * @return {Array<number>|undefined} Values.
 */
export function sparklineFor( trend, metric ) {
	if ( ! SPARKLINES.includes( metric ) || ! Array.isArray( trend ) ) {
		return undefined;
	}
	const values = trend.map( ( point ) => Number( point[ metric ] ) || 0 );
	return values.length > 1 && values.some( ( value ) => value > 0 )
		? values
		: undefined;
}

/**
 * "12 Oct – 8 Nov" for the summary's range.
 *
 * @param {Object|null} range `{from, to}`.
 * @return {string} Text.
 */
export function rangeLabel( range ) {
	if ( ! range?.from || ! range?.to ) {
		return '';
	}
	return sprintf(
		/* translators: 1: start date, 2: end date. */
		__( '%1$s – %2$s', 'editorialorbit' ),
		shortDay( range.from ),
		shortDay( range.to )
	);
}

/**
 * @param {Object} props
 * @param {Object} props.metrics `metrics` from `GET /tasks/{id}`.
 */
export function AnalyticsSummary( { metrics } ) {
	if ( ! metrics || ! metrics.kpis ) {
		return null;
	}
	const labels = summaryLabels();
	const against = comparisonLabel( metrics.compare );
	const empty = metrics.has_data === false;

	return (
		<section
			className="eo-publish-tab__analytics"
			aria-labelledby="eo-publish-analytics-title"
			data-testid="task-analytics-summary"
		>
			<div className="eo-publish-tab__head">
				<h2
					id="eo-publish-analytics-title"
					className="eo-publish-tab__title"
				>
					{ __( 'How it’s doing', 'editorialorbit' ) }
				</h2>
				<span className="eo-publish-tab__intro">
					{ sprintf(
						/* translators: %s: date range, e.g. "12 Oct – 8 Nov". */
						__(
							'Last 28 days (%s) against the 28 days before.',
							'editorialorbit'
						),
						rangeLabel( metrics.range )
					) }
				</span>
				{ metrics.url && (
					<a
						className="eo-publish-tab__analytics-link"
						href={ metrics.url }
					>
						{ __( 'Open post analytics', 'editorialorbit' ) }
						<IconArrowRight
							size={ 14 }
							className="eo-icon-inline"
							aria-hidden="true"
						/>
					</a>
				) }
			</div>
			{ empty ? (
				<Card className="eo-publish-tab__analytics-empty" padding="md">
					<p className="eo-publish-tab__analytics-note">
						{ __(
							'No visits or search clicks recorded for this post in the last 56 days. Figures show here after the next update that has some.',
							'editorialorbit'
						) }
					</p>
				</Card>
			) : (
				<Card className="eo-publish-tab__analytics-card" padding="none">
					{ [
						SUMMARY_KEYS.slice( 0, 3 ),
						SUMMARY_KEYS.slice( 3 ),
					].map( ( row ) => (
						<StatGroup key={ row.join( ',' ) }>
							{ row.map( ( key ) => {
								const kpi = metrics.kpis[ key ];
								const change = deltaProps( key, kpi );
								return (
									<Stat
										key={ key }
										label={ labels[ key ] }
										value={ formatMetric(
											key,
											kpi ? kpi.value : null
										) }
										delta={ change.delta }
										deltaMode={ change.deltaMode }
										lowerIsBetter={ change.lowerIsBetter }
										sparkline={ sparklineFor(
											metrics.trend,
											key
										) }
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
			) }
		</section>
	);
}

/**
 * Reports: pure helpers shared by every tab (formatting, ranges, deltas, CSV, URL state).
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * The Reports tabs, in order (SCR-ANA-01, R54a). `team` is the operations report (SCR-ANA-07).
 *
 * @return {Array<{id: string, label: string, google: boolean}>} Tabs.
 */
export function reportTabs() {
	return [
		{
			id: 'overview',
			label: __( 'Overview', 'editorialorbit' ),
			google: true,
		},
		{
			id: 'audience',
			label: __( 'Audience', 'editorialorbit' ),
			google: true,
		},
		{
			id: 'content',
			label: __( 'Content', 'editorialorbit' ),
			google: true,
		},
		{ id: 'search', label: __( 'Search', 'editorialorbit' ), google: true },
		{
			id: 'losing-traffic',
			label: __( 'Losing traffic', 'editorialorbit' ),
			google: true,
		},
		{
			id: 'ai-assistants',
			label: __( 'AI assistants', 'editorialorbit' ),
			google: true,
		},
		{ id: 'goals', label: __( 'Goals', 'editorialorbit' ), google: true },
		{ id: 'team', label: __( 'Team', 'editorialorbit' ), google: false },
		{ id: 'saved', label: __( 'Saved', 'editorialorbit' ), google: false },
		{
			id: 'exports',
			label: __( 'Exports', 'editorialorbit' ),
			google: false,
		},
	];
}

/**
 * Range presets for the range picker.
 *
 * @return {Array<{value: string, label: string, days: number}>} Presets.
 */
export function rangePresets() {
	return [
		{
			value: 'last_7_days',
			label: __( 'Last 7 days', 'editorialorbit' ),
			days: 7,
		},
		{
			value: 'last_28_days',
			label: __( 'Last 28 days', 'editorialorbit' ),
			days: 28,
		},
		{
			value: 'last_90_days',
			label: __( 'Last 90 days', 'editorialorbit' ),
			days: 90,
		},
	];
}

/**
 * The range Team shows: its own default is the last 90 days (TC-ANA-001), so the shared
 * default (last 28 days) becomes 90 until someone picks a range; a range picked in the
 * range control (`rangeChosen`) or given in the address is kept, 28 days included.
 *
 * @param {Object}  state      Shared state (`range`, `rangeChosen`).
 * @param {boolean} inCampaign Shown inside a campaign (which keeps the shared range).
 * @return {string} Range.
 */
export function teamRange( state, inCampaign = false ) {
	if (
		state.range === 'last_28_days' &&
		! inCampaign &&
		! state.rangeChosen
	) {
		return 'last_90_days';
	}
	return state.range;
}

/**
 * The query parameters a report request sends for the shared state.
 *
 * @param {Object} state Range, compare, filters.
 * @return {Object} Query.
 */
export function stateQuery( state ) {
	const query = {
		compare: state.compare || 'previous',
	};
	if ( state.range && state.range !== 'custom' ) {
		query.range = state.range;
	} else {
		query.from = state.from;
		query.to = state.to;
	}
	const filters = state.filters || {};
	[
		'campaign',
		'label',
		'author',
		'post_type',
		'workflow',
		'category',
		'tag',
	].forEach( ( key ) => {
		if ( Array.isArray( filters[ key ] ) && filters[ key ].length ) {
			query[ key ] = filters[ key ];
		}
	} );
	[
		'word_count_min',
		'word_count_max',
		'published_from',
		'published_to',
		'ai_assisted',
	].forEach( ( key ) => {
		if ( filters[ key ] !== undefined && filters[ key ] !== '' ) {
			query[ key ] = filters[ key ];
		}
	} );
	if ( filters.include_sub_campaigns === false ) {
		query.include_sub_campaigns = 0;
	}
	return query;
}

/**
 * The report filters as export parameters: what `stateQuery()` sends, without the range and
 * comparison (the export form has its own range), so a new export keeps the Filters set
 * (TC-ANA-021, TC-ANA-022c, R664).
 *
 * @param {Object} state Shared Reports state.
 * @return {Object} Filters.
 */
export function exportFilters( state ) {
	const query = stateQuery( { ...state, range: 'last_28_days' } );
	delete query.compare;
	delete query.range;
	return query;
}

/**
 * How many filters are set (the Filters button badge).
 *
 * @param {Object} filters Filters.
 * @return {number} Count.
 */
export function filterCount( filters = {} ) {
	return Object.entries( filters ).filter( ( [ key, value ] ) => {
		if ( key === 'include_sub_campaigns' ) {
			return false;
		}
		return Array.isArray( value )
			? value.length > 0
			: value !== undefined && value !== '' && value !== null;
	} ).length;
}

/**
 * A number for people: 48,210; 1.2k only when asked.
 *
 * @param {number|null} value   Value.
 * @param {Object}      options `{compact, decimals}`.
 * @return {string} Text.
 */
export function formatNumber( value, options = {} ) {
	if ( value === null || value === undefined || Number.isNaN( value ) ) {
		return '—';
	}
	return new Intl.NumberFormat( undefined, {
		notation: options.compact ? 'compact' : 'standard',
		maximumFractionDigits: options.decimals ?? ( value < 10 ? 1 : 0 ),
	} ).format( value );
}

/**
 * A 0–1 rate as a percentage: 0.614 → "61.4%".
 *
 * @param {number|null} rate Rate.
 * @return {string} Text.
 */
export function formatPercent( rate ) {
	if ( rate === null || rate === undefined ) {
		return '—';
	}
	return new Intl.NumberFormat( undefined, {
		style: 'percent',
		maximumFractionDigits: 1,
	} ).format( rate );
}

/**
 * Seconds as "1m 38s".
 *
 * @param {number|null} seconds Seconds.
 * @return {string} Text.
 */
export function formatDuration( seconds ) {
	if ( seconds === null || seconds === undefined ) {
		return '—';
	}
	const whole = Math.round( seconds );
	const minutes = Math.floor( whole / 60 );
	const rest = whole % 60;
	if ( minutes === 0 ) {
		/* translators: %d: seconds. */
		return sprintf( __( '%ds', 'editorialorbit' ), rest );
	}
	/* translators: 1: minutes, 2: seconds. */
	return sprintf( __( '%1$dm %2$ds', 'editorialorbit' ), minutes, rest );
}

/**
 * A metric's value as text.
 *
 * @param {string}      metric Metric key.
 * @param {number|null} value  Value.
 * @return {string} Text.
 */
export function formatMetric( metric, value ) {
	if (
		[
			'engagement_rate',
			'ctr',
			'share_of_all',
			'new_user_share',
			'on_time_rate',
			'scroll_90_rate',
		].includes( metric )
	) {
		return formatPercent( value );
	}
	if (
		[ 'attention_seconds', 'avg_engagement_seconds' ].includes( metric )
	) {
		return formatDuration( value );
	}
	if ( metric === 'position' ) {
		return value === null || value === undefined
			? '—'
			: formatNumber( value, { decimals: 1 } );
	}
	return formatNumber( value );
}

/**
 * The props a Stat's change takes from a KPI `{value, previous, delta}`, for Value or %.
 *
 * @param {string} metric Metric key.
 * @param {Object} kpi    KPI from the API.
 * @param {string} mode   `pct` or `value`.
 * @return {Object} `{delta, deltaMode, lowerIsBetter, isNew}`.
 */
export function deltaProps( metric, kpi, mode = 'pct' ) {
	if ( ! kpi || ! kpi.delta ) {
		return {};
	}
	const lowerIsBetter = metric === 'position';
	if ( kpi.delta.new ) {
		return { isNew: true, lowerIsBetter };
	}
	if ( mode === 'value' ) {
		if ( kpi.delta.value === null ) {
			return {};
		}
		return { delta: kpi.delta.value, deltaMode: 'value', lowerIsBetter };
	}
	if ( kpi.delta.pct === null ) {
		return {};
	}
	return { delta: kpi.delta.pct / 100, deltaMode: 'percent', lowerIsBetter };
}

/**
 * A change as words for tables: "▲ +12%", "▼ −50", "New".
 *
 * @param {Object|null} delta         `{value, pct, new}`.
 * @param {string}      mode          `pct` or `value`.
 * @param {boolean}     lowerIsBetter Whether down is good.
 * @return {{text: string, tone: string}} Text and tone (`up`, `down`, `flat`, `new`).
 */
export function changeText( delta, mode = 'pct', lowerIsBetter = false ) {
	if ( ! delta ) {
		return { text: '', tone: 'flat' };
	}
	if ( delta.new ) {
		return { text: __( 'New', 'editorialorbit' ), tone: 'new' };
	}
	const raw = mode === 'value' ? delta.value : delta.pct;
	if ( raw === null || raw === undefined ) {
		return { text: '—', tone: 'flat' };
	}
	if ( raw === 0 ) {
		return { text: mode === 'value' ? '0' : '0%', tone: 'flat' };
	}
	const up = raw > 0;
	const good = lowerIsBetter ? ! up : up;
	const number = formatNumber( Math.abs( raw ), { decimals: 1 } );
	return {
		text: `${ up ? '+' : '−' }${ number }${ mode === 'value' ? '' : '%' }`,
		tone: good ? 'up' : 'down',
		direction: up ? 'up' : 'down',
	};
}

/**
 * "vs 14 Sep – 11 Oct" for the comparison period.
 *
 * @param {Object|null} compare `{from, to}`.
 * @return {string} Text.
 */
export function comparisonLabel( compare ) {
	if ( ! compare ) {
		return '';
	}
	return sprintf(
		/* translators: 1: start date, 2: end date. */
		__( 'vs %1$s – %2$s', 'editorialorbit' ),
		shortDay( compare.from ),
		shortDay( compare.to )
	);
}

/**
 * `2026-10-03` as "3 Oct".
 *
 * @param {string} day Day.
 * @return {string} Text.
 */
export function shortDay( day ) {
	if ( ! day ) {
		return '';
	}
	const [ y, m, d ] = day.split( '-' ).map( Number );
	return new Intl.DateTimeFormat( undefined, {
		day: 'numeric',
		month: 'short',
		timeZone: 'UTC',
	} ).format( new Date( Date.UTC( y, m - 1, d ) ) );
}

/**
 * Trend points as LineChart data: `x` is the bucket date, one key per metric and its
 * `previous_` twin.
 *
 * @param {Array<Object>} trend  Points.
 * @param {string}        metric Metric key.
 * @return {Array<Object>} Chart data.
 */
export function trendData( trend = [], metric ) {
	return trend.map( ( point ) => ( {
		x: point.date,
		current: point[ metric ] ?? null,
		previous: point[ `previous_${ metric }` ] ?? null,
	} ) );
}

/**
 * Rows as a CSV string (UTF-8 with BOM), cells that start with = + - @ guarded.
 *
 * @param {Array<Array<string|number|null>>} rows Rows, header first.
 * @return {string} CSV.
 */
export function toCsv( rows ) {
	const cell = ( value ) => {
		let text = value === null || value === undefined ? '' : String( value );
		if ( /^[=+\-@]/.test( text ) ) {
			text = `'${ text }`;
		}
		return /[",\n]/.test( text )
			? `"${ text.replace( /"/g, '""' ) }"`
			: text;
	};
	return (
		'﻿' + rows.map( ( row ) => row.map( cell ).join( ',' ) ).join( '\n' )
	);
}

/**
 * Offer a CSV file for download.
 *
 * @param {string} name File name.
 * @param {string} csv  Contents.
 */
export function downloadCsv( name, csv ) {
	const blob = new Blob( [ csv ], { type: 'text/csv;charset=utf-8' } );
	const url = URL.createObjectURL( blob );
	const link = document.createElement( 'a' );
	link.href = url;
	link.download = name;
	document.body.appendChild( link );
	link.click();
	link.remove();
	URL.revokeObjectURL( url );
}

/**
 * The admin URL of a Reports tab.
 *
 * @param {string} adminUrl Admin root.
 * @param {string} tab      Tab.
 * @param {Object} extra    Extra parameters.
 * @return {string} URL.
 */
export function reportsUrl( adminUrl, tab, extra = {} ) {
	const url = new URL( 'admin.php', adminUrl || window.location.href );
	url.searchParams.set( 'page', 'eorb-reports' );
	url.searchParams.set( 'tab', tab );
	Object.entries( extra ).forEach( ( [ key, value ] ) =>
		url.searchParams.set( key, String( value ) )
	);
	return url.toString();
}

/**
 * Split KPI keys into balanced rows of at most five (a strip has 4 or 5 columns): six become
 * 3 + 3, seven 4 + 3.
 *
 * @param {Array} keys Keys.
 * @return {Array<Array>} Rows.
 */
export function kpiRows( keys ) {
	if ( keys.length <= 5 ) {
		return [ keys ];
	}
	const rows = Math.ceil( keys.length / 5 );
	const size = Math.ceil( keys.length / rows );
	const out = [];
	for ( let i = 0; i < keys.length; i += size ) {
		out.push( keys.slice( i, i + size ) );
	}
	return out;
}

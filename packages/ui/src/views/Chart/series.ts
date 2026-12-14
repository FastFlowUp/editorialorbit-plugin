/**
 * Chart data helpers (components/chart.md, patterns/data-visualisation.md): series
 * colours from their order, the 7th+ series folded into "Other", value access and the
 * default formats.
 */
import type { DateAdapter } from '@editorialorbit/ui';

/** One x value and a number (or `null` for a gap) per series id. */
export interface ChartDatum {
	x: Date | string;
	[ seriesId: string ]: number | null | undefined | Date | string;
}

export interface ChartSeries {
	id: string;
	label: string;
	/** `comparison` is drawn dashed in the comparison grey and takes no colour slot. */
	kind?: 'primary' | 'comparison';
}

/** A series with its colour: `1`…`6` (chart series tokens), `comparison` or `other`. */
export interface ResolvedSeries extends ChartSeries {
	color: string;
}

export const OTHER_ID = '__other';
const SLOTS = 6;

/** The value of a series at a datum, or null. */
export function valueOf( datum: ChartDatum, id: string ): number | null {
	const value = datum[ id ];
	return typeof value === 'number' && Number.isFinite( value ) ? value : null;
}

/**
 * Colours series in their fixed order and folds the 7th and later primary series into
 * one "Other" series (their sum), so the palette is never cycled (EO-DS-010).
 */
export function resolveSeries(
	series: ChartSeries[],
	data: ChartDatum[],
	otherLabel: string
): { series: ResolvedSeries[]; data: ChartDatum[] } {
	const resolved: ResolvedSeries[] = [];
	const folded: string[] = [];
	let slot = 0;
	for ( const item of series ) {
		if ( item.kind === 'comparison' ) {
			resolved.push( { ...item, color: 'comparison' } );
		} else if ( slot < SLOTS ) {
			slot += 1;
			resolved.push( { ...item, color: String( slot ) } );
		} else {
			folded.push( item.id );
		}
	}
	if ( ! folded.length ) {
		return { series: resolved, data };
	}
	resolved.push( { id: OTHER_ID, label: otherLabel, color: 'other' } );
	return {
		series: resolved,
		data: data.map( ( datum ) => {
			const values = folded
				.map( ( id ) => valueOf( datum, id ) )
				.filter( ( value ): value is number => value !== null );
			return {
				...datum,
				[ OTHER_ID ]: values.length
					? values.reduce( ( sum, value ) => sum + value, 0 )
					: null,
			};
		} ),
	};
}

const DATE_ONLY = /^\d{4}-\d{2}-\d{2}$/;

/** "2 Nov": dates in the site's locale and time zone; other strings as given. */
export function defaultXFormat( adapter: DateAdapter ) {
	return ( value: Date | string ): string => {
		if ( value instanceof Date ) {
			return new Intl.DateTimeFormat( adapter.locale, {
				day: 'numeric',
				month: 'short',
				timeZone: adapter.timeZone,
			} ).format( value );
		}
		if ( DATE_ONLY.test( value ) ) {
			// A calendar date: no time-zone shift.
			return new Intl.DateTimeFormat( adapter.locale, {
				day: 'numeric',
				month: 'short',
				timeZone: 'UTC',
			} ).format( new Date( `${ value }T00:00:00Z` ) );
		}
		return value;
	};
}

export function defaultYFormat( adapter: DateAdapter ) {
	const format = new Intl.NumberFormat( adapter.locale );
	return ( value: number ): string => format.format( value );
}

/** Axis ticks: "60K" for large numbers. */
export function tickFormat( adapter: DateAdapter ) {
	const compact = new Intl.NumberFormat( adapter.locale, {
		notation: 'compact',
		maximumFractionDigits: 1,
	} );
	return ( value: number ): string => compact.format( value );
}

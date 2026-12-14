/**
 * Stat, StatGroup and Delta (components/stat.md): one number that matters, its label
 * and its change.
 *
 * - `StatGroup` is a `dl` strip; each Stat is a `div` of `dt` (label) and `dd` (value,
 *   change). A Stat on its own is its own `dl`.
 * - `Delta` shows ▲/▼ with a sign and reads in words ("up 12% vs previous 28 days");
 *   the arrow is `aria-hidden` and direction never relies on colour (TC-DS-008f).
 *   `lowerIsBetter` turns a fall green.
 * - `href` makes the label a link stretched over the tile, so the tile is one tab stop.
 * - The `inline` look ("Score 74 · Good" in a card header) is the class
 *   `eo-stat--inline` until stat.md names a prop for it.
 */
import { createContext, forwardRef, useContext } from 'react';
import type { CSSProperties, HTMLAttributes, ReactNode, Ref } from 'react';
import { cx } from '../../internal/cx';
import { useOrbit } from '../../provider/OrbitProvider';
import { formatMessage } from '../../provider/messages';
import { Skeleton } from '../../primitives/Skeleton';
import { IconTile } from '../../primitives/IconTile';
import type { TileTint } from '../../primitives/IconTile';
import { IconArrowDown, IconArrowUp, iconDefaults } from '../../icons';
import type { OrbitIcon } from '../../icons';
import './Stat.css';

export interface StatProps
	extends Omit< HTMLAttributes< HTMLElement >, 'children' > {
	label: string;
	/** Numbers are formatted for the site locale; strings ("2m 14s", "—") as given. */
	value: number | string;
	/** "min", "%". */
	unit?: string;
	/** Change as a fraction (0.12 = 12%), or an amount when `deltaMode="value"`. */
	delta?: number;
	deltaMode?: 'percent' | 'value';
	/** "vs previous 28 days". */
	comparison?: string;
	lowerIsBetter?: boolean;
	/** A small trend line under the change (decorative; the delta describes it). */
	sparkline?: number[];
	/** Makes the tile a link to its report. */
	href?: string;
	/** Skeletons for value and change; the label stays. */
	loading?: boolean;
	/** An icon in a pastel tile beside the label (R869). */
	icon?: OrbitIcon;
	/** The tile's tint; it also colours the number with the tint's ink (R869). */
	tint?: TileTint;
	/** Appended to `eo-stat`; the ref is forwarded. */
	className?: string;
}

export interface DeltaProps
	extends Omit< HTMLAttributes< HTMLSpanElement >, 'children' > {
	/** Fraction (0.12 = 12%) or amount (`mode="value"`). */
	value: number;
	mode?: 'percent' | 'value';
	lowerIsBetter?: boolean;
	/** Joins the spoken text: "up 12% vs previous 28 days". */
	comparison?: string;
}

export interface StatGroupProps extends HTMLAttributes< HTMLDListElement > {
	children?: ReactNode;
}

const InGroup = createContext( false );

export const Delta = forwardRef< HTMLSpanElement, DeltaProps >( function Delta(
	{
		value,
		mode = 'percent',
		lowerIsBetter = false,
		comparison,
		className,
		...rest
	},
	ref
) {
	const { messages, dateAdapter } = useOrbit();
	const format = ( number: number, signDisplay: 'exceptZero' | 'never' ) =>
		new Intl.NumberFormat( dateAdapter.locale, {
			style: mode === 'percent' ? 'percent' : 'decimal',
			maximumFractionDigits: mode === 'percent' ? 1 : 2,
			signDisplay,
		} ).format( number );
	const direction = Math.sign( value );
	let tone = 'flat';
	if ( direction !== 0 ) {
		tone = direction > 0 !== lowerIsBetter ? 'good' : 'bad';
	}
	let words = messages.deltaFlat;
	if ( direction > 0 ) {
		words = formatMessage( messages.deltaUp, {
			value: format( value, 'never' ),
		} );
	} else if ( direction < 0 ) {
		words = formatMessage( messages.deltaDown, {
			value: format( value, 'never' ),
		} );
	}
	let Arrow: OrbitIcon | null = null;
	if ( direction > 0 ) {
		Arrow = IconArrowUp;
	} else if ( direction < 0 ) {
		Arrow = IconArrowDown;
	}
	return (
		<span
			ref={ ref }
			className={ cx( 'eo-delta', `eo-delta--${ tone }`, className ) }
			{ ...rest }
		>
			<span className="eo-delta__value" aria-hidden="true">
				{ Arrow && (
					<Arrow
						{ ...iconDefaults }
						size={ 12 }
						strokeWidth={ 2.25 }
						className="eo-delta__arrow"
					/>
				) }
				{ format( value, 'exceptZero' ) }
			</span>
			<span className="eo-visually-hidden">
				{ comparison ? `${ words } ${ comparison }` : words }
			</span>
		</span>
	);
} );

function Sparkline( { points }: { points: number[] } ) {
	if ( points.length < 2 ) {
		return null;
	}
	const min = Math.min( ...points );
	const range = Math.max( ...points ) - min || 1;
	const path = points
		.map(
			( point, index ) =>
				`${ ( index / ( points.length - 1 ) ) * 100 },${
					22 - ( ( point - min ) / range ) * 20
				}`
		)
		.join( ' ' );
	return (
		<svg
			className="eo-stat__spark"
			viewBox="0 0 100 24"
			preserveAspectRatio="none"
			aria-hidden="true"
			focusable="false"
		>
			<polyline points={ path } vectorEffect="non-scaling-stroke" />
		</svg>
	);
}

export const Stat = forwardRef< HTMLElement, StatProps >( function Stat(
	{
		label,
		value,
		unit,
		delta,
		deltaMode = 'percent',
		comparison,
		lowerIsBetter = false,
		sparkline,
		href,
		loading = false,
		icon,
		tint,
		className,
		style,
		...rest
	},
	ref
) {
	const { dateAdapter, linkComponent: Link } = useOrbit();
	const toned = tint
		? ( {
				...style,
				'--eo-stat-ink': `var(--eo-tint-${ tint }-ink)`,
		  } as CSSProperties )
		: style;
	const inGroup = useContext( InGroup );
	const Root = ( inGroup ? 'div' : 'dl' ) as 'div';
	const shown =
		typeof value === 'number'
			? new Intl.NumberFormat( dateAdapter.locale ).format( value )
			: value;
	const hasChange = delta !== undefined || !! comparison;

	return (
		<Root
			ref={ ref as Ref< HTMLDivElement > }
			className={ cx(
				'eo-stat',
				href && 'eo-stat--linked',
				loading && 'eo-stat--loading',
				tint && 'eo-stat--toned',
				icon && 'eo-stat--with-icon',
				className
			) }
			style={ toned }
			aria-busy={ loading || undefined }
			{ ...rest }
		>
			<dt className="eo-stat__label">
				{ icon && (
					<IconTile
						icon={ icon }
						tint={ tint }
						size="sm"
						className="eo-stat__icon"
					/>
				) }
				{ href ? (
					<Link href={ href } className="eo-stat__link">
						{ label }
					</Link>
				) : (
					label
				) }
			</dt>
			<dd className="eo-stat__value">
				{ loading ? (
					<Skeleton
						variant="block"
						width="60%"
						className="eo-stat__skeleton-value"
					/>
				) : (
					<>
						{ shown }
						{ unit && (
							<span className="eo-stat__unit">{ unit }</span>
						) }
					</>
				) }
			</dd>
			{ ( hasChange || loading ) && (
				<dd className="eo-stat__change">
					{ loading ? (
						<Skeleton variant="text" width="80%" />
					) : (
						<>
							{ delta !== undefined && (
								<Delta
									value={ delta }
									mode={ deltaMode }
									lowerIsBetter={ lowerIsBetter }
									comparison={ comparison }
								/>
							) }
							{ comparison && (
								<span
									className="eo-stat__comparison"
									aria-hidden={
										delta !== undefined ? true : undefined
									}
								>
									{ comparison }
								</span>
							) }
						</>
					) }
				</dd>
			) }
			{ !! sparkline?.length && ! loading && (
				<dd className="eo-stat__trend" aria-hidden="true">
					<Sparkline points={ sparkline } />
				</dd>
			) }
		</Root>
	);
} );

export const StatGroup = forwardRef< HTMLDListElement, StatGroupProps >(
	function StatGroup( { children, className, style, ...rest }, ref ) {
		const count = Math.min(
			5,
			Math.max(
				1,
				( Array.isArray( children ) ? children : [ children ] ).filter(
					Boolean
				).length
			)
		);
		return (
			<InGroup.Provider value={ true }>
				<dl
					ref={ ref }
					className={ cx( 'eo-stat-group', className ) }
					style={
						{
							...style,
							'--eo-stat-columns': count,
						} as CSSProperties
					}
					{ ...rest }
				>
					{ children }
				</dl>
			</InGroup.Provider>
		);
	}
);

/**
 * Skeleton, SkeletonText and SkeletonRows (components/skeleton.md): placeholder shapes
 * in the real layout during the first load, so nothing jumps when data arrives
 * (EO-DS-006, TC-DS-006f).
 *
 * Shapes are `aria-hidden`. With a `label` (SkeletonRows always has one, "Loading…" by
 * default) they sit in a region with `aria-busy="true"` and one visually hidden status
 * text ("Loading tasks"). Every shape in a region shares one shimmer sweep; reduced
 * motion makes them static.
 */
import { forwardRef } from 'react';
import type { CSSProperties, HTMLAttributes, ReactNode } from 'react';
import { cx } from '../../internal/cx';
import { useMessages } from '../../provider/OrbitProvider';
import './Skeleton.css';

type Length = string | number;

export interface SkeletonProps
	extends Omit< HTMLAttributes< HTMLDivElement >, 'children' > {
	variant?: 'text' | 'circle' | 'block';
	width?: Length;
	/** Per variant: text 12px, circle = width, block 72px. */
	height?: Length;
	/** Screen-reader text of the loading region, e.g. "Loading tasks". */
	label?: string;
	/** Appended to `eo-skeleton`; the ref is forwarded. */
	className?: string;
}

export interface SkeletonTextProps
	extends Omit< HTMLAttributes< HTMLDivElement >, 'children' > {
	/** Number of lines; the last of several is 60% wide. */
	lines?: number;
	width?: Length;
	label?: string;
	className?: string;
}

export interface SkeletonRowsProps
	extends Omit< HTMLAttributes< HTMLDivElement >, 'children' > {
	rows?: number;
	/** The real row height in px (52 lists, 56 tables). */
	rowHeight?: number;
	/** Defaults to `messages.loading`. */
	label?: string;
	className?: string;
}

const size = ( value: Length | undefined ) =>
	typeof value === 'number' ? `${ value }px` : value;

/** Wraps shapes in a busy region when there is a label to read. */
const Region = forwardRef<
	HTMLDivElement,
	HTMLAttributes< HTMLDivElement > & { label?: string; children: ReactNode }
>( function Region( { label, className, children, ...rest }, ref ) {
	return (
		<div
			ref={ ref }
			className={ cx( 'eo-skeleton-region', className ) }
			aria-busy="true"
			{ ...rest }
		>
			<span className="eo-visually-hidden">{ label }</span>
			{ children }
		</div>
	);
} );

/** Title widths of SkeletonRows, so rows don't look identical (40–90%). */
const ROW_WIDTHS = [ '70%', '55%', '85%', '45%', '65%' ];

export const Skeleton = forwardRef< HTMLDivElement, SkeletonProps >(
	function Skeleton(
		{ variant = 'text', width, height, label, className, style, ...rest },
		ref
	) {
		const shapeStyle: CSSProperties = {
			...( label ? {} : style ),
			inlineSize: size( width ),
			blockSize: size(
				height ?? ( variant === 'circle' ? width : undefined )
			),
		};
		const shape = (
			<div
				ref={ label ? undefined : ref }
				aria-hidden="true"
				className={ cx(
					'eo-skeleton',
					`eo-skeleton--${ variant }`,
					! label && className
				) }
				style={ shapeStyle }
				{ ...( label ? {} : rest ) }
			/>
		);
		if ( ! label ) {
			return shape;
		}
		return (
			<Region
				ref={ ref }
				label={ label }
				className={ className }
				style={ style }
				{ ...rest }
			>
				{ shape }
			</Region>
		);
	}
);

export const SkeletonText = forwardRef< HTMLDivElement, SkeletonTextProps >(
	function SkeletonText(
		{ lines = 1, width, label, className, ...rest },
		ref
	) {
		const shapes = Array.from(
			{ length: Math.max( 1, lines ) },
			( _, i ) => (
				<div
					key={ i }
					className="eo-skeleton eo-skeleton--text"
					style={ {
						inlineSize:
							lines > 1 && i === lines - 1
								? '60%'
								: size( width ),
					} }
				/>
			)
		);
		const props = {
			ref,
			className: cx( 'eo-skeleton-text', className ),
			...rest,
		};
		return label ? (
			<Region { ...props } label={ label }>
				<div aria-hidden="true">{ shapes }</div>
			</Region>
		) : (
			<div { ...props } aria-hidden="true">
				{ shapes }
			</div>
		);
	}
);

export const SkeletonRows = forwardRef< HTMLDivElement, SkeletonRowsProps >(
	function SkeletonRows(
		{ rows = 5, rowHeight = 52, label, className, ...rest },
		ref
	) {
		const messages = useMessages();
		return (
			<Region
				ref={ ref }
				label={ label ?? messages.loading }
				className={ cx( 'eo-skeleton-rows', className ) }
				{ ...rest }
			>
				<div aria-hidden="true">
					{ Array.from( { length: rows }, ( _, i ) => (
						<div
							key={ i }
							className="eo-skeleton-rows__row"
							style={ { blockSize: `${ rowHeight }px` } }
						>
							<div className="eo-skeleton eo-skeleton--circle" />
							<div className="eo-skeleton-rows__title">
								<div
									className="eo-skeleton eo-skeleton--text"
									style={ {
										inlineSize:
											ROW_WIDTHS[ i % ROW_WIDTHS.length ],
									} }
								/>
							</div>
							<div className="eo-skeleton eo-skeleton--pill" />
						</div>
					) ) }
				</div>
			</Region>
		);
	}
);

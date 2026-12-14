/**
 * DescriptionList (components/description-list.md): read-only term and value pairs on
 * an aligned grid. Native `dl`/`dt`/`dd` (TC-DS-007f); each pair sits in a `div` row,
 * which HTML allows inside `dl`.
 *
 * A missing value shows "—" with the spoken name "Not set". Loading and error values
 * are composed by the screen (`SkeletonText`, "Couldn't load" with **Try again**).
 */
import { forwardRef } from 'react';
import type { CSSProperties, HTMLAttributes, ReactNode } from 'react';
import { cx } from '../../internal/cx';
import { useMessages } from '../../provider/OrbitProvider';
import './DescriptionList.css';

export interface DescriptionListItemProps {
	term: ReactNode;
	/** Empty (`null`, `undefined`, `''`) shows "—", read as "Not set". */
	value?: ReactNode;
	/** IDs, URLs and keys in the mono font. */
	mono?: boolean;
	/** An inline action (Copy, Change): `Button size="sm" variant="tertiary"`. */
	action?: ReactNode;
}

export interface DescriptionListProps
	extends Omit< HTMLAttributes< HTMLDListElement >, 'children' > {
	/** The pairs; or use `DescriptionList.Item` children. */
	items?: DescriptionListItemProps[];
	children?: ReactNode;
	variant?: 'grid' | 'compact' | 'stacked' | 'divided';
	/** Term column width in px, for long labels (default 120, compact 88). */
	termWidth?: number;
	/** Appended to `eo-dl`; the ref is forwarded to the `dl`. */
	className?: string;
}

const isEmpty = ( value: ReactNode ) =>
	value === undefined || value === null || value === '' || value === false;

function Item( {
	term,
	value,
	mono = false,
	action,
}: DescriptionListItemProps ) {
	const messages = useMessages();
	return (
		<div className="eo-dl__row">
			<dt className="eo-dl__term">{ term }</dt>
			<dd
				className={ cx( 'eo-dl__value', mono && 'eo-dl__value--mono' ) }
			>
				{ isEmpty( value ) ? (
					<span className="eo-dl__empty">
						<span aria-hidden="true">—</span>
						<span className="eo-visually-hidden">
							{ messages.notSet }
						</span>
					</span>
				) : (
					value
				) }
				{ action && <span className="eo-dl__action">{ action }</span> }
			</dd>
		</div>
	);
}

const List = forwardRef< HTMLDListElement, DescriptionListProps >(
	function DescriptionList(
		{
			items,
			children,
			variant = 'grid',
			termWidth,
			className,
			style,
			...rest
		},
		ref
	) {
		return (
			<dl
				ref={ ref }
				className={ cx( 'eo-dl', `eo-dl--${ variant }`, className ) }
				style={
					termWidth
						? ( {
								...style,
								'--eo-dl-term': `${ termWidth }px`,
						  } as CSSProperties )
						: style
				}
				{ ...rest }
			>
				{ items?.map( ( item, index ) => (
					<Item key={ index } { ...item } />
				) ) }
				{ children }
			</dl>
		);
	}
);

/** `DescriptionList` with its `DescriptionList.Item` part. */
export const DescriptionList = Object.assign( List, { Item } );

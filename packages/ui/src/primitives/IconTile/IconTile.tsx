/**
 * IconTile (components/icon-tile.md, R869): a soft pastel tile with a deeper icon of the
 * same hue, from the product family's eight tints. It says what kind of thing a row,
 * card or section is at a glance (a notification type, a settings section, a module, a
 * file type). Decorative by default: the words beside it name the thing. With `label`
 * it becomes an image with that name.
 */
import { forwardRef } from 'react';
import type { HTMLAttributes } from 'react';
import type { OrbitIcon } from '../../icons';
import { cx } from '../../internal/cx';
import './IconTile.css';

/** The eight tints, in their fixed order (tokens `color.tint-*`). */
export const TILE_TINTS = [
	'sky',
	'mint',
	'lilac',
	'pink',
	'peach',
	'yellow',
	'lime',
	'teal',
] as const;
export type TileTint = ( typeof TILE_TINTS )[ number ];

export type IconTileSize = 'sm' | 'md' | 'lg';

/** Tile edge and icon size in px for each size (24, 32, 44). */
const ICON_SIZE: Record< IconTileSize, number > = { sm: 14, md: 17, lg: 22 };

export interface IconTileProps
	extends Omit< HTMLAttributes< HTMLSpanElement >, 'children' > {
	/** An Orbit UI icon (`IconCalendar` …). */
	icon: OrbitIcon;
	tint?: TileTint;
	/** 24px (`sm`), 32px (`md`) or 44px (`lg`). */
	size?: IconTileSize;
	/** The tile's name when nothing beside it says it; otherwise it is hidden from readers. */
	label?: string;
	/** Appended to `eo-icon-tile`; the ref is forwarded to the `span`. */
	className?: string;
}

export const IconTile = forwardRef< HTMLSpanElement, IconTileProps >(
	function IconTile(
		{ icon: Icon, tint = 'lilac', size = 'md', label, className, ...rest },
		ref
	) {
		return (
			<span
				ref={ ref }
				className={ cx(
					'eo-icon-tile',
					`eo-icon-tile--${ tint }`,
					`eo-icon-tile--${ size }`,
					className
				) }
				{ ...( label
					? { role: 'img', 'aria-label': label }
					: { 'aria-hidden': true } ) }
				{ ...rest }
			>
				<Icon
					size={ ICON_SIZE[ size ] }
					strokeWidth={ size === 'sm' ? 2 : 1.75 }
					aria-hidden
				/>
			</span>
		);
	}
);

/**
 * A stable tint for a key (a slug or ID), for things without a fixed tint of their own.
 *
 * @param seed The key.
 * @return One of the eight tints.
 */
export function tileTint( seed: string | number ): TileTint {
	let value = 0;
	for ( const char of String( seed ) ) {
		value = ( value * 31 + ( char.codePointAt( 0 ) ?? 0 ) ) % 2147483647;
	}
	return TILE_TINTS[ value % TILE_TINTS.length ];
}

/**
 * The top row of a ruled numbered cell (ruled-cells.scss, R869): the pastel tile and the
 * cell's number. Both are decorative; the cell's own words name it.
 */
import { IconTile } from '@editorialorbit/ui';
import './ruled-cells.scss';

/**
 * @param {Object}   props
 * @param {Function} props.icon  Orbit UI icon.
 * @param {string}   props.tint  Tile tint.
 * @param {number}   props.index 1-based position.
 */
export function CellTop( { icon, tint, index } ) {
	return (
		<span className="eo-ruled-cell__top">
			<IconTile icon={ icon } tint={ tint } size="md" />
			<span className="eo-ruled-cell__index" aria-hidden="true">
				{ String( index ).padStart( 2, '0' ) }
			</span>
		</span>
	);
}

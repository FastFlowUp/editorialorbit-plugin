import { render } from '@testing-library/react';
import { IconTile, TILE_TINTS, tileTint } from './IconTile';
import { IconCalendar } from '../../icons';

describe( 'IconTile', () => {
	it( 'is decorative by default, with its tint and size classes', () => {
		const { container } = render(
			<IconTile icon={ IconCalendar } tint="mint" size="lg" />
		);
		const tile = container.firstElementChild as HTMLElement;
		expect( tile ).toHaveClass(
			'eo-icon-tile',
			'eo-icon-tile--mint',
			'eo-icon-tile--lg'
		);
		expect( tile ).toHaveAttribute( 'aria-hidden', 'true' );
		expect( tile.querySelector( 'svg' ) ).not.toBeNull();
	} );

	it( 'is an image with a name when labelled', () => {
		const { getByRole } = render(
			<IconTile icon={ IconCalendar } label="Calendar" />
		);
		expect( getByRole( 'img', { name: 'Calendar' } ) ).toHaveClass(
			'eo-icon-tile--lilac',
			'eo-icon-tile--md'
		);
	} );

	it( 'gives every key a stable tint from the eight', () => {
		expect( tileTint( 'reports' ) ).toBe( tileTint( 'reports' ) );
		expect( TILE_TINTS ).toContain( tileTint( 42 ) );
	} );
} );

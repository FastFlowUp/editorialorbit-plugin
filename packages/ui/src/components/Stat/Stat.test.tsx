/**
 * Stat, StatGroup and Delta (components/stat.md).
 *
 * @covers TC-DS-008f Stat: the delta shows an up/down arrow icon and a sign, reads in words, and a linked tile opens with Enter
 */
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { Delta, Stat, StatGroup } from './Stat';
import { OrbitProvider } from '../../provider/OrbitProvider';
import { createIntlDateAdapter } from '../../provider/dateAdapter';
import { renderOrbit } from '../../../tests/utils/render';

const en = createIntlDateAdapter( { locale: 'en-GB', timeZone: 'UTC' } );

describe( 'Stat', () => {
	it( 'shows an up arrow icon with a sign and reads the change in words (TC-DS-008f)', () => {
		const { container } = renderOrbit(
			<OrbitProvider dateAdapter={ en }>
				<Stat
					label="Page views"
					value={ 48210 }
					delta={ 0.12 }
					comparison="vs previous 28 days"
				/>
			</OrbitProvider>
		);
		expect( container.querySelector( 'dl.eo-stat dt' ) ).toHaveTextContent(
			'Page views'
		);
		expect(
			container.querySelector( '.eo-stat__value' )
		).toHaveTextContent( '48,210' );
		const delta = container.querySelector( '.eo-delta' )!;
		expect( delta ).toHaveClass( 'eo-delta--good' );
		const shown = delta.querySelector( '.eo-delta__value' )!;
		expect( shown ).toHaveAttribute( 'aria-hidden', 'true' );
		expect( shown.querySelector( 'svg.lucide-arrow-up' ) ).not.toBeNull();
		expect( shown ).toHaveTextContent( /^\+12%$/ );
		expect( screen.getByText( 'up 12% vs previous 28 days' ) ).toHaveClass(
			'eo-visually-hidden'
		);
	} );

	it( 'shows a down arrow icon with a minus sign, and a fall in green when lower is better', () => {
		const { container } = renderOrbit(
			<OrbitProvider dateAdapter={ en }>
				<Delta value={ -0.04 } />
				<Delta value={ -0.15 } lowerIsBetter />
				<Delta value={ 0 } />
			</OrbitProvider>
		);
		const [ down, better, flat ] =
			container.querySelectorAll( '.eo-delta' );
		expect( down ).toHaveClass( 'eo-delta--bad' );
		expect( down.querySelector( 'svg.lucide-arrow-down' ) ).not.toBeNull();
		expect( down ).toHaveTextContent( /-4%/ );
		expect( down ).toHaveTextContent( 'down 4%' );
		expect( better ).toHaveClass( 'eo-delta--good' );
		expect( flat ).toHaveClass( 'eo-delta--flat' );
		expect( flat ).toHaveTextContent( 'no change' );
	} );

	it( 'lays tiles out as one dl in a StatGroup', () => {
		const { container } = renderOrbit(
			<StatGroup>
				<Stat label="Page views" value={ 1 } />
				<Stat label="Visitors" value={ 2 } />
			</StatGroup>
		);
		expect( container.querySelectorAll( 'dl' ) ).toHaveLength( 1 );
		expect( container.querySelectorAll( 'dl > div.eo-stat' ) ).toHaveLength(
			2
		);
	} );

	it( 'makes a linked tile one tab stop that opens with Enter', async () => {
		const user = userEvent.setup();
		const onClick = jest.fn( ( event: MouseEvent ) =>
			event.preventDefault()
		);
		renderOrbit(
			<Stat
				label="Page views"
				value={ 3 }
				href="#views"
				onClick={ undefined }
			/>
		);
		const link = screen.getByRole( 'link', { name: 'Page views' } );
		link.addEventListener( 'click', onClick );
		await user.tab();
		expect( link ).toHaveFocus();
		await user.keyboard( '{Enter}' );
		expect( onClick ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'keeps the label and swaps value and change for skeletons while loading', () => {
		const { container } = renderOrbit(
			<Stat label="Goals" value={ 0 } loading />
		);
		expect( container.querySelector( 'dt' ) ).toHaveTextContent( 'Goals' );
		expect( container.querySelectorAll( '.eo-skeleton' ) ).toHaveLength(
			2
		);
		expect( container.querySelector( '.eo-stat' ) ).toHaveAttribute(
			'aria-busy',
			'true'
		);
	} );
} );

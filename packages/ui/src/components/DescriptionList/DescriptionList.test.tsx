/**
 * DescriptionList (components/description-list.md).
 *
 * @covers TC-DS-007f DescriptionList uses dl, dt and dd
 */
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { DescriptionList } from './DescriptionList';
import { Button } from '../../primitives/Button';
import { renderOrbit } from '../../../tests/utils/render';

describe( 'DescriptionList', () => {
	it( 'renders terms and values as dl, dt and dd (TC-DS-007f)', () => {
		const { container } = renderOrbit(
			<DescriptionList
				items={ [
					{ term: 'Owner', value: 'Maya Chen' },
					{ term: 'Due', value: 'Thu 12 Nov' },
				] }
			/>
		);
		const list = container.querySelector( 'dl.eo-dl' )!;
		expect( list.querySelectorAll( 'dt' ) ).toHaveLength( 2 );
		expect( list.querySelectorAll( 'dd' ) ).toHaveLength( 2 );
		expect( list.querySelector( 'dt' ) ).toHaveTextContent( 'Owner' );
		expect( list.querySelector( 'dd' ) ).toHaveTextContent( 'Maya Chen' );
		expect( screen.getAllByRole( 'term' ) ).toHaveLength( 2 );
		expect( screen.getAllByRole( 'definition' ) ).toHaveLength( 2 );
	} );

	it( 'shows "—" read as "Not set" for a missing value', () => {
		renderOrbit(
			<DescriptionList items={ [ { term: 'Labels', value: null } ] } />
		);
		const value = screen.getByRole( 'definition' );
		expect( value ).toHaveTextContent( '—Not set' );
		expect( screen.getByText( '—' ) ).toHaveAttribute(
			'aria-hidden',
			'true'
		);
	} );

	it( 'supports Item children, mono values, a term width and inline actions in the tab order', async () => {
		const user = userEvent.setup();
		const onCopy = jest.fn();
		const { container } = renderOrbit(
			<DescriptionList variant="compact" termWidth={ 160 }>
				<DescriptionList.Item
					term="Feed address"
					value="https://lumen.com/feed"
					mono
					action={
						<Button size="sm" variant="tertiary" onClick={ onCopy }>
							Copy
						</Button>
					}
				/>
			</DescriptionList>
		);
		const list = container.querySelector< HTMLElement >( 'dl' )!;
		expect( list ).toHaveClass( 'eo-dl--compact' );
		expect( list.style.getPropertyValue( '--eo-dl-term' ) ).toBe( '160px' );
		expect(
			container.querySelector( '.eo-dl__value--mono' )
		).not.toBeNull();
		await user.tab();
		expect( screen.getByRole( 'button', { name: 'Copy' } ) ).toHaveFocus();
		await user.keyboard( '{Enter}' );
		expect( onCopy ).toHaveBeenCalledTimes( 1 );
	} );
} );

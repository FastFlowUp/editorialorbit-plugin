/**
 * Card (components/card.md).
 */
import { screen } from '@testing-library/react';
import { Card, CardBody } from './Card';
import { renderOrbit } from '../../../tests/utils/render';

describe( 'Card', () => {
	it( 'is a section labelled by its heading', () => {
		renderOrbit(
			<Card title="Where to publish">
				<CardBody>This site</CardBody>
			</Card>
		);
		const region = screen.getByRole( 'region', {
			name: 'Where to publish',
		} );
		expect( region.tagName ).toBe( 'SECTION' );
		expect(
			screen.getByRole( 'heading', {
				level: 3,
				name: 'Where to publish',
			} )
		).toBeInTheDocument();
	} );

	it( 'gives an interactive card one real link on its title', () => {
		renderOrbit(
			<Card variant="interactive" title="Launch week" href="#launch">
				<CardBody>3 of 8 published</CardBody>
			</Card>
		);
		const links = screen.getAllByRole( 'link' );
		expect( links ).toHaveLength( 1 );
		expect( links[ 0 ] ).toHaveAccessibleName( 'Launch week' );
		expect( links[ 0 ] ).toHaveAttribute( 'href', '#launch' );
	} );

	it( 'shows skeleton lines with aria-busy while busy, keeping the header', () => {
		renderOrbit(
			<Card title="Campaign health" busy>
				<CardBody>5 on track</CardBody>
			</Card>
		);
		expect( screen.getByRole( 'region' ) ).toHaveAttribute(
			'aria-busy',
			'true'
		);
		expect( screen.queryByText( '5 on track' ) ).not.toBeInTheDocument();
		expect( screen.getByText( 'Campaign health' ) ).toBeInTheDocument();
	} );
} );

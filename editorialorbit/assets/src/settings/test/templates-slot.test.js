/*
 * Settings › Templates slot (M1-T110, SCR-PLAN-14): the campaign and task templates show
 * above the Brief templates, and "New brief template" turns secondary so the page keeps one
 * primary button. Until the templates bundle registers, only the Brief templates show.
 *
 * @covers TC-PLAN-029c (unit part) Settings › Templates holds campaign and task templates
 *         beside the Brief templates.
 */
// eslint-disable-next-line import/no-extraneous-dependencies
import { act, render, screen } from '@testing-library/react';
import TemplatesSection from '../sections/TemplatesSection';
import { registerTemplates } from '../slots';

jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock( '../context', () => ( {
	useSettings: () => ( { api: 'api', boot: { restRoot: '/x' } } ),
} ) );
jest.mock( '../sections/BriefTemplatesSection', () => ( {
	__esModule: true,
	default: ( { secondaryNew } ) => (
		<p>{ secondaryNew ? 'brief (secondary)' : 'brief (primary)' }</p>
	),
} ) );

it( 'shows only Brief templates until the templates card is registered', () => {
	render( <TemplatesSection /> );
	expect( screen.getByText( 'brief (primary)' ) ).toBeTruthy();

	act( () => {
		expect(
			registerTemplates( ( { api } ) => <p>pro card { api }</p> )
		).toBe( true );
	} );
	expect( screen.getByText( 'pro card api' ) ).toBeTruthy();
	expect( screen.getByText( 'brief (secondary)' ) ).toBeTruthy();
} );

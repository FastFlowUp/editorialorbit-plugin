/*
 * A connected site's Settings › General (R946): only the Related posts and Updated date cards.
 *
 * @covers TC-SET-001m (unit part) a connected site shows only Related posts and Updated date.
 */
// eslint-disable-next-line import/no-extraneous-dependencies
import { render, screen } from '@testing-library/react';
import GeneralSection from '../sections/GeneralSection';

let mockBoot = {};

jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock(
	'@editorialorbit/ui',
	() => new Proxy( {}, { get: () => () => null } ),
	{ virtual: true }
);
jest.mock( '../context', () => ( {
	useSettings: () => ( { api: jest.fn(), boot: mockBoot } ),
} ) );
jest.mock( '../sections/ArticlesCards', () => ( {
	ArticlesCards: () => <div>Related posts and Updated date</div>,
} ) );
jest.mock( '../sections/form-group', () => ( {
	FormGroup: ( { children } ) => (
		<div data-testid="general-form">{ children }</div>
	),
} ) );
jest.mock( '../useSettingsForm', () => ( {
	useSettingsForm: () => ( { status: 'error', loadError: 'main form' } ),
} ) );

describe( 'GeneralSection on a connected site', () => {
	it( 'shows only the Related posts and Updated date cards', () => {
		mockBoot = { settings: { connected: true } };
		render( <GeneralSection /> );
		expect(
			screen.getByText( 'Related posts and Updated date' )
		).toBeTruthy();
		expect(
			screen.getByText(
				'This site gets its other settings from its main site.'
			)
		).toBeTruthy();
	} );

	it( 'loads the whole General form on a main site', () => {
		mockBoot = { settings: { connected: false } };
		render( <GeneralSection /> );
		expect( screen.getByTestId( 'general-form' ) ).toBeTruthy();
		expect(
			screen.queryByText(
				'This site gets its other settings from its main site.'
			)
		).toBeNull();
	} );
} );

/*
 * This site (the `site_mode` step, EO-HUB-007, ADR-024).
 *
 * @covers TC-HUB-007g (unit part) "This is the main site" saves `main` and the wizard carries on.
 * @covers TC-HUB-007h (unit part) "Connect this site to a main site" saves `connected` and opens Settings › Main site.
 */
jest.mock(
	'@editorialorbit/ui',
	() => ( {
		RadioGroup: ( { label, options, value, onChange } ) => (
			<fieldset>
				<legend>{ label }</legend>
				{ options.map( ( option ) => (
					// eslint-disable-next-line jsx-a11y/label-has-associated-control -- the input is inside.
					<label key={ option.value }>
						<input
							type="radio"
							value={ option.value }
							checked={ value === option.value }
							onChange={ () => onChange( option.value ) }
						/>
						{ option.label }
					</label>
				) ) }
			</fieldset>
		),
	} ),
	{ virtual: true }
);

// A dev dependency of the workspace root, shared by every package's tests.
// eslint-disable-next-line import/no-extraneous-dependencies
import { render, screen } from '@testing-library/react';
import { screenSteps, nextKey, WELCOME } from '../flow';
import {
	CONNECTED,
	MAIN,
	SiteModeStep,
	saveSiteMode,
	siteModeOptions,
} from '../steps/SiteModeStep';

describe( 'site mode step', () => {
	it( 'offers the main site and a connected site', () => {
		const saveRef = { current: null };
		render(
			<SiteModeStep
				api={ jest.fn() }
				headingRef={ { current: null } }
				saveRef={ saveRef }
			/>
		);
		expect(
			screen.getByRole( 'heading', {
				name: 'How will you use EditorialOrbit on this site?',
			} )
		).toBeTruthy();
		expect(
			screen.getByRole( 'radio', { name: /This is the main site/ } )
		).toBeTruthy();
		expect(
			screen.getByRole( 'radio', {
				name: /Connect this site to a main site/,
			} )
		).toBeTruthy();
		expect( typeof saveRef.current ).toBe( 'function' );
		expect( siteModeOptions().map( ( option ) => option.value ) ).toEqual( [
			MAIN,
			CONNECTED,
		] );
	} );

	it( 'saves the main site and carries on', async () => {
		const api = jest.fn().mockResolvedValue( { current: 'modules' } );
		const navigate = jest.fn();
		const state = await saveSiteMode( api, MAIN, navigate );
		expect( api ).toHaveBeenCalledWith( '/onboarding/steps/site_mode', {
			method: 'POST',
			data: { status: 'done', mode: MAIN },
		} );
		expect( state ).toEqual( { current: 'modules' } );
		expect( navigate ).not.toHaveBeenCalled();
	} );

	it( 'sends a connected site to Settings › Main site', async () => {
		const redirect =
			'https://example.org/wp-admin/admin.php?page=eorb-main-site';
		const api = jest.fn().mockResolvedValue( { redirect } );
		const navigate = jest.fn();
		saveSiteMode( api, CONNECTED, navigate );
		await Promise.resolve();
		await Promise.resolve();
		expect( api.mock.calls[ 0 ][ 1 ].data ).toEqual( {
			status: 'done',
			mode: CONNECTED,
		} );
		expect( navigate ).toHaveBeenCalledWith( redirect );
	} );

	it( 'asks first, and only admins who can manage the site see it', () => {
		const steps = ( available ) =>
			screenSteps( {
				steps: [
					{
						key: 'site_mode',
						done: false,
						skipped: false,
						available,
					},
					{
						key: 'modules',
						done: false,
						skipped: false,
						available: true,
					},
				],
			} );
		expect( steps( true ).map( ( step ) => step.key ) ).toEqual( [
			WELCOME,
			'site_mode',
			'modules',
		] );
		expect( nextKey( steps( true ), WELCOME ) ).toBe( 'site_mode' );
		expect( steps( false ).map( ( step ) => step.key ) ).toEqual( [
			WELCOME,
			'modules',
		] );
	} );
} );

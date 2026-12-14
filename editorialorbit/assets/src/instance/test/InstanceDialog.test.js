/*
 * "What is this site?" (M2-T52, SCR-CORE-07, EO-CORE-019).
 *
 * @covers TC-CORE-019 (unit part) recorded and current addresses, paused counts, two choices
 *         with none selected, the primary disabled until a choice, "Use it as a staging site"
 *         ticked when the current environment isn't production.
 * @covers TC-CORE-019d (unit part) "7 scheduled tasks won't publish on this copy" is listed
 *         before confirming.
 * @covers TC-CORE-019j (unit part) the warning when choosing the new home on a staging site.
 * @covers TC-CORE-019n (unit part) the primary label follows the choice.
 */
jest.mock(
	'@editorialorbit/ui',
	() => {
		const { createContext, useContext } = require( '@wordpress/element' );
		const Group = createContext( { value: '', onChange: () => {} } );
		return {
			Banner: ( { children } ) => <div role="note">{ children }</div>,
			Checkbox: ( { checked, onChange, label, disabled } ) => (
				<input
					type="checkbox"
					aria-label={ label }
					checked={ checked }
					disabled={ disabled }
					onChange={ ( event ) => onChange( event.target.checked ) }
				/>
			),
			DescriptionList: ( { items } ) => (
				<dl>
					{ items.map( ( item ) => (
						<div key={ item.term }>
							<dt>{ item.term }</dt>
							<dd>{ item.value }</dd>
						</div>
					) ) }
				</dl>
			),
			Dialog: ( { open, title, primaryAction, children } ) =>
				open ? (
					<div role="dialog" aria-label={ title }>
						{ children }
						<button
							type="button"
							aria-disabled={
								primaryAction.disabledReason
									? 'true'
									: undefined
							}
							onClick={ () =>
								! primaryAction.disabledReason &&
								primaryAction.onAction()
							}
						>
							{ primaryAction.label }
						</button>
					</div>
				) : null,
			RadioGroup: ( { value, onChange, children } ) => (
				<div role="radiogroup">
					<Group.Provider value={ { value, onChange } }>
						{ children }
					</Group.Provider>
				</div>
			),
			Radio: ( { value, label, description } ) => {
				const group = useContext( Group );
				return (
					<div>
						<input
							type="radio"
							aria-label={ label }
							checked={ group.value === value }
							onChange={ () => group.onChange( value ) }
						/>
						<span>{ description }</span>
					</div>
				);
			},
			Skeleton: () => <span>Loading</span>,
		};
	},
	{ virtual: true }
);

// eslint-disable-next-line import/no-extraneous-dependencies
import { fireEvent, render, screen } from '@testing-library/react';
import {
	InstanceDialog,
	consequences,
	host,
	primaryLabel,
} from '../InstanceDialog';
import { pausedSummary } from '../words';

const instance = {
	url: 'https://lumen.com',
	environment: 'production',
	current: { url: 'https://staging.lumen.com', environment: 'staging' },
	safe_mode: {
		on: true,
		held: { scheduled_tasks: 7, connected_sites: 2, emails: 2, jobs: 0 },
	},
};

describe( 'InstanceDialog', () => {
	it( 'shows the addresses, the paused work and two choices, none selected', () => {
		render(
			<InstanceDialog
				open
				onOpenChange={ () => {} }
				instance={ instance }
				failed={ false }
				onChoose={ jest.fn() }
			/>
		);

		expect(
			screen.getByRole( 'dialog', { name: 'What is this site?' } )
		).toBeTruthy();
		expect( screen.getByText( 'lumen.com · Production' ) ).toBeTruthy();
		expect(
			screen.getByText( 'staging.lumen.com · Staging' )
		).toBeTruthy();
		expect(
			screen.getByText(
				'Paused now: 7 scheduled tasks · 2 connected sites · 2 emails'
			)
		).toBeTruthy();
		const radios = screen.getAllByRole( 'radio' );
		expect( radios ).toHaveLength( 2 );
		radios.forEach( ( radio ) => expect( radio.checked ).toBe( false ) );
		expect(
			screen
				.getByRole( 'button', { name: 'Mark as a copy' } )
				.getAttribute( 'aria-disabled' )
		).toBe( 'true' );
		expect(
			screen.getByRole( 'checkbox', { name: 'Use it as a staging site' } )
				.checked
		).toBe( true );
		expect(
			screen.getByText( "7 scheduled tasks won't publish on this copy." )
		).toBeTruthy();
	} );

	it( 'confirms a copy with the staging choice in one save', () => {
		const onChoose = jest.fn( () => Promise.resolve() );
		render(
			<InstanceDialog
				open
				onOpenChange={ () => {} }
				instance={ instance }
				failed={ false }
				onChoose={ onChoose }
			/>
		);

		fireEvent.click( screen.getAllByRole( 'radio' )[ 0 ] );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Mark as a copy' } )
		);

		expect( onChoose ).toHaveBeenCalledWith( 'copy', true );
	} );

	it( 'names the new home, warns on a staging site and asks sites to approve', () => {
		const onChoose = jest.fn( () => Promise.resolve() );
		render(
			<InstanceDialog
				open
				onOpenChange={ () => {} }
				instance={ instance }
				failed={ false }
				onChoose={ onChoose }
			/>
		);

		fireEvent.click( screen.getAllByRole( 'radio' )[ 1 ] );

		expect(
			screen.getByText(
				"This site says it's a staging site. If it's really your new home, set WP_ENVIRONMENT_TYPE to production first."
			)
		).toBeTruthy();
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Make this the new home' } )
		);
		expect( onChoose ).toHaveBeenCalledWith( 'moved', false );
	} );

	it( 'says when the details could not load', () => {
		render(
			<InstanceDialog
				open
				onOpenChange={ () => {} }
				instance={ null }
				failed
				onChoose={ jest.fn() }
			/>
		);

		expect(
			screen.getByText( "Couldn't load the details. Reload the page." )
		).toBeTruthy();
	} );
} );

describe( 'words', () => {
	it( 'follows the choice', () => {
		expect( primaryLabel( null ) ).toBe( 'Mark as a copy' );
		expect( primaryLabel( 'copy' ) ).toBe( 'Mark as a copy' );
		expect( primaryLabel( 'moved' ) ).toBe( 'Make this the new home' );
	} );

	it( 'lists consequences without technical words', () => {
		const lines = [
			...consequences( 'copy', instance ),
			...consequences( 'moved', instance ),
		].join( ' ' );
		expect( lines ).toContain(
			'Your 2 connected sites will be asked to approve the new address.'
		);
		expect( lines ).not.toMatch( /safe mode|install id|pairing|URL/i );
	} );

	it( 'summarises paused work and plain hosts', () => {
		expect( pausedSummary( null ) ).toBe( '' );
		expect(
			pausedSummary( {
				scheduled_tasks: 1,
				connected_sites: 0,
				emails: 1,
				jobs: 3,
			} )
		).toBe( '1 scheduled task · 1 email · 3 background jobs' );
		expect( host( 'https://lumen.com/news/' ) ).toBe( 'lumen.com/news' );
	} );
} );

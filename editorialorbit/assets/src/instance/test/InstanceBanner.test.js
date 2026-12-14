/*
 * The safe-mode banner (M2-T51, M2-T52, SCR-CORE-06, EO-CORE-018, EO-CORE-019).
 *
 * @covers TC-CORE-018l (unit part) the administrator's banner and button; the read-only line
 *         for other users.
 * @covers TC-CORE-018r (unit part) `role="alert"` on the first page only; a failed
 *         `GET /instance` says "Couldn't load the details. Reload the page."
 * @covers TC-CORE-019d (unit part) after "Mark as a copy" the toast and the calm copy banner
 *         with Use as staging, without a reload.
 * @covers TC-CORE-019h (unit part) "This is the new home": toast naming both addresses and the
 *         sites asked; the banner goes.
 * @covers TC-CORE-019i (unit part) a `409` closes the dialog with "There's nothing to choose."
 */
const mockShow = jest.fn();
jest.mock(
	'@editorialorbit/ui',
	() => ( {
		Banner: ( { kind, role, children, actions } ) => (
			<section data-kind={ kind } role={ role }>
				{ children }
				{ actions }
			</section>
		),
		Button: ( { children, onClick } ) => (
			<button type="button" onClick={ onClick }>
				{ children }
			</button>
		),
		DescriptionList: ( { items } ) => (
			<dl>
				{ items.map( ( item ) => (
					<dd key={ item.term }>{ item.value }</dd>
				) ) }
			</dl>
		),
		Fold: ( { title, children } ) => (
			<div>
				<span>{ title }</span>
				{ children }
			</div>
		),
		StatusPill: ( { label } ) => <span>{ label }</span>,
		useToast: () => ( { show: mockShow } ),
	} ),
	{ virtual: true }
);
jest.mock( '../InstanceDialog', () => ( {
	COPY: 'copy',
	host: ( url ) =>
		String( url || '' )
			.replace( /^[a-z]+:\/\//, '' )
			.replace( /\/+$/, '' ),
	InstanceDialog: ( { open, onChoose } ) =>
		open ? (
			<div role="dialog">
				<button
					type="button"
					onClick={ () =>
						onChoose( 'copy', false ).catch( () => {} )
					}
				>
					Mark as a copy
				</button>
				<button
					type="button"
					onClick={ () =>
						onChoose( 'moved', false ).catch( () => {} )
					}
				>
					Make this the new home
				</button>
			</div>
		) : null,
} ) );

// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render, screen } from '@testing-library/react';
import { InstanceBanner, copyText, movedMessage } from '../InstanceBanner';

const paused = {
	kind: 'paused',
	canManage: true,
	first: true,
	original: null,
	recorded: { url: 'lumen.com', environment: 'production' },
	banner: {
		kind: 'error',
		text: "This site's address changed from lumen.com to staging.lumen.com. Publishing is paused until you tell us what this site is.",
		button: 'Choose what this site is',
	},
};

const instance = {
	url: 'https://lumen.com',
	environment: 'production',
	current: { url: 'https://staging.lumen.com', environment: 'staging' },
	safe_mode: { held: { scheduled_tasks: 7, connected_sites: 2 } },
};

function calls( overrides = {} ) {
	return {
		load: jest.fn( () => Promise.resolve( instance ) ),
		markCopy: jest.fn( () =>
			Promise.resolve( {
				instance: {
					...instance,
					copy_of: { url: 'https://lumen.com' },
				},
			} )
		),
		markMoved: jest.fn( () =>
			Promise.resolve( {
				instance: { url: 'https://lumenhq.com' },
				sites_notified: 2,
			} )
		),
		useAsStaging: jest.fn( () => Promise.resolve( {} ) ),
		dismiss: jest.fn( () => Promise.resolve( {} ) ),
		...overrides,
	};
}

beforeEach( () => mockShow.mockReset() );

describe( 'InstanceBanner', () => {
	it( 'tells an administrator what happened, with one button and the paused work', async () => {
		const api = calls();
		render( <InstanceBanner data={ paused } calls={ api } /> );
		await act( async () => {} );

		const banner = screen.getByRole( 'alert' );
		expect( banner.getAttribute( 'data-kind' ) ).toBe( 'error' );
		expect( banner.textContent ).toContain( paused.banner.text );
		expect( screen.getByText( "What's paused" ) ).toBeTruthy();
		expect(
			screen.getByText( '7 scheduled tasks · 2 connected sites' )
		).toBeTruthy();
		expect( api.load ).toHaveBeenCalled();
	} );

	it( 'is a plain region on later pages', async () => {
		render(
			<InstanceBanner
				data={ { ...paused, first: false } }
				calls={ calls() }
			/>
		);
		await act( async () => {} );

		expect( screen.queryByRole( 'alert' ) ).toBeNull();
	} );

	it( 'says when the details could not load; the button still works', async () => {
		render(
			<InstanceBanner
				data={ paused }
				calls={ calls( { load: () => Promise.reject( {} ) } ) }
			/>
		);
		await act( async () => {} );

		expect(
			screen.getByText( "Couldn't load the details. Reload the page." )
		).toBeTruthy();
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', {
					name: 'Choose what this site is',
				} )
			);
		} );
		expect( screen.getByRole( 'dialog' ) ).toBeTruthy();
	} );

	it( 'shows other users the read-only line', () => {
		render(
			<InstanceBanner
				data={ {
					...paused,
					kind: 'paused_readonly',
					canManage: false,
				} }
				calls={ calls() }
			/>
		);

		expect(
			screen.getByText(
				'Publishing is paused while an administrator checks this site.'
			)
		).toBeTruthy();
		expect( screen.queryByRole( 'button' ) ).toBeNull();
	} );

	it( 'becomes the calm copy banner after "Mark as a copy"', async () => {
		render( <InstanceBanner data={ paused } calls={ calls() } /> );
		await act( async () => {} );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Choose what this site is' } )
		);
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Mark as a copy' } )
			);
		} );

		expect( mockShow ).toHaveBeenCalledWith(
			expect.objectContaining( { message: 'Marked as a copy' } )
		);
		expect(
			screen.getByText(
				'This is a copy of lumen.com. Publishing is paused.'
			)
		).toBeTruthy();
		expect(
			screen.getByRole( 'button', { name: 'Use as staging' } )
		).toBeTruthy();
	} );

	it( 'goes away after "This is the new home" with a toast', async () => {
		render( <InstanceBanner data={ paused } calls={ calls() } /> );
		await act( async () => {} );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Choose what this site is' } )
		);
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Make this the new home' } )
			);
		} );

		expect( mockShow ).toHaveBeenCalledWith(
			expect.objectContaining( {
				message:
					'lumen.com now lives at lumenhq.com. 2 sites were asked to approve it.',
			} )
		);
		expect( screen.queryByText( paused.banner.text ) ).toBeNull();
	} );

	it( 'closes with the server message when there is nothing to choose', async () => {
		const api = calls( {
			markCopy: () =>
				Promise.reject( {
					code: 'eorb_not_in_safe_mode',
					message:
						"This site is back at lumen.com. There's nothing to choose.",
				} ),
		} );
		render( <InstanceBanner data={ paused } calls={ api } /> );
		await act( async () => {} );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Choose what this site is' } )
		);
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Mark as a copy' } )
			);
		} );

		expect( mockShow ).toHaveBeenCalledWith( {
			message:
				"This site is back at lumen.com. There's nothing to choose.",
		} );
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
	} );

	it( 'sets a copy as staging and shows the restored toast once', async () => {
		const api = calls();
		render(
			<InstanceBanner
				data={ {
					...paused,
					kind: 'copy',
					original: 'lumen.com',
					restored: null,
				} }
				calls={ api }
			/>
		);
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Use as staging' } )
			);
		} );

		expect( api.useAsStaging ).toHaveBeenCalled();
		expect( mockShow ).toHaveBeenCalledWith(
			expect.objectContaining( {
				message: 'This copy is now a staging site',
			} )
		);
		expect(
			screen.getByText(
				"Staging copy of lumen.com. It won't publish to your production sites."
			)
		).toBeTruthy();
	} );

	it( 'words', () => {
		expect( copyText( 'copy', 'lumen.com' ) ).toBe(
			'This is a copy of lumen.com. Publishing is paused.'
		);
		expect( movedMessage( 'lumen.com', 'lumenhq.com', 0 ) ).toBe(
			'lumen.com now lives at lumenhq.com.'
		);
	} );
} );

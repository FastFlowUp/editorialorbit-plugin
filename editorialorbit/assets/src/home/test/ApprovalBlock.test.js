/*
 * Waiting for your approval (M1-T77, SCR-CORE-05, R48, R51e).
 *
 * @covers TC-PLAN-038b (unit part) each waiting task has inline Approve and Ask for changes,
 *         named with the task title; Approve hides the row and offers Undo with the token;
 *         Ask for changes needs a comment and sends it.
 */
// Bundled as the `wp-api-fetch` script handle; not installed for Jest.
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

// Stand-ins for Orbit UI: plain elements that keep the props the block relies on.
jest.mock(
	'@editorialorbit/ui',
	() => {
		const { forwardRef } = jest.requireActual( 'react' );
		const toast = { show: jest.fn() };
		return {
			__toast: toast,
			useToast: () => toast,
			useDateAdapter: () => ( {
				today: () => '2026-12-04',
				toLocalDate: ( iso ) => String( iso ).slice( 0, 10 ),
				weekStartsOn: 1,
			} ),
			Button: forwardRef( function Button(
				{ children, loading, variant, size, render, icon, ...rest },
				ref
			) {
				return (
					<button ref={ ref } type="button" { ...rest }>
						{ children }
					</button>
				);
			} ),
			Avatar: () => <span />,
			IconCalendar: () => <svg />,
			IconCheck: () => <svg />,
			List: ( { children } ) => <ul>{ children }</ul>,
			ListItem: ( { title, secondary, trailing, actions } ) => (
				<li>
					<span>{ title }</span>
					{ secondary }
					{ trailing }
					{ actions }
				</li>
			),
			FormField: ( { label, error, children } ) => (
				<div>
					{ label }
					{ children }
					{ error && <span role="alert">{ error }</span> }
				</div>
			),
			Textarea: ( {
				value,
				onChange,
				submitOnModEnter,
				maxRows,
				variant,
				...rest
			} ) => (
				<textarea
					value={ value }
					onChange={ ( event ) =>
						onChange( event.target.value, event )
					}
					{ ...rest }
				/>
			),
		};
	},
	{ virtual: true }
);

// A dev dependency of the workspace root, shared by every package's tests.
// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render, screen } from '@testing-library/react';
import { __toast as toast } from '@editorialorbit/ui';
import { ApprovalBlock } from '../ApprovalBlock';

const task = {
	id: 9,
	title: 'Introducing Lumen 3.0',
	display_title: 'Introducing Lumen 3.0',
	post_id: 17,
	page_url: 'http://x.test/wp-admin/admin.php?page=eorb-task&id=9',
	due_at: '2026-12-08T12:00:00Z',
	updated_at: '2026-12-04T10:00:00Z',
	author: { id: 2, name: 'Leo Martins' },
	campaign: { id: 1, title: 'Launch week', color: '#1E7FB8' },
};

const flush = () => act( () => Promise.resolve() );

function setup( overrides = {} ) {
	const calls = {
		approve: jest.fn( () =>
			Promise.resolve( { undo_token: 'tok', task: {} } )
		),
		undoApprove: jest.fn( () => Promise.resolve( {} ) ),
		requestChanges: jest.fn( () => Promise.resolve( {} ) ),
		...overrides,
	};
	const onChanged = jest.fn();
	render(
		<ApprovalBlock
			tasks={ [ task ] }
			calls={ calls }
			adminUrl="http://x.test/wp-admin/"
			onChanged={ onChanged }
		/>
	);
	return { calls, onChanged };
}

beforeEach( () => toast.show.mockClear() );

it( 'shows the row with Preview, Ask for changes and Approve named by title', () => {
	setup();
	expect(
		screen.getByRole( 'heading', { name: /Waiting for your approval/ } )
			.textContent
	).toMatch( /approval 1$/ );
	expect(
		screen.getByRole( 'link', { name: /Preview Introducing Lumen 3.0/ } )
	).toHaveProperty( 'href', 'http://x.test/?p=17&preview=true' );
	expect(
		screen.getByRole( 'button', { name: 'Approve Introducing Lumen 3.0' } )
	).toBeTruthy();
	expect(
		screen.getByRole( 'button', {
			name: 'Ask for changes on Introducing Lumen 3.0',
		} )
	).toBeTruthy();
} );

it( 'approves at once, hides the row and offers Undo with the token', async () => {
	const { calls, onChanged } = setup();
	fireEvent.click(
		screen.getByRole( 'button', { name: 'Approve Introducing Lumen 3.0' } )
	);
	await flush();
	expect( calls.approve ).toHaveBeenCalledWith( 9 );
	expect( screen.queryByText( 'Introducing Lumen 3.0' ) ).toBeNull();

	const options = toast.show.mock.calls[ 0 ][ 0 ];
	expect( options.message ).toBe( 'Approved “Introducing Lumen 3.0”' );
	await act( () => options.onUndo() );
	expect( calls.undoApprove ).toHaveBeenCalledWith( 9, 'tok' );
	expect( screen.getByText( 'Introducing Lumen 3.0' ) ).toBeTruthy();
	expect( onChanged ).toHaveBeenCalled();
} );

it( 'brings the row back with an error toast when Approve fails', async () => {
	setup( { approve: jest.fn( () => Promise.reject( new Error( 'x' ) ) ) } );
	fireEvent.click(
		screen.getByRole( 'button', { name: 'Approve Introducing Lumen 3.0' } )
	);
	await flush();
	expect( screen.getByText( 'Introducing Lumen 3.0' ) ).toBeTruthy();
	expect( toast.show ).toHaveBeenCalledWith( {
		variant: 'error',
		message: 'Couldn’t approve “Introducing Lumen 3.0”. Try again.',
	} );
} );

it( 'asks for changes with a required comment', async () => {
	const { calls } = setup();
	fireEvent.click(
		screen.getByRole( 'button', {
			name: 'Ask for changes on Introducing Lumen 3.0',
		} )
	);
	const box = screen.getByRole( 'textbox' );
	expect( document.activeElement ).toBe( box );

	fireEvent.submit( box.closest( 'form' ) );
	await flush();
	expect( screen.getByRole( 'alert' ).textContent ).toContain(
		'Say what needs to change.'
	);
	expect( calls.requestChanges ).not.toHaveBeenCalled();

	fireEvent.change( box, { target: { value: 'Add a source line.' } } );
	fireEvent.submit( box.closest( 'form' ) );
	await flush();
	expect( calls.requestChanges ).toHaveBeenCalledWith(
		9,
		'Add a source line.'
	);
	expect( toast.show ).toHaveBeenCalledWith( {
		message: 'Sent back to Leo Martins',
	} );
} );

it( 'says who submitted the task, from the approval step', () => {
	render(
		<ApprovalBlock
			tasks={ [
				{
					...task,
					run: {
						current_step: {
							id: 2,
							name: 'Approval',
							is_approval: true,
							started_at: '2026-12-04T09:00:00Z',
							submitted_by: { id: 5, name: 'Daniel Okafor' },
						},
					},
				},
			] }
			calls={ {} }
			adminUrl="http://x.test/wp-admin/"
			onChanged={ jest.fn() }
		/>
	);
	expect( screen.getByText( /Daniel Okafor/ ) ).toBeTruthy();
	expect( screen.queryByText( /Leo Martins/ ) ).toBeNull();
} );

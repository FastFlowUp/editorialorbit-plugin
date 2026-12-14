/*
 * Edit in WordPress instead and back (M1-T90, SCR-WF-07, EO-WF-031).
 *
 * @covers TC-WF-031 (unit part) the dialog requires a reason of 10–5,000 characters and says
 *         that EditorialOrbit stops updating the post while comments, suggestions and
 *         versions stay in EditorialOrbit.
 * @covers TC-WF-031g (unit part) no "type detach to confirm" field; the red button works as
 *         soon as the reason is valid.
 * @covers TC-WF-031c (unit part) no More menu item without `can.detach`.
 * @covers TC-WF-031e (unit part) the confirmation for Edit in EditorialOrbit again.
 */
jest.mock(
	'@editorialorbit/ui',
	() => ( {
		Dialog: ( { open, title, description, primaryAction, children } ) =>
			open ? (
				<div role="dialog" aria-label={ title }>
					<p>{ description }</p>
					{ children }
					<button
						type="button"
						data-tone={ primaryAction.tone || 'default' }
						aria-disabled={
							primaryAction.disabledReason ? 'true' : undefined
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
		FormField: ( { label, children } ) => (
			<div>
				<span>{ label }</span>
				{ children }
			</div>
		),
		Textarea: ( { value, onChange } ) => (
			<textarea
				value={ value }
				onChange={ ( event ) => onChange( event.target.value ) }
			/>
		),
	} ),
	{ virtual: true }
);

// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render, screen } from '@testing-library/react';
import {
	MoveBackDialog,
	MoveToWordPressDialog,
	moveAction,
	moveCalls,
	moveImpact,
	reasonProblem,
	useMoveToWordPress,
} from '../MoveToWordPress';

describe( 'reasonProblem', () => {
	it( 'needs 10 to 5,000 characters, trimmed', () => {
		expect( reasonProblem( '' ) ).not.toBe( '' );
		expect( reasonProblem( '   too short   ' ) ).not.toBe( '' );
		expect( reasonProblem( '0123456789' ) ).toBe( '' );
		expect( reasonProblem( 'a'.repeat( 5000 ) ) ).toBe( '' );
		expect( reasonProblem( 'a'.repeat( 5001 ) ) ).not.toBe( '' );
	} );
} );

describe( 'moveAction', () => {
	it( 'offers the move only with the capability and a post EditorialOrbit wrote', () => {
		const task = { post_id: 5, managed: true, detached: false };
		expect( moveAction( { ...task, can: { detach: true } } ) ).toBe(
			'detach'
		);
		expect( moveAction( { ...task, can: { detach: false } } ) ).toBe( '' );
		expect(
			moveAction( { ...task, managed: false, can: { detach: true } } )
		).toBe( '' );
		expect(
			moveAction( { ...task, detached: true, can: { detach: true } } )
		).toBe( 'reattach' );
		expect( moveAction( null ) ).toBe( '' );
	} );
} );

describe( 'moveImpact', () => {
	it( 'says what stops and what stays, never "detach"', () => {
		const text = moveImpact( 0 );
		expect( text ).toContain( 'EditorialOrbit stops updating this post' );
		expect( text ).toContain( 'suggestions and versions stay' );
		expect( text.toLowerCase() ).not.toContain( 'detach' );
		expect( moveImpact( 2 ) ).toContain( '2 other sites' );
	} );
} );

describe( 'moveCalls', () => {
	it( 'posts the reason and the confirmation', () => {
		const fetcher = jest.fn();
		const calls = moveCalls( fetcher );
		calls.detach( 9, 'Needs a custom layout.' );
		calls.reattach( 9 );
		expect( fetcher ).toHaveBeenNthCalledWith( 1, '/tasks/9/detach', {
			method: 'POST',
			data: { reason: 'Needs a custom layout.' },
		} );
		expect( fetcher ).toHaveBeenNthCalledWith( 2, '/tasks/9/reattach', {
			method: 'POST',
			data: { confirm: true },
		} );
	} );
} );

describe( 'MoveToWordPressDialog', () => {
	it( 'enables the red button as soon as the reason is valid, with no typed confirmation', () => {
		const onConfirm = jest.fn( () => Promise.resolve() );
		render(
			<MoveToWordPressDialog
				open
				onOpenChange={ () => {} }
				onConfirm={ onConfirm }
			/>
		);

		expect(
			screen.getByRole( 'dialog', {
				name: 'Edit this post in WordPress instead?',
			} )
		).toBeTruthy();
		expect( screen.getAllByRole( 'textbox' ) ).toHaveLength( 1 );
		const button = screen.getByRole( 'button', {
			name: 'Edit in WordPress instead',
		} );
		expect( button.getAttribute( 'data-tone' ) ).toBe( 'danger' );
		expect( button.getAttribute( 'aria-disabled' ) ).toBe( 'true' );

		fireEvent.click( button );
		expect( onConfirm ).not.toHaveBeenCalled();

		fireEvent.change( screen.getByRole( 'textbox' ), {
			target: { value: '  Twelve chars  ' },
		} );
		expect( button.getAttribute( 'aria-disabled' ) ).toBeNull();
		fireEvent.click( button );
		expect( onConfirm ).toHaveBeenCalledWith( 'Twelve chars' );
	} );
} );

describe( 'MoveBackDialog', () => {
	it( 'confirms Edit in EditorialOrbit again', () => {
		const onConfirm = jest.fn( () => Promise.resolve() );
		render(
			<MoveBackDialog
				open
				onOpenChange={ () => {} }
				onConfirm={ onConfirm }
			/>
		);
		expect(
			screen.getByText( /becomes the text in EditorialOrbit/ )
		).toBeTruthy();
		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Edit in EditorialOrbit again',
			} )
		);
		expect( onConfirm ).toHaveBeenCalled();
	} );
} );

describe( 'useMoveToWordPress', () => {
	function Harness( props ) {
		const move = useMoveToWordPress( props );
		return (
			<>
				{ move.items.map( ( item ) => (
					<button
						type="button"
						key={ item.id }
						onClick={ item.onSelect }
					>
						{ item.label }
					</button>
				) ) }
				{ move.dialogs }
			</>
		);
	}

	const managed = {
		id: 9,
		post_id: 90,
		managed: true,
		detached: false,
		can: { detach: true },
		targets: [],
	};

	afterEach( () => {
		window.history.replaceState( null, '', '/' );
	} );

	it( 'moves the post, says so and reloads the task', async () => {
		const api = jest.fn( () => Promise.resolve( {} ) );
		const toast = { show: jest.fn() };
		const fetchTask = jest.fn( () => Promise.resolve() );
		render(
			<Harness
				task={ managed }
				api={ api }
				toast={ toast }
				fetchTask={ fetchTask }
			/>
		);

		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Edit in WordPress instead…',
			} )
		);
		fireEvent.change( screen.getByRole( 'textbox' ), {
			target: { value: 'Needs a custom layout.' },
		} );
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', {
					name: 'Edit in WordPress instead',
				} )
			);
		} );

		expect( api ).toHaveBeenCalledWith( '/tasks/9/detach', {
			method: 'POST',
			data: { reason: 'Needs a custom layout.' },
		} );
		expect( toast.show.mock.calls[ 0 ][ 0 ].message ).toContain(
			'Moved to WordPress'
		);
		expect( fetchTask ).toHaveBeenCalledWith( { quiet: true } );
	} );

	it( 'offers the way back for a post edited in WordPress', async () => {
		const api = jest.fn( () => Promise.resolve( { warnings: [] } ) );
		const toast = { show: jest.fn() };
		render(
			<Harness
				task={ { ...managed, detached: true } }
				api={ api }
				toast={ toast }
				fetchTask={ () => Promise.resolve() }
			/>
		);

		expect(
			screen.queryByRole( 'button', {
				name: 'Edit in WordPress instead…',
			} )
		).toBeNull();
		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Edit in EditorialOrbit again…',
			} )
		);
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', {
					name: 'Edit in EditorialOrbit again',
				} )
			);
		} );
		expect( api ).toHaveBeenCalledWith( '/tasks/9/reattach', {
			method: 'POST',
			data: { confirm: true },
		} );
		expect( toast.show ).toHaveBeenCalledWith( {
			variant: 'success',
			message: 'Back in EditorialOrbit.',
		} );
	} );

	it( 'opens the dialog once for detach=1 and drops it from the address', () => {
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=eorb-task&id=9&detach=1'
		);
		render(
			<Harness
				task={ managed }
				api={ jest.fn() }
				toast={ { show: jest.fn() } }
				fetchTask={ jest.fn() }
			/>
		);
		expect( screen.getByRole( 'dialog' ) ).toBeTruthy();
		expect( window.location.search ).toBe( '?page=eorb-task&id=9' );
	} );

	// TC-WF-032e (unit part): the Classic Editor notice's link opens the confirmation.
	it( 'opens the way-back confirmation once for reattach=1', () => {
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=eorb-task&id=9&reattach=1'
		);
		render(
			<Harness
				task={ { ...managed, detached: true } }
				api={ jest.fn() }
				toast={ { show: jest.fn() } }
				fetchTask={ jest.fn() }
			/>
		);
		expect(
			screen.getByRole( 'dialog', {
				name: 'Edit this post in EditorialOrbit again?',
			} )
		).toBeTruthy();
		expect( window.location.search ).toBe( '?page=eorb-task&id=9' );
	} );

	it( 'has no menu item without the capability', () => {
		render(
			<Harness
				task={ { ...managed, can: { detach: false } } }
				api={ jest.fn() }
				toast={ { show: jest.fn() } }
				fetchTask={ jest.fn() }
			/>
		);
		expect( screen.queryAllByRole( 'button' ) ).toHaveLength( 0 );
	} );
} );

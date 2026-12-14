/*
 * The managed-post notice opens "Edit in WordPress instead" in place (M1-T90, SCR-WF-07/08).
 *
 * @covers TC-WF-031 (unit part) the notice's link opens the dialog; confirming moves the post
 *         and reloads post.php, which then opens the WordPress editor.
 */
jest.mock( '@editorialorbit/ui/wp', () => ( { mount: jest.fn() } ), {
	virtual: true,
} );
jest.mock( '../../common/api', () => ( { createApi: jest.fn() } ) );
jest.mock( '../ManagedPostNotice', () => ( {
	ManagedPostNotice: ( { onDetach } ) =>
		onDetach ? (
			<a href="#detach" onClick={ onDetach }>
				Edit in WordPress instead…
			</a>
		) : (
			<p>No link</p>
		),
} ) );
jest.mock( '../../task/write/MoveToWordPress', () => ( {
	moveCalls: jest.fn(),
	MoveToWordPressDialog: ( { open, onConfirm } ) =>
		open ? (
			<button
				type="button"
				onClick={ () => onConfirm( 'Needs a custom layout.' ) }
			>
				Edit in WordPress instead
			</button>
		) : null,
} ) );
jest.mock( '../managed-post-notice.scss', () => ( {} ), { virtual: true } );

// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render, screen } from '@testing-library/react';
import { ManagedPostScreen } from '../index';

describe( 'ManagedPostScreen', () => {
	it( 'moves the post and reloads', async () => {
		const calls = { detach: jest.fn( () => Promise.resolve( {} ) ) };
		const reload = jest.fn();
		render(
			<ManagedPostScreen
				data={ { taskId: 9, summary: { sites: 1 } } }
				calls={ calls }
				reload={ reload }
			/>
		);

		fireEvent.click( screen.getByText( 'Edit in WordPress instead…' ) );
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', {
					name: 'Edit in WordPress instead',
				} )
			);
		} );

		expect( calls.detach ).toHaveBeenCalledWith(
			9,
			'Needs a custom layout.'
		);
		expect( reload ).toHaveBeenCalled();
	} );

	it( 'has no dialog without the capability (no task ID)', () => {
		render(
			<ManagedPostScreen
				data={ { taskId: null } }
				calls={ {} }
				reload={ jest.fn() }
			/>
		);
		expect( screen.getByText( 'No link' ) ).toBeTruthy();
	} );
} );

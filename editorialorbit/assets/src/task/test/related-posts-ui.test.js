/*
 * Details › Related posts and Publish › Meaningful update on the task page (M9-T06).
 *
 * @covers TC-CORE-023j (unit part) the Details section lists the picks in order; Move down
 *         and Remove save at once with `PUT /posts/{id}/related` and the new order; a pick
 *         that stopped being public is marked; nothing shows without a post.
 * @covers TC-CORE-024g (unit part) the Meaningful update switch on a live post marks it with
 *         `POST /posts/{id}/updated-date`, turns off with `DELETE`, says what readers see,
 *         and offers Mark again now while on.
 */
// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render, screen } from '@testing-library/react';
import { RelatedPostsSection } from '../related-posts/RelatedPostsSection';
import { MeaningfulUpdate } from '../publish/MeaningfulUpdate';

jest.mock(
	'@editorialorbit/ui',
	() => {
		const show = jest.fn();
		return {
			Badge: ( { children } ) => <span>{ children }</span>,
			Button: ( { children, onClick, disabled } ) => (
				<button type="button" onClick={ onClick } disabled={ disabled }>
					{ children }
				</button>
			),
			Combobox: ( props ) => (
				<input aria-label={ props[ 'aria-label' ] } readOnly />
			),
			Fold: ( { title, summary, children } ) => (
				<section aria-label={ title }>
					<p>{ summary }</p>
					{ children }
				</section>
			),
			IconButton: ( { label, onClick, disabled } ) => (
				<button
					type="button"
					aria-label={ label }
					onClick={ onClick }
					disabled={ disabled }
				/>
			),
			IconChevronDown: 'down',
			IconChevronUp: 'up',
			IconClose: 'x',
			Toggle: ( { label, checked, onChange, disabled } ) => (
				<input
					type="checkbox"
					role="switch"
					aria-label={ label }
					checked={ checked }
					disabled={ disabled }
					onChange={ ( event ) => onChange( event.target.checked ) }
				/>
			),
			useDateAdapter: () => ( {
				format: ( value ) => String( value ).slice( 0, 10 ),
			} ),
			useToast: () => ( { show } ),
		};
	},
	{ virtual: true }
);
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

const PICKS = [
	{ id: 11, title: 'Harbour lights', public: true },
	{ id: 12, title: 'Old draft', public: false },
	{ id: 13, title: 'Cup final', public: true },
];

describe( 'Details › Related posts', () => {
	it( 'lists picks, saves a new order and removals at once', async () => {
		const api = jest.fn( async ( path, options ) => {
			if ( options?.method === 'PUT' ) {
				return {
					picks: options.data.picks.map( ( id ) =>
						PICKS.find( ( pick ) => pick.id === id )
					),
					shown: [],
					max_picks: 10,
				};
			}
			return {
				picks: PICKS,
				shown: [ { id: 20, title: 'Added by the ranking' } ],
				max_picks: 10,
			};
		} );
		const task = { id: 5, post_id: 9, can: { edit_post: true } };

		await act( async () => {
			render( <RelatedPostsSection task={ task } api={ api } /> );
		} );

		expect( api ).toHaveBeenCalledWith( '/posts/9/related' );
		expect( screen.getByText( '3 picked' ) ).toBeTruthy();
		expect( screen.getByText( 'Not published, hidden' ) ).toBeTruthy();
		expect( screen.getByText( 'Added by the ranking' ) ).toBeTruthy();
		expect(
			screen.getByRole( 'button', { name: 'Move Harbour lights up' } )
				.disabled
		).toBe( true );

		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', {
					name: 'Move Harbour lights down',
				} )
			);
		} );
		expect( api ).toHaveBeenLastCalledWith( '/posts/9/related', {
			method: 'PUT',
			data: { picks: [ 12, 11, 13 ] },
		} );

		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Remove Old draft' } )
			);
		} );
		expect( api ).toHaveBeenLastCalledWith( '/posts/9/related', {
			method: 'PUT',
			data: { picks: [ 11, 13 ] },
		} );
	} );

	it( 'shows nothing without a post', async () => {
		const api = jest.fn();
		let container;
		await act( async () => {
			( { container } = render(
				<RelatedPostsSection
					task={ { id: 5, post_id: null, can: {} } }
					api={ api }
				/>
			) );
		} );
		expect( container.innerHTML ).toBe( '' );
		expect( api ).not.toHaveBeenCalled();
	} );
} );

describe( 'Publish › Meaningful update', () => {
	const task = {
		id: 5,
		post_id: 9,
		post_updated_at: null,
		can: { edit_post: true },
	};

	it( 'marks with POST and clears with DELETE', async () => {
		const api = jest.fn( async ( path, { method } ) =>
			method === 'POST'
				? {
						updated_at: '2026-12-08T10:00:00+00:00',
						shown_at: '2026-12-08T10:00:00+00:00',
				  }
				: { updated_at: null, shown_at: null }
		);
		const onChanged = jest.fn();
		render(
			<MeaningfulUpdate
				task={ task }
				api={ api }
				onError={ jest.fn() }
				onChanged={ onChanged }
			/>
		);
		const toggle = screen.getByRole( 'switch', {
			name: 'Meaningful update',
		} );
		expect( toggle.checked ).toBe( false );
		expect( screen.getByText( /Leave off for typo fixes/ ) ).toBeTruthy();

		await act( async () => {
			fireEvent.click( toggle );
		} );
		expect( api ).toHaveBeenLastCalledWith( '/posts/9/updated-date', {
			method: 'POST',
		} );
		expect( toggle.checked ).toBe( true );
		expect(
			screen.getByText( 'Readers see “Updated 2026-12-08”.' )
		).toBeTruthy();
		expect(
			screen.getByRole( 'button', { name: 'Mark again now' } )
		).toBeTruthy();

		await act( async () => {
			fireEvent.click( toggle );
		} );
		expect( api ).toHaveBeenLastCalledWith( '/posts/9/updated-date', {
			method: 'DELETE',
		} );
		expect( onChanged ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'says when the date waits for the threshold', async () => {
		const api = jest.fn( async () => ( {
			updated_at: '2026-12-08T10:00:00+00:00',
			shown_at: null,
		} ) );
		render(
			<MeaningfulUpdate task={ task } api={ api } onError={ jest.fn() } />
		);
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'switch', { name: 'Meaningful update' } )
			);
		} );
		expect( screen.getByText( /Readers see it once/ ) ).toBeTruthy();
	} );
} );

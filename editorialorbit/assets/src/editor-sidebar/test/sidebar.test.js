/*
 * The Brief in the block editor's EditorialOrbit sidebar for detached posts (M1-T49).
 *
 * @covers TC-BRF-002k (unit part) the same brief view shows, with the length against the
 *         target; no brief says "No brief yet."
 */
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock( '@wordpress/components', () => ( { PanelBody: () => null } ), {
	virtual: true,
} );
jest.mock(
	'@wordpress/data',
	() => ( {
		useSelect: ( fn ) =>
			fn( () => ( {
				getEditedPostAttribute: () =>
					'<!-- wp:paragraph --><p>One two three</p><!-- /wp:paragraph -->',
			} ) ),
	} ),
	{ virtual: true }
);
jest.mock(
	'@wordpress/editor',
	() => ( {
		PluginSidebar: () => null,
		PluginSidebarMoreMenuItem: () => null,
	} ),
	{ virtual: true }
);
jest.mock( '@wordpress/plugins', () => ( { registerPlugin: jest.fn() } ), {
	virtual: true,
} );
jest.mock( '@editorialorbit/ui', () => ( {} ), { virtual: true } );
jest.mock( '@editorialorbit/ui/wp', () => ( {} ), { virtual: true } );

// eslint-disable-next-line import/no-extraneous-dependencies
import { act, render, screen } from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';
import { SidebarBrief, wordsIn } from '../index';

const BRIEF = {
	template: {
		sections: [
			{ key: 'objective', label: 'Objective' },
			{ key: 'target_word_count', label: 'Target word count' },
		],
	},
	sections: { objective: 'Explain the tiers', target_word_count: 1200 },
	links: [],
	other_sections: {},
};

describe( 'editor sidebar', () => {
	it( 'counts words in post HTML', () => {
		expect( wordsIn( '<p>One <b>two</b>&nbsp;three</p>' ) ).toBe( 3 );
		expect( wordsIn( '<!-- wp:paragraph --><p></p>' ) ).toBe( 0 );
	} );

	it( 'shows the brief with the length meter', async () => {
		apiFetch.mockResolvedValueOnce( BRIEF );
		await act( async () => {
			render( <SidebarBrief taskId={ 9 } taskUrl="/task" /> );
		} );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/editorialorbit/v1/tasks/9/brief',
		} );
		expect( screen.getByText( 'Explain the tiers' ) ).toBeTruthy();
		expect(
			screen.getByRole( 'meter' ).getAttribute( 'aria-valuenow' )
		).toBe( '3' );
		expect(
			screen.getByText( 'Open the task' ).getAttribute( 'href' )
		).toBe( '/task' );
	} );

	it( 'says when there is no brief', async () => {
		apiFetch.mockRejectedValueOnce( { code: 'eorb_no_brief' } );
		await act( async () => {
			render( <SidebarBrief taskId={ 9 } taskUrl="" /> );
		} );
		expect( screen.getByText( 'No brief yet.' ) ).toBeTruthy();
	} );
} );

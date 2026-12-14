/*
 * TaskCard on the Board (M1-T57): the card itself is the control, so the title isn't a link
 * inside it (axe `nested-interactive`), and Ctrl/Cmd or middle click still opens a new tab.
 *
 * @covers TC-PLAN-001m (unit part) a Board card is one control that opens the task page.
 */
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock(
	'@editorialorbit/ui',
	() => ( {
		Avatar: () => null,
		Popover: ( { trigger } ) => trigger,
		StatusPill: () => null,
		useDateAdapter: () => ( {
			format: () => '',
			toLocalDate: () => '2026-12-05',
			today: () => '2026-12-05',
			timeZone: 'UTC',
			locale: 'en-GB',
		} ),
	} ),
	{ virtual: true }
);

// A dev dependency of the workspace root, shared by every package's tests.
// eslint-disable-next-line import/no-extraneous-dependencies
import { fireEvent, render } from '@testing-library/react';
import { TaskCard } from '../TaskCard';

const TASK = {
	id: 41,
	title: 'Q4 pricing explainer',
	status: 'draft',
	page_url: 'https://lumen.test/wp-admin/admin.php?page=eorb-task&id=41',
};

describe( 'TaskCard', () => {
	afterEach( () => jest.restoreAllMocks() );

	it( 'links the title by default', () => {
		const { getByRole } = render( <TaskCard task={ TASK } /> );
		expect(
			getByRole( 'link', { name: 'Q4 pricing explainer' } ).getAttribute(
				'href'
			)
		).toBe( TASK.page_url );
	} );

	it( 'shows the title as text when the card is the control', () => {
		const open = jest
			.spyOn( window, 'open' )
			.mockImplementation( () => null );
		const { queryByRole, getByText } = render(
			<TaskCard task={ TASK } asLink={ false } />
		);
		expect( queryByRole( 'link' ) ).toBeNull();

		const title = getByText( 'Q4 pricing explainer' );
		fireEvent.click( title );
		expect( open ).not.toHaveBeenCalled();

		fireEvent.click( title, { ctrlKey: true } );
		fireEvent(
			title,
			new window.MouseEvent( 'auxclick', { bubbles: true, button: 1 } )
		);
		expect( open ).toHaveBeenCalledTimes( 2 );
		expect( open ).toHaveBeenCalledWith(
			TASK.page_url,
			'_blank',
			'noopener'
		);
	} );
} );

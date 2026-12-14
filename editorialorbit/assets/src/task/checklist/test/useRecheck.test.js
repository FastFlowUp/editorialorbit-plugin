/*
 * The Checks button re-checks the unsaved text (M1-T45, EO-WF-015 AC4).
 *
 * @covers TC-WF-015e (unit part) 1.5 s after the last change the doc goes to
 *         `POST /editor/{post_id}/checklist`, and the panel's count follows within 2 s.
 */
// eslint-disable-next-line import/no-extraneous-dependencies
import { act, render, screen } from '@testing-library/react';
import { ChecklistIndicator, ChecklistPanel } from '../ChecksPanel';
import { resetChecklist } from '../store';

jest.mock(
	'@editorialorbit/ui',
	() => ( {
		Checklist: ( { items } ) => (
			<ul>
				{ items.map( ( item ) => (
					<li key={ item.id } data-status={ item.status }>
						{ item.label }
					</li>
				) ) }
			</ul>
		),
	} ),
	{ virtual: true }
);

const result = ( passed ) => ( {
	rule: 'alt_text',
	label: 'Every image has alt text',
	mode: 'blocking',
	when: 'before_publish',
	status: passed ? 'pass' : 'fail',
	passed,
	detail: '',
	fix: 'write',
} );
const words = {
	rule: 'word_count',
	label: 'At least 2 words',
	mode: 'advisory',
	when: 'before_approval',
	status: 'pass',
	passed: true,
	detail: '',
	fix: 'write',
};

const task = {
	id: 5,
	post_id: 12,
	run: { gate: { checklist: [ result( true ), words ] } },
};

describe( 'Checks re-check', () => {
	beforeEach( () => {
		jest.useFakeTimers();
		resetChecklist();
	} );
	afterEach( () => jest.useRealTimers() );

	it( 'sends the doc 1.5 s after the last change and shows the new count', async () => {
		const api = jest.fn( () =>
			Promise.resolve( { rules: [ result( false ), words ] } )
		);
		const doc = { type: 'doc', content: [] };
		const { rerender } = render(
			<>
				<ChecklistIndicator task={ task } api={ api } doc={ null } />
				<ChecklistPanel task={ task } boot={ {} } />
			</>
		);
		expect( screen.getByRole( 'status' ).textContent ).toBe(
			'2 of 2 checks pass'
		);

		rerender(
			<>
				<ChecklistIndicator task={ task } api={ api } doc={ doc } />
				<ChecklistPanel task={ task } boot={ {} } />
			</>
		);
		act( () => jest.advanceTimersByTime( 1400 ) );
		expect( api ).not.toHaveBeenCalled();

		await act( async () => {
			jest.advanceTimersByTime( 100 );
		} );
		expect( api ).toHaveBeenCalledWith(
			'/editor/12/checklist',
			expect.objectContaining( {
				method: 'POST',
				data: { task_id: 5, doc },
			} )
		);
		expect( screen.getByRole( 'status' ).textContent ).toBe(
			'1 of 2 checks pass'
		);
		expect(
			screen
				.getByText( 'Every image has alt text' )
				.getAttribute( 'data-status' )
		).toBe( 'blocking' );
	} );

	it( 'shows nothing for a task without rules', () => {
		const { container } = render(
			<ChecklistIndicator
				task={ { id: 6, run: { gate: { checklist: [] } } } }
				api={ jest.fn() }
				doc={ null }
			/>
		);
		expect( container.innerHTML ).toBe( '' );
	} );
} );

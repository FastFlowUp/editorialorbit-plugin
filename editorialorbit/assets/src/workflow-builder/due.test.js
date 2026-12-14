/*
 * Step card wording for due dates and escalation (SCR-WF-01, M1-T44).
 *
 * @covers TC-WF-013
 */
import { dueText, escalationText } from './due';

describe( 'step card due and escalation text', () => {
	const step = {
		due_offset_days: 2,
		due_mode: 'after_start',
		escalate_to: [
			{ type: 'user', value: 4, name: 'Maya Chen' },
			{ type: 'team', value: 2, name: 'Legal' },
		],
		escalation_delay_days: 1,
	};

	it( 'says when the step is due', () => {
		expect( dueText( step ) ).toBe( '2 days after the step starts' );
		expect( dueText( { ...step, due_offset_days: null } ) ).toBe(
			'No due date'
		);
	} );

	it( 'says who hears when it is late', () => {
		expect( escalationText( step ) ).toBe(
			'If 1 day late, tell Maya Chen, Legal'
		);
		expect( escalationText( { ...step, escalation_delay_days: 3 } ) ).toBe(
			'If 3 days late, tell Maya Chen, Legal'
		);
		expect( escalationText( { ...step, escalation_delay_days: 0 } ) ).toBe(
			'Once it’s late, tell Maya Chen, Legal'
		);
	} );

	it( 'says nothing without a due date or anyone to tell', () => {
		expect( escalationText( { ...step, escalate_to: [] } ) ).toBe( '' );
		expect( escalationText( { ...step, due_offset_days: null } ) ).toBe(
			''
		);
	} );
} );

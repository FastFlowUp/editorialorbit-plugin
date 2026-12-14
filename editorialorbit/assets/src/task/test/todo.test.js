/*
 * The current step's to-do list (EO-WF-008, R765): the step's actions that leave something on
 * the task, ticked once the task shows them.
 *
 * @covers TC-WF-008e (unit part) Set publish date and Select featured image are listed and
 *         tick when done.
 * @covers TC-WF-004af (unit part) an approved task warns that editing sends it back to review.
 * @covers TC-WF-004ae (unit part) no warning when edits keep the approval.
 */
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock( '@editorialorbit/ui', () => ( {} ), { virtual: true } );

import { editSendsBack, todoItems } from '../todo';

const step = {
	actions: [
		'writeEditContent',
		'setPublishDate',
		'selectImage',
		'approve',
		'editLabels',
		'customAction',
	],
};

describe( 'step to-do list', () => {
	it( 'lists only actions that leave something on the task', () => {
		expect( todoItems( step, {} ).map( ( item ) => item.id ) ).toEqual( [
			'setPublishDate',
			'selectImage',
			'editLabels',
		] );
	} );

	it( 'starts open and ticks each one when the task shows it', () => {
		expect( todoItems( step, {} ).map( ( item ) => item.status ) ).toEqual(
			[ 'open', 'open', 'open' ]
		);
		const done = todoItems(
			step,
			{
				planned_at: '2026-12-10T09:00:00Z',
				labels: { topic: [ { slug: 'news' } ] },
			},
			true
		);
		expect( done.map( ( item ) => item.status ) ).toEqual( [
			'done',
			'done',
			'done',
		] );
	} );

	it( 'counts custom fields only when one has a value', () => {
		const fields = { actions: [ 'editCustomFields' ] };
		expect(
			todoItems( fields, { fields: { market: '', tags: [] } } )[ 0 ]
				.status
		).toBe( 'open' );
		expect(
			todoItems( fields, { fields: { market: 'EMEA' } } )[ 0 ].status
		).toBe( 'done' );
	} );

	it( 'has nothing for a step without actions', () => {
		expect( todoItems( {}, {} ) ).toEqual( [] );
	} );
} );

describe( 'editing an approved task', () => {
	const approved = {
		status: 'approved',
		can: { edit: true },
		run: { resets_on_edit: true },
	};

	it( 'warns the people who can edit it', () => {
		expect( editSendsBack( approved ) ).toBe( true );
	} );

	it( 'stays quiet when edits keep the approval, for viewers, and before approval', () => {
		expect(
			editSendsBack( { ...approved, run: { resets_on_edit: false } } )
		).toBe( false );
		expect( editSendsBack( { ...approved, can: { edit: false } } ) ).toBe(
			false
		);
		expect( editSendsBack( { ...approved, status: 'in-review' } ) ).toBe(
			false
		);
		expect( editSendsBack( null ) ).toBe( false );
	} );
} );

/*
 * What the current step still needs on the task page (EO-WF-020, M1-T98): Submit, Complete
 * step and Approve wait with a reason naming each item, and the Steps panel links each one to
 * its Details row.
 *
 * @covers TC-WF-020b (unit part) the Steps panel lists the missing field with a link to it.
 * @covers TC-WF-020c (unit part) Approve, Submit and Complete step are disabled and say why.
 */
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock( '@editorialorbit/ui', () => ( {} ), { virtual: true } );

// eslint-disable-next-line import/no-extraneous-dependencies
import { fireEvent, render, screen } from '@testing-library/react';
import {
	FIELD_JUMP,
	jumpTarget,
	missingHref,
	missingReason,
	runMissing,
} from '../required';
import { NeededList } from '../NeededList';

const page = 'http://localhost/wp-admin/admin.php?page=eorb-task&id=21';

const task = ( missing ) => ( {
	id: 21,
	run: {
		current_step_id: 2,
		available_actions: [ 'approve', 'request_changes' ],
		missing,
	},
} );

const missing = [
	{ type: 'field', key: 'target_market', label: 'Target market' },
	{ type: 'label', key: 'audience', label: 'Audience' },
];

describe( 'what the step still needs', () => {
	it( 'reads run.missing and ignores junk', () => {
		expect( runMissing( task( missing ) ) ).toHaveLength( 2 );
		expect( runMissing( task( undefined ) ) ).toEqual( [] );
		expect( runMissing( task( [ null, { type: 'field' } ] ) ) ).toEqual(
			[]
		);
	} );

	it( 'names every missing item as the reason Approve, Submit and Complete wait', () => {
		const reason = 'Fill in Target market, Audience first.';
		expect( missingReason( task( missing ), 'approve' ) ).toBe( reason );
		expect( missingReason( task( missing ), 'submit' ) ).toBe( reason );
		expect( missingReason( task( missing ), 'complete' ) ).toBe( reason );
		expect( missingReason( task( missing ), 'request_changes' ) ).toBe(
			''
		);
		expect( missingReason( task( [] ), 'approve' ) ).toBe( '' );
	} );

	it( 'links labels and fields to their Details row', () => {
		expect( missingHref( missing[ 0 ], `${ page }&tab=write` ) ).toBe(
			`${ page }&tab=details#eo-detail-field-target_market`
		);
		expect( missingHref( missing[ 1 ], page ) ).toBe(
			`${ page }&tab=details#eo-detail-label-audience`
		);
		expect( missingHref( { type: 'brief', key: 'brief' }, page ) ).toBe(
			`${ page }&tab=write&rail=brief`
		);
		expect( missingHref( { type: 'other', key: 'x' }, page ) ).toBe( '' );
		expect( jumpTarget( '#eo-detail-field-target_market' ) ).toBe(
			'eo-detail-field-target_market'
		);
		expect( jumpTarget( '#comments' ) ).toBe( '' );
	} );

	it( 'lists them in the Steps panel and jumps to the row without reloading', () => {
		const popped = jest.fn();
		const jumped = jest.fn();
		window.addEventListener( 'popstate', popped );
		window.addEventListener( FIELD_JUMP, jumped );

		render( <NeededList task={ task( missing ) } /> );
		expect( screen.getByText( 'Still needed at this step' ) ).toBeTruthy();
		const link = screen.getByRole( 'link', { name: 'Target market' } );
		expect( link.getAttribute( 'href' ) ).toContain(
			'tab=details#eo-detail-field-target_market'
		);

		fireEvent.click( link );
		expect( window.location.search ).toContain( 'tab=details' );
		expect( window.location.hash ).toBe( '#eo-detail-field-target_market' );
		expect( popped ).toHaveBeenCalled();
		expect( jumped.mock.calls[ 0 ][ 0 ].detail.id ).toBe(
			'eo-detail-field-target_market'
		);

		window.removeEventListener( 'popstate', popped );
		window.removeEventListener( FIELD_JUMP, jumped );
	} );

	it( 'shows nothing when the step has what it needs', () => {
		const { container } = render( <NeededList task={ task( [] ) } /> );
		expect( container.innerHTML ).toBe( '' );
	} );
} );

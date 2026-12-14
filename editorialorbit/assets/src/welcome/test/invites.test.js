/*
 * The "Invite your team" step's rules (R258).
 */
import {
	DEFAULT_ROLE,
	filledRows,
	inviteBody,
	newRow,
	roleOptions,
	rowErrors,
} from '../invites';

describe( 'invites', () => {
	it( 'offers the site’s roles and starts rows as Author', () => {
		const found = roleOptions( {
			roles: [
				{ role: 'administrator', name: 'Administrator' },
				{ role: 'author', name: 'Author' },
			],
		} );
		expect( found.options ).toEqual( [
			{ value: 'administrator', label: 'Administrator' },
			{ value: 'author', label: 'Author' },
		] );
		expect( found.initial ).toBe( DEFAULT_ROLE );
		expect(
			roleOptions( { roles: [ { role: 'editor', name: 'Editor' } ] } )
				.initial
		).toBe( 'editor' );
		expect( roleOptions( null ) ).toEqual( { options: [], initial: '' } );
	} );

	it( 'sends only rows with an email, trimmed', () => {
		const a = { ...newRow( 'author' ), email: ' maya@lumen.test ' };
		const b = newRow( 'author' );
		const c = { ...newRow( 'editor' ), email: 'li@lumen.test' };
		expect( a.id ).not.toBe( b.id );
		const filled = filledRows( [ a, b, c ] );
		expect( filled ).toEqual( [ a, c ] );
		expect( inviteBody( filled ) ).toEqual( {
			invites: [
				{ email: 'maya@lumen.test', role: 'author' },
				{ email: 'li@lumen.test', role: 'editor' },
			],
		} );
	} );

	it( 'puts server messages on the rows that were sent', () => {
		const filled = [ { id: 'x' }, { id: 'y' } ];
		expect(
			rowErrors( filled, {
				'invites.1.email': 'Taken',
				'invites.1.role': 'Choose a role.',
				'invites.5.email': 'Ignored',
				invites: 'Whole list',
			} )
		).toEqual( { y: { email: 'Taken', role: 'Choose a role.' } } );
	} );
} );

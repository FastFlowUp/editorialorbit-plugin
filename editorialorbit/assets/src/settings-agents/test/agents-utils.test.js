/*
 * Settings › Agents helpers (SCR-AGT-01).
 *
 * @covers TC-AGT-008  (unit part) rows of "What agents can do" and the approve/publish confirm.
 * @covers TC-AGT-012  (unit part) statuses, sign-in words and the Disconnect toast.
 */
import {
	disconnectedMessage,
	listed,
	newlyConfirmed,
	resultLabel,
	rowOn,
	setRow,
	signInLabel,
	statusLine,
} from '../agents-utils';

describe( 'agents utils', () => {
	it( 'treats a row as on only when every ability is on', () => {
		expect(
			rowOn( { 'list-tasks': true, 'get-task': true }, [
				'list-tasks',
				'get-task',
			] )
		).toBe( true );
		expect(
			rowOn( { 'list-tasks': true, 'get-task': false }, [
				'list-tasks',
				'get-task',
			] )
		).toBe( false );
	} );

	it( 'switches every ability of a row', () => {
		expect(
			setRow(
				{ 'list-tasks': true },
				[ 'list-tasks', 'get-task' ],
				false
			)
		).toEqual( { 'list-tasks': false, 'get-task': false } );
	} );

	it( 'asks to confirm only approve or publish being switched on', () => {
		const confirm = [ 'approve-task', 'publish-task' ];
		expect(
			newlyConfirmed(
				{ 'approve-task': false },
				{ 'approve-task': true },
				confirm
			)
		).toEqual( [ 'approve-task' ] );
		expect(
			newlyConfirmed(
				{ 'approve-task': true },
				{ 'approve-task': true },
				confirm
			)
		).toEqual( [] );
	} );

	it( 'words statuses, sign-in and results', () => {
		expect( statusLine( 'paused' ) ).toBe(
			"Paused: this person can't use agents"
		);
		expect( statusLine( 'expired' ) ).toBe( 'Expired: reconnect to use' );
		expect( statusLine( 'active' ) ).toBe( '' );
		expect( signInLabel( 'oauth' ) ).toBe( 'OAuth' );
		expect( signInLabel( 'app_password' ) ).toBe( 'App password' );
		expect( resultLabel( 'rate_limited' ) ).toBe( 'Too many calls' );
	} );

	it( 'says who lost the agent', () => {
		expect(
			disconnectedMessage( {
				name: 'Claude',
				user: { name: 'Maya Chen' },
			} )
		).toBe( "Disconnected. Claude can't work for Maya Chen any more." );
	} );

	it( 'hides disconnected agents', () => {
		expect(
			listed( [ { status: 'active' }, { status: 'revoked' } ] )
		).toHaveLength( 1 );
	} );
} );

/*
 * Profile two-step helpers (SCR-AUTH-05).
 *
 * @covers TC-AUTH-016
 * @covers TC-AUTH-018
 */
import {
	backupCodesFile,
	backupCodesFileName,
	backupLeftText,
	digits,
	normaliseStatus,
	readProfileContext,
	returnMessage,
} from '../utils';

describe( 'two-step profile helpers', () => {
	it( 'normalises the status', () => {
		const status = normaliseStatus( {
			enabled: true,
			backup_left: 8,
			backup_total: 10,
			required: true,
			can_turn_off: false,
			handled_by: null,
		} );
		expect( status.enabled ).toBe( true );
		expect( status.backupLeft ).toBe( 8 );
		expect( status.canTurnOff ).toBe( false );
		expect( status.handledBy ).toBeNull();
		expect( normaliseStatus( undefined ).enabled ).toBe( false );
	} );

	it( 'reads the profile context', () => {
		const context = readProfileContext( {
			siteName: 'Lumen',
			message: { code: 'linked', provider: 'google' },
		} );
		expect( context.siteName ).toBe( 'Lumen' );
		expect( returnMessage( context.message ) ).toEqual( {
			kind: 'success',
			text: 'Google is now a way to sign in.',
		} );
		expect( returnMessage( null ) ).toBeNull();
		expect( returnMessage( { code: 'oops', provider: '' } ).kind ).toBe(
			'error'
		);
	} );

	it( 'writes the backup codes file', () => {
		const text = backupCodesFile( 'Lumen', [
			'abcde-fghjk',
			'mnpqr-stuvw',
		] );
		expect( text ).toContain( 'Lumen backup codes' );
		expect( text ).toContain( 'abcde-fghjk\nmnpqr-stuvw' );
		expect( backupCodesFileName( 'Lumen News!' ) ).toBe(
			'lumen-news-backup-codes.txt'
		);
		expect( backupLeftText( 8, 10 ) ).toBe( '8 of 10 left' );
		expect( digits( '123 456' ) ).toBe( '123456' );
	} );
} );

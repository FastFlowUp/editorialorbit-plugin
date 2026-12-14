/*
 * Reference IDs in the client (M1-T69, EO-PLAN-032).
 *
 * @covers TC-PLAN-032c (unit part) a reference typed in Plan search is read and resolved
 * through GET /refs/{ref}.
 */
import { parseRef, resolveRef } from '../refs';

describe( 'parseRef', () => {
	it( 'reads TSK- and CPN- references in any case, with spaces around', () => {
		expect( parseRef( 'TSK-41' ) ).toBe( 'TSK-41' );
		expect( parseRef( ' tsk-41 ' ) ).toBe( 'TSK-41' );
		expect( parseRef( 'cpn-3' ) ).toBe( 'CPN-3' );
		expect( parseRef( 'TSK-007' ) ).toBe( 'TSK-7' );
	} );

	it( 'leaves everything else alone', () => {
		expect( parseRef( 'launch' ) ).toBeNull();
		expect( parseRef( 'TSK-' ) ).toBeNull();
		expect( parseRef( 'TSK-0' ) ).toBeNull();
		expect( parseRef( 'TSK-12x' ) ).toBeNull();
		expect( parseRef( 'EO-12' ) ).toBeNull();
		expect( parseRef( undefined ) ).toBeNull();
	} );
} );

describe( 'resolveRef', () => {
	it( 'asks GET /refs/{ref} with the cleaned reference', async () => {
		const api = jest.fn().mockResolvedValue( {
			type: 'task',
			id: 41,
			url: '/wp-admin/admin.php?page=eorb-task&task=41',
		} );

		await expect( resolveRef( api, ' tsk-41' ) ).resolves.toMatchObject( {
			id: 41,
		} );
		expect( api ).toHaveBeenCalledWith( '/refs/TSK-41' );
	} );

	it( 'rejects without a request when the text is not a reference', async () => {
		const api = jest.fn();

		await expect( resolveRef( api, 'hello' ) ).rejects.toMatchObject( {
			code: 'eorb_not_found',
		} );
		expect( api ).not.toHaveBeenCalled();
	} );
} );

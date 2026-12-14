/*
 * The translated Orbit UI messages cover every built-in string.
 *
 * @covers TC-DS-013c (plugin part) assets/src/common/orbit-messages.js has exactly the
 *         OrbitMessages keys, so no built-in string is left untranslated.
 */
import { orbitMessages } from '../../common/orbit-messages';
import { messageKeys } from '../../../../../packages/ui/src/provider/messages';

describe( 'orbitMessages()', () => {
	it( 'translates every Orbit UI message key and nothing else', () => {
		const messages = orbitMessages();
		expect( Object.keys( messages ).sort() ).toEqual(
			[ ...messageKeys ].sort()
		);
		for ( const value of Object.values( messages ) ) {
			expect( typeof value ).toBe( 'string' );
			expect( value ).not.toBe( '' );
		}
	} );
} );

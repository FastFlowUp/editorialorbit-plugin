/*
 * The rule dialog's When mapping and the AI-use note checks (EO-SET-018, EO-AI-016).
 *
 * @covers TC-SET-018 (unit part) one field with its values becomes the stored `when`.
 * @covers TC-AI-016 (unit part) 301 characters and a share outside 1–100 are refused.
 */
import { fieldOf, whenOf } from '../when';
import { aiNoteErrors } from '../ai-note';

describe( 'when mapping', () => {
	it( 'round-trips label, category and campaign fields', () => {
		const label = whenOf( 'label:content_type', [ 'sponsored' ] );
		expect( label.rules[ 0 ] ).toEqual( {
			field: 'label',
			key: 'content_type',
			op: 'in',
			value: [ 'sponsored' ],
		} );
		expect( fieldOf( label ) ).toBe( 'label:content_type' );
		expect( fieldOf( whenOf( 'campaign', [ '4' ] ) ) ).toBe( 'campaign' );
		expect( whenOf( '', [] ).rules ).toEqual( [] );
		expect( fieldOf( null ) ).toBe( '' );
	} );
} );

describe( 'AI-use note', () => {
	it( 'checks text and share', () => {
		expect(
			aiNoteErrors( {
				text: 'Drafted with AI.',
				when: 'share',
				min_share_pct: 10,
			} )
		).toEqual( {} );
		expect(
			aiNoteErrors( { text: 'a'.repeat( 301 ), when: 'any' } ).text
		).toBeTruthy();
		expect(
			aiNoteErrors( { text: 'Ok', when: 'share', min_share_pct: 0 } )
				.min_share_pct
		).toBeTruthy();
		expect(
			aiNoteErrors( { text: 'Ok', when: 'any', min_share_pct: 0 } )
		).toEqual( {} );
	} );
} );

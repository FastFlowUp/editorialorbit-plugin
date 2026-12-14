/*
 * Expired files in the block editor (EO-LIB-005 AC3).
 *
 * @covers TC-LIB-005e
 */
import { blockMediaId, shouldWarn } from '../model';
import { attachmentExpiry, expiredWarning } from '../../common/expiry';

describe( 'blockMediaId', () => {
	it( 'reads the file of Image, Cover and Media & Text blocks', () => {
		expect( blockMediaId( 'core/image', { id: 12 } ) ).toBe( 12 );
		expect( blockMediaId( 'core/image', {} ) ).toBe( 0 );
		expect( blockMediaId( 'core/cover', { id: 5 } ) ).toBe( 5 );
		expect(
			blockMediaId( 'core/cover', { id: 5, backgroundType: 'video' } )
		).toBe( 0 );
		expect(
			blockMediaId( 'core/media-text', {
				mediaId: 7,
				mediaType: 'image',
			} )
		).toBe( 7 );
		expect( blockMediaId( 'core/paragraph', { id: 3 } ) ).toBe( 0 );
	} );
} );

describe( 'shouldWarn', () => {
	const expired = attachmentExpiry(
		{ eorb_expiry: { expires_on: '2026-11-30', expired: true } },
		'2026-12-06'
	);

	it( 'warns once when an expired file is picked into the block', () => {
		expect(
			shouldWarn( {
				id: 12,
				firstId: 0,
				warnedId: null,
				expiry: expired,
			} )
		).toBe( true );
		expect(
			shouldWarn( { id: 12, firstId: 0, warnedId: 12, expiry: expired } )
		).toBe( false );
	} );

	it( 'leaves files the post already had, and files that are still valid', () => {
		expect(
			shouldWarn( {
				id: 12,
				firstId: 12,
				warnedId: null,
				expiry: expired,
			} )
		).toBe( false );
		expect(
			shouldWarn( {
				id: 12,
				firstId: 0,
				warnedId: null,
				expiry: attachmentExpiry(
					{
						eorb_expiry: {
							expires_on: '2026-12-31',
							expired: false,
						},
					},
					'2026-12-06'
				),
			} )
		).toBe( false );
		expect(
			shouldWarn( { id: 12, firstId: 0, warnedId: null, expiry: null } )
		).toBe( false );
	} );

	it( 'says when the license expired', () => {
		expect( expiredWarning( expired.expiresOn ) ).toBe(
			'This asset’s license expired on 30 Nov 2026'
		);
	} );
} );

import { brandVoiceLine, partLabel } from '../model';

describe( 'Task governance words', () => {
	it( 'says how the brand-voice check went (TC-AI-014, 014b, 014d)', () => {
		expect( brandVoiceLine( null ) ).toBeNull();
		expect( brandVoiceLine( { status: 'issues', issues: 3 } ).text ).toBe(
			'Brand voice: 3 things to look at'
		);
		expect( brandVoiceLine( { status: 'ok', issues: 0 } ).text ).toBe(
			'Brand voice: looks right'
		);
		expect( brandVoiceLine( { status: 'failed' } ).text ).toBe(
			'Brand voice check didn’t run'
		);
	} );

	it( 'names the parts AI helped with (TC-AI-015c)', () => {
		expect( partLabel( 'seo_description' ) ).toBe( 'Search description' );
		expect( partLabel( 'alt_text' ) ).toBe( 'Image description' );
	} );
} );

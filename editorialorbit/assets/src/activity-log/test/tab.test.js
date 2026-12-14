/**
 * The Activity log intro names the kept period (R137).
 */
import { registerActivityLog, retentionIntro } from '../tab';

describe( 'retentionIntro', () => {
	it( 'names forever by default', () => {
		expect( retentionIntro( 0 ) ).toMatch( /kept forever\.$/ );
		expect( retentionIntro( undefined ) ).toMatch( /kept forever\.$/ );
	} );

	it( 'names one or two years', () => {
		expect( retentionIntro( 365 ) ).toMatch( /kept for 1 year\.$/ );
		expect( retentionIntro( '730' ) ).toMatch( /kept for 2 years\.$/ );
	} );

	it( 'keeps the lead sentence', () => {
		expect( retentionIntro( 365 ) ).toMatch(
			/^Every change to tasks, campaigns, steps and publishing, newest first\. /
		);
	} );
} );

describe( 'registerActivityLog', () => {
	afterEach( () => {
		delete window.editorialOrbit;
	} );

	it( 'registers the section with the intro', () => {
		const registerTab = jest.fn( () => true );
		window.editorialOrbit = { settings: { registerTab } };

		expect( registerActivityLog( 730 ) ).toBe( true );
		expect( registerTab ).toHaveBeenCalledWith(
			expect.objectContaining( {
				name: 'activity',
				title: 'Activity log',
				description: expect.stringMatching( /kept for 2 years\.$/ ),
			} )
		);
	} );

	it( 'does nothing without the Settings shell', () => {
		expect( registerActivityLog( 365 ) ).toBe( false );
	} );
} );

import {
	applyLearned,
	capError,
	capText,
	keyField,
	maskedKey,
	monthOptions,
	providerOptions,
	toggleTone,
	usd,
	voiceSummary,
} from '../model';

describe( 'Settings › AI model', () => {
	it( 'disables WordPress AI below 7.0 and Cloud without the module (TC-AI-001f, 001r, TC-SET-010b)', () => {
		const options = providerOptions( { coreAi: false, cloud: false } );
		const core = options.find( ( option ) => option.value === 'wp_core' );
		expect( core.disabled ).toBe( true );
		expect( core.description ).toBe( 'Requires WordPress 7.0+' );
		expect( options.find( ( o ) => o.value === 'cloud' ).disabled ).toBe(
			true
		);
		expect(
			providerOptions( { coreAi: true, cloud: true } ).every(
				( option ) => ! option.disabled
			)
		).toBe( true );
	} );

	it( 'masks a saved key to its last 4 characters (TC-AI-001j)', () => {
		expect( maskedKey( { set: true, last4: '7b2Q' } ) ).toBe(
			'••••••••7b2Q'
		);
		expect( maskedKey( { set: false } ) ).toBe( '' );
		expect( keyField( 'openai' ) ).toBe( 'openai_key' );
		expect( keyField( 'wp_core' ) ).toBe( '' );
	} );

	it( 'says No limit without a cap and refuses a negative one (TC-AI-001o, 007f)', () => {
		expect( capText( { type: 'none' } ) ).toBe( 'No limit' );
		expect(
			capText( { type: 'cost', value: 50, used: 31.2, pct: 62 } )
		).toBe( '$31.20 of $50.00 used this month (62%)' );
		expect( capError( -5 ) ).toBe( 'Enter 0 or more.' );
		expect( capError( '12.5' ) ).toBe( '' );
		expect( usd( 0.004 ) ).toBe( '$0.0040' );
	} );

	it( 'keeps at most five tone words (TC-AI-010)', () => {
		let tones = [];
		[ 'clear', 'warm', 'formal', 'calm', 'bold', 'direct' ].forEach(
			( tone ) => {
				tones = toggleTone( tones, tone );
			}
		);
		expect( tones ).toHaveLength( 5 );
		expect( toggleTone( tones, 'clear' ) ).not.toContain( 'clear' );
		expect(
			voiceSummary( { tone: [ 'clear' ], preferred_terms: [ {} ] } )
		).toBe( 'Clear · 1 preferred word' );
	} );

	it( 'applies only the accepted learned parts (TC-AI-013b)', () => {
		const next = applyLearned(
			{
				tone: [ 'calm' ],
				audience: 'Old',
				guidelines: 'Old',
				preferred_terms: [],
			},
			{
				tone: [ 'clear', 'warm' ],
				audience: 'Editors',
				do: [ 'Short' ],
				dont: [ 'Hype' ],
				preferred_terms: [
					{ term: 'sign up', replacement: 'sign-up' },
					{ term: 'e-mail', replacement: 'email' },
				],
			},
			[ 'tone', 'terms:1' ],
			[ 4, 5, 6 ]
		);
		expect( next.tone ).toEqual( [ 'clear', 'warm' ] );
		expect( next.audience ).toBe( 'Old' );
		expect( next.guidelines ).toBe( 'Old' );
		expect( next.preferred_terms ).toEqual( [
			{ term: 'e-mail', replacement: 'email' },
		] );
		expect( next.learned_from ).toEqual( [ 4, 5, 6 ] );
	} );

	it( 'lists twelve months, newest first', () => {
		const months = monthOptions( new Date( 2026, 11, 6 ) );
		expect( months ).toHaveLength( 12 );
		expect( months[ 0 ].value ).toBe( '2026-12' );
		expect( months[ 11 ].value ).toBe( '2026-01' );
	} );
} );

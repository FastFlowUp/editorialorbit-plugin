/*
 * @covers TC-WF-033
 */
import {
	band,
	countRatings,
	rating,
	sameAnalysis,
	splitFeedback,
	stripTags,
	toAnalysis,
} from '../results';

describe( 'results', () => {
	it( 'bands scores like Yoast', () => {
		expect( band( 90 ) ).toBe( 'good' );
		expect( band( 71 ) ).toBe( 'good' );
		expect( band( 70 ) ).toBe( 'ok' );
		expect( band( 41 ) ).toBe( 'ok' );
		expect( band( 40 ) ).toBe( 'needs_improvement' );
		expect( rating( 3 ) ).toBe( 'problem' );
		expect( rating( 6 ) ).toBe( 'improve' );
		expect( rating( 9 ) ).toBe( 'good' );
		expect( rating( 0 ) ).toBeNull();
		expect( rating( -1 ) ).toBeNull();
	} );

	it( 'reads Yoast feedback into a name and advice without links', () => {
		const text = stripTags(
			"<a href='https://yoa.st/33e' target='_blank'>Keyphrase in introduction</a>: Your keyphrase doesn&#8217;t appear in the first paragraph. <a href='https://yoa.st/33f'>Make sure the topic is clear immediately</a>."
		);
		expect( text ).not.toMatch( /yoa\.st|</ );
		expect( splitFeedback( text ) ).toEqual( {
			label: 'Keyphrase in introduction',
			advice: 'Your keyphrase doesn’t appear in the first paragraph. Make sure the topic is clear immediately.',
		} );
		expect( splitFeedback( 'No label here.' ) ).toEqual( {
			label: '',
			advice: 'No label here.',
		} );
	} );

	it( 'builds the stored analysis, problems first', () => {
		const analysis = toAnalysis(
			{
				seo: {
					score: 45,
					results: [
						{
							id: 'textLength',
							score: 9,
							text: '<a>Text length</a>: Good job!',
							marks: [],
						},
						{
							id: 'introductionKeyword',
							score: 3,
							text: '<a>Keyphrase in introduction</a>: Missing.',
							marks: [
								'<yoastmark>Lumen</yoastmark> intro',
								'Lumen intro',
							],
						},
						{
							id: 'broken',
							score: -1,
							text: 'An error',
							marks: [],
						},
					],
				},
				readability: {
					score: 60,
					results: [
						{
							id: 'passiveVoice',
							score: 6,
							text: 'Passive voice: 12%.',
							marks: [],
						},
					],
				},
				language: 'en',
				supported: true,
			},
			'abcd1234',
			'lumen'
		);
		expect( analysis ).toMatchObject( {
			version: 1,
			seo_score: 'ok',
			readability_score: 'ok',
			seo_score_value: 45,
			readability_score_value: 60,
			keyphrase: 'lumen',
			analysed_hash: 'abcd1234',
			supported: true,
		} );
		expect( analysis.checks.map( ( check ) => check.id ) ).toEqual( [
			'introductionKeyword',
			'textLength',
			'passiveVoice',
		] );
		expect( analysis.checks[ 0 ] ).toMatchObject( {
			group: 'seo',
			rating: 'problem',
			label: 'Keyphrase in introduction',
			highlights: [ 'Lumen intro' ],
		} );
		expect( countRatings( analysis.checks ) ).toEqual( {
			problem: 1,
			improve: 1,
			good: 1,
		} );
		expect(
			sameAnalysis( analysis, { ...analysis, analysed_hash: 'other' } )
		).toBe( true );
		expect(
			sameAnalysis( analysis, { ...analysis, seo_score: 'good' } )
		).toBe( false );
	} );

	it( 'has no SEO score without a keyphrase', () => {
		const analysis = toAnalysis(
			{
				seo: null,
				readability: {
					score: 90,
					results: [ { id: 'a', score: 9, text: 'Fine', marks: [] } ],
				},
			},
			'h',
			''
		);
		expect( analysis.seo_score ).toBeNull();
		expect( analysis.readability_score ).toBe( 'good' );
	} );
} );

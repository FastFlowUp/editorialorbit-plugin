/*
 * The real `yoastseo` analysis, run in Jest (the worker's code without the Worker): no
 * network, an SEO and a readability score with checks, and only the language-independent
 * checks for an unsupported language.
 *
 * @covers TC-WF-033
 * @covers TC-WF-033c
 * @covers TC-WF-033e
 */
import { analyse } from '../worker';
import { buildPaper } from '../paper';
import { toAnalysis } from '../results';

const paragraph = ( words ) => ( {
	type: 'paragraph',
	content: [ { type: 'text', text: words } ],
} );

const sentence =
	'Teams that plan their content calendar early publish more often and with fewer late nights. ';

function docOf( first ) {
	return {
		type: 'doc',
		content: [
			paragraph( first ),
			{
				type: 'heading',
				attrs: { level: 2 },
				content: [ { type: 'text', text: 'Why planning helps' } ],
			},
			paragraph( sentence.repeat( 12 ) ),
			paragraph( sentence.repeat( 10 ) ),
		],
	};
}

describe( 'analysis worker', () => {
	it( 'scores SEO and readability without any request', async () => {
		const fetchSpy = jest.fn();
		global.fetch = fetchSpy;
		const paper = buildPaper( {
			doc: docOf(
				'Lumen pricing is simple: one plan for every team. ' + sentence
			),
			title: 'Lumen pricing explained',
			seo: {
				focus_keyword: 'Lumen pricing',
				description:
					'How Lumen pricing works for teams of every size, with one plan and no surprises.',
				slug: 'lumen-pricing',
			},
			locale: 'en_US',
		} );
		const raw = await analyse( paper );
		expect( raw.language ).toBe( 'en' );
		expect( raw.supported ).toBe( true );
		expect( raw.seo.results.length ).toBeGreaterThan( 3 );
		expect( raw.readability.results.length ).toBeGreaterThan( 2 );

		const analysis = toAnalysis( raw, paper.hash, 'Lumen pricing' );
		expect( [ 'good', 'ok', 'needs_improvement' ] ).toContain(
			analysis.seo_score
		);
		expect( [ 'good', 'ok', 'needs_improvement' ] ).toContain(
			analysis.readability_score
		);
		const intro = analysis.checks.find(
			( check ) => check.id === 'introductionKeyword'
		);
		expect( intro.rating ).toBe( 'good' );
		expect( fetchSpy ).not.toHaveBeenCalled();
		expect( JSON.stringify( analysis ).length ).toBeLessThan( 65536 );
	} );

	it( 'flags a missing keyphrase in the first paragraph', async () => {
		const paper = buildPaper( {
			doc: docOf( sentence ),
			title: 'Planning',
			seo: { focus_keyword: 'Lumen pricing' },
			locale: 'en_US',
		} );
		const analysis = toAnalysis(
			await analyse( paper ),
			paper.hash,
			'Lumen pricing'
		);
		const intro = analysis.checks.find(
			( check ) => check.id === 'introductionKeyword'
		);
		expect( intro.rating ).toBe( 'problem' );
		expect( intro.label ).toBeTruthy();
	} );

	it( 'runs only the language-independent checks for Bengali', async () => {
		const paper = buildPaper( {
			doc: docOf( 'আমাদের দল প্রতি সপ্তাহে নতুন লেখা প্রকাশ করে। ' ),
			title: 'পরিকল্পনা',
			seo: {},
			locale: 'bn_BD',
		} );
		const raw = await analyse( paper );
		expect( raw.supported ).toBe( false );
		expect( raw.language ).toBe( '_default' );
		expect( raw.seo ).toBeNull();
		const english = await analyse(
			buildPaper( {
				doc: docOf( sentence ),
				title: 'x',
				seo: {},
				locale: 'en_US',
			} )
		);
		expect( raw.readability.results.length ).toBeLessThan(
			english.readability.results.length
		);
	} );
} );

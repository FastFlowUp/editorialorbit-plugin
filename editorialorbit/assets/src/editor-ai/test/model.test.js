/*
 * The AI panel helpers; managed AI credits (EO-CLD-025).
 *
 * @covers TC-CLD-025
 */
import {
	costLine,
	docToHtml,
	issueKind,
	spendCredits,
	spendLine,
	wordCount,
} from '../model';
import { creditsLine } from '../../cloud/model';

const doc = {
	type: 'doc',
	content: [
		{
			type: 'heading',
			attrs: { level: 2 },
			content: [ { type: 'text', text: 'Intro <x>' } ],
		},
		{
			type: 'paragraph',
			content: [ { type: 'text', text: 'One two three.' } ],
		},
		{
			type: 'bulletList',
			content: [
				{
					type: 'listItem',
					content: [
						{
							type: 'paragraph',
							content: [ { type: 'text', text: 'Four' } ],
						},
					],
				},
			],
		},
	],
};

describe( 'AI panel model', () => {
	it( 'sends the structure the SEO suggestions need (TC-AI-002)', () => {
		expect( docToHtml( doc ) ).toBe(
			'<h2>Intro &lt;x&gt;</h2><p>One two three.</p><ul><li><p>Four</p></li></ul>'
		);
		expect( wordCount( doc ) ).toBe( 6 );
	} );

	it( 'shows the meter only from 80% (TC-AI-007i, 007d)', () => {
		expect(
			spendLine( { cap: { type: 'cost', value: 50, pct: 62 } } )
		).toBe( '' );
		expect(
			spendLine( { cap: { type: 'cost', value: 50, pct: 80 } } )
		).toBe( '80% of this month’s AI limit used' );
		expect(
			spendLine( { cap: { type: 'cost', value: 50, pct: 100 } } )
		).toBe( 'This month’s AI limit has been reached' );
	} );

	it( 'names where an issue comes from (R48)', () => {
		expect( issueKind( 'blocked_term' ) ).toBe( 'Brand rules' );
		expect( issueKind( 'ai' ) ).toBe( 'Brand voice' );
	} );
} );

describe( 'managed AI credits in the panels (TC-CLD-025)', () => {
	it( 'shows the cost before an action only on EditorialOrbit Cloud', () => {
		const ai = { creditCosts: { seo: 1, brief: 4, test: 0.2 } };
		expect( costLine( ai, 'seo' ) ).toBe( 'Uses 1 credit' );
		expect( costLine( ai, 'brief' ) ).toBe( 'Uses 4 credits' );
		expect( costLine( ai, 'test' ) ).toBe( 'Uses 0.2 credits' );
		expect( costLine( { provider: 'anthropic' }, 'seo' ) ).toBe( '' );
	} );

	it( 'takes monthly credits first, then pack credits, never below zero', () => {
		const after = spendCredits(
			{ left: 1200, monthly_left: 1200, pack_left: 0 },
			1
		);
		expect( after ).toMatchObject( {
			left: 1199,
			monthly_left: 1199,
			pack_left: 0,
		} );
		expect( creditsLine( after ) ).toBe(
			'AI credits: 1,199 left this month'
		);
		expect(
			spendCredits( { left: 2.5, monthly_left: 0.5, pack_left: 2 }, 1 )
		).toEqual( { left: 1.5, monthly_left: 0, pack_left: 1.5 } );
		expect( spendCredits( { left: 0.2 }, 3 ) ).toEqual( { left: 0 } );
		expect( spendCredits( null, 1 ) ).toBeNull();
		expect( spendCredits( { left: 5 }, undefined ) ).toEqual( {
			left: 5,
		} );
	} );
} );

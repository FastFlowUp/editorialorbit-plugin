import { docText, findTerms, runAction } from '../matches';

describe( 'Brand rules in the editor', () => {
	it( 'finds whole words in any case, not parts of words (TC-SET-015f)', () => {
		const doc = {
			type: 'doc',
			content: [
				{
					type: 'paragraph',
					content: [ { type: 'text', text: 'The cheapest plan.' } ],
				},
				{
					type: 'paragraph',
					content: [
						{ type: 'text', text: 'Cheap is not us. cheap!' },
					],
				},
			],
		};
		const found = findTerms( docText( doc ), [
			{ term: 'cheap', reason: 'Off-brand', replacement: 'affordable' },
			{ term: 'game changer', reason: '', replacement: '' },
		] );
		expect( found ).toEqual( [
			{
				term: 'cheap',
				reason: 'Off-brand',
				replacement: 'affordable',
				quote: 'Cheap',
				count: 2,
			},
		] );
	} );
} );

describe( 'Run answers', () => {
	it( 'reads the run routes that carry warnings (TC-SET-015d)', () => {
		expect(
			runAction( {
				method: 'POST',
				path: '/editorialorbit/v1/tasks/4/run/submit',
			} )
		).toBe( 'submit' );
		expect(
			runAction( {
				method: 'POST',
				url: 'http://x/wp-json/editorialorbit/v1/tasks/4/run/approve?_locale=user',
			} )
		).toBe( 'approve' );
		expect(
			runAction( {
				method: 'GET',
				path: '/editorialorbit/v1/tasks/4/run/submit',
			} )
		).toBeNull();
		expect(
			runAction( {
				method: 'POST',
				path: '/editorialorbit/v1/tasks/4/run/withdraw',
			} )
		).toBeNull();
	} );
} );

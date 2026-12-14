/*
 * @covers TC-WF-033
 */
import { buildPaper, htmlText, nodeHtml, shortHash } from '../paper';
import { languageFor } from '../languages';

const text = ( value, marks ) => ( { type: 'text', text: value, marks } );
const doc = ( ...content ) => ( { type: 'doc', content } );
const p = ( ...content ) => ( { type: 'paragraph', content } );

describe( 'paper', () => {
	it( 'turns the doc into HTML as it would be published', () => {
		const html = nodeHtml(
			doc(
				{
					type: 'heading',
					attrs: { level: 2 },
					content: [ text( 'Pricing' ) ],
				},
				p(
					text( 'Lumen ' ),
					text( 'pricing', [ { type: 'bold' } ] ),
					text( ' new', [ { type: 'eoInsertion' } ] ),
					text( ' old', [ { type: 'eoDeletion' } ] ),
					text( ' docs', [
						{
							type: 'link',
							attrs: { href: 'https://e.org/?a=1&b="2"' },
						},
					] )
				),
				{ type: 'image', attrs: { src: 'x.png', alt: 'A <chart>' } },
				{
					type: 'bulletList',
					content: [
						{ type: 'listItem', content: [ p( text( 'One' ) ) ] },
					],
				}
			)
		);
		expect( html ).toBe(
			'<h2>Pricing</h2><p>Lumen <strong>pricing</strong> old<a href="https://e.org/?a=1&amp;b=&quot;2&quot;"> docs</a></p>' +
				'<img src="x.png" alt="A &lt;chart&gt;"><ul><li><p>One</p></li></ul>'
		);
		expect( htmlText( html ) ).toBe( 'Pricing Lumen pricing old docs One' );
	} );

	it( 'uses the search title, else the post title, and hashes the input', () => {
		const one = buildPaper( {
			doc: doc( p( text( 'Hello' ) ) ),
			title: 'Post title',
			seo: { focus_keyword: ' lumen pricing ', description: 'D' },
			locale: 'en_GB',
		} );
		expect( one.attributes ).toMatchObject( {
			keyword: 'lumen pricing',
			title: 'Post title',
			textTitle: 'Post title',
			description: 'D',
			locale: 'en_GB',
		} );
		const two = buildPaper( {
			doc: doc( p( text( 'Hello' ) ) ),
			title: 'Post title',
			seo: { title: 'Search', focus_keyword: 'lumen pricing' },
		} );
		expect( two.attributes.title ).toBe( 'Search' );
		expect( two.hash ).not.toBe( one.hash );
		expect( shortHash( 'a' ) ).toMatch( /^[0-9a-f]{8}$/ );
		expect( shortHash( 'a' ) ).toBe( shortHash( 'a' ) );
	} );

	it( 'maps locales to yoastseo languages', () => {
		expect( languageFor( 'en_US' ) ).toEqual( {
			language: 'en',
			supported: true,
		} );
		expect( languageFor( 'pt-BR' ).language ).toBe( 'pt' );
		expect( languageFor( 'nn_NO' ).language ).toBe( 'nb' );
		expect( languageFor( 'bn_BD' ) ).toEqual( {
			language: '_default',
			supported: false,
		} );
	} );
} );

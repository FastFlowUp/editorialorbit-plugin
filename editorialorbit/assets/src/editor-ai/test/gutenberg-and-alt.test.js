/*
 * The ✦ AI panel in the block editor for detached posts (M3-T24) and the alt-text line's rules
 * (M3-T27).
 *
 * @covers TC-AI-002g (unit part, block editor) a heading fix replaces the block's text as one edit.
 * @covers TC-AI-004g (unit part, block editor) only the selected text is sent.
 * @covers TC-AI-005i (unit part) a model that can't read images disables Suggest alt text.
 */
jest.mock( '@editorialorbit/ui', () => ( {} ), { virtual: true } );
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock(
	'@wordpress/data',
	() => ( { select: jest.fn(), dispatch: jest.fn(), useSelect: jest.fn() } ),
	{ virtual: true }
);

import {
	blockEditorTools,
	copyField,
	findQuote,
} from '../../editor-sidebar/ai';
import { altBlockedReason } from '../ImageAlt';
import { htmlWordCount } from '../model';

const blocks = [
	{
		clientId: 'a',
		name: 'core/heading',
		attributes: { content: 'Why <em>teams</em> &amp; tools fail' },
		innerBlocks: [],
	},
	{
		clientId: 'b',
		name: 'core/group',
		attributes: {},
		innerBlocks: [
			{
				clientId: 'c',
				name: 'core/paragraph',
				attributes: { content: 'It is cheap &amp; fast.' },
				innerBlocks: [],
			},
		],
	},
];

function stores( selection = {} ) {
	const actions = {
		selectBlock: jest.fn(),
		updateBlockAttributes: jest.fn(),
	};
	const editor = {
		getBlocks: () => blocks,
		getBlock: ( id ) =>
			[ blocks[ 0 ], blocks[ 1 ], blocks[ 1 ].innerBlocks[ 0 ] ].find(
				( b ) => b.clientId === id
			),
		getMultiSelectedBlockClientIds: () => selection.multi || [],
		getSelectionStart: () => selection.start || {},
		getSelectionEnd: () => selection.end || {},
	};
	return {
		actions,
		tools: blockEditorTools( {
			select: () => editor,
			dispatch: () => actions,
		} ),
	};
}

describe( 'block editor tools', () => {
	it( 'finds quotes in nested blocks and replaces them as one edit', () => {
		expect( findQuote( blocks, 'cheap & fast' ) ).toMatchObject( {
			clientId: 'c',
			key: 'content',
		} );
		const { tools, actions } = stores();
		expect( tools.replaceText( 'cheap & fast', 'good value' ) ).toBe(
			true
		);
		expect( actions.updateBlockAttributes ).toHaveBeenCalledWith( 'c', {
			content: 'It is good value.',
		} );
		expect( tools.replaceText( 'not there', 'x' ) ).toBe( false );
		expect( tools.revealText( 'tools fail' ) ).toBe( true );
		expect( actions.selectBlock ).toHaveBeenCalledWith( 'a' );
	} );

	it( 'reads the selected text only', () => {
		expect( stores().tools.getSelectionText() ).toBe( '' );
		const partial = stores( {
			start: { clientId: 'c', attributeKey: 'content', offset: 6 },
			end: { clientId: 'c', attributeKey: 'content', offset: 11 },
		} );
		expect( partial.tools.getSelectionText() ).toBe( 'cheap' );
		const multi = stores( { multi: [ 'a', 'c' ] } );
		expect( multi.tools.getSelectionText() ).toBe(
			'Why teams & tools fail\nIt is cheap & fast.'
		);
	} );

	it( 'copies search fields and counts words of block markup', async () => {
		const nav = { clipboard: { writeText: jest.fn( async () => {} ) } };
		await expect(
			copyField( 'description', 'A short summary', nav )
		).resolves.toContain( 'Search description copied' );
		expect( nav.clipboard.writeText ).toHaveBeenCalledWith(
			'A short summary'
		);
		expect(
			htmlWordCount(
				'<!-- wp:paragraph --><p>One two&nbsp;three</p><!-- /wp:paragraph -->'
			)
		).toBe( 3 );
	} );
} );

describe( 'alt text rules', () => {
	it( 'says why Suggest alt text is off', () => {
		const ready = { ready: true, altText: true };
		expect( altBlockedReason( ready, { id: 4 } ) ).toBe( '' );
		expect(
			altBlockedReason( { ...ready, altText: false }, { id: 4 } )
		).toBe( 'Your selected model can’t read images' );
		expect( altBlockedReason( ready, { id: 0 } ) ).toContain(
			'Media Library'
		);
		expect(
			altBlockedReason( { ...ready, capReached: true }, { id: 4 } )
		).toContain( 'limit' );
		expect( altBlockedReason( {}, { id: 4 } ) ).toContain( 'set up' );
	} );
} );

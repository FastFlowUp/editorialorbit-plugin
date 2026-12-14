/*
 * Suggested edits in the editor (M1-T82, EO-WF-026): the Suggesting mode in a real Tiptap
 * editor in jsdom, accept and reject, and what the block sync would keep.
 *
 * @covers TC-WF-026 (unit part) typing and deleting while suggesting become `eoInsertion` /
 *         `eoDeletion` marks with the person and time; the text itself isn't changed; the doc
 *         still passes the schema check.
 * @covers TC-WF-026b (unit part) accept and reject one, then all: insertions kept or dropped,
 *         deletions dropped or kept.
 * @covers TC-WF-026c (unit part) the open count matches the server's (one per mark and kind).
 */
jest.mock(
	'@editorialorbit/ui/editor',
	() =>
		new Proxy(
			{},
			{
				get: ( target, key ) =>
					key === '__esModule' ? true : `icon-${ String( key ) }`,
			}
		),
	{ virtual: true }
);

import { Editor } from '@tiptap/core';
import { validateDoc } from '../schema';
import { createExtensions } from '../extensions';
import {
	SKIP_META,
	decideSuggestions,
	isInlineSlice,
	suggestionRange,
	suggestionsOf,
} from '../suggestions';
import { selectionItems, toolbarItems } from '../toolbar';

const TEXT = 'The plan ships in Q4.';

function makeEditor( { suggesting = true, userId = 7 } = {} ) {
	const mode = { suggesting, userId };
	let next = 0;
	const editor = new Editor( {
		element: document.createElement( 'div' ),
		extensions: createExtensions( {
			suggestions: {
				isSuggesting: () => mode.suggesting,
				userId: () => mode.userId,
				now: () => '2026-12-04T10:00:00Z',
				newId: () => `s_${ ++next }`,
			},
		} ),
		content: `<p>${ TEXT }</p>`,
	} );
	return { editor, mode };
}

const at = ( text ) => 1 + TEXT.indexOf( text );
const plain = ( editor ) => editor.state.doc.textContent;

/**
 * The text the post would get: pending insertions left out, deletions kept.
 *
 * @param {Object} editor Tiptap editor.
 * @return {string} Text.
 */
const synced = ( editor ) => {
	let out = '';
	editor.state.doc.descendants( ( node ) => {
		if (
			node.isText &&
			! node.marks.some( ( mark ) => mark.type.name === 'eoInsertion' )
		) {
			out += node.text;
		}
	} );
	return out;
};

describe( 'Suggesting mode', () => {
	let editor;
	let mode;
	beforeEach( () => {
		( { editor, mode } = makeEditor() );
	} );
	afterEach( () => editor.destroy() );

	it( 'marks typed text as an insertion with the person and time', () => {
		editor.commands.setTextSelection( at( 'ships' ) );
		editor.commands.insertContent( 'quietly ' );

		expect( plain( editor ) ).toBe( 'The plan quietly ships in Q4.' );
		expect( synced( editor ) ).toBe( TEXT );
		expect( suggestionsOf( editor.state.doc ) ).toEqual( [
			{
				mark_id: 's_1',
				kind: 'insertion',
				user_id: 7,
				at: '2026-12-04T10:00:00Z',
				text: 'quietly ',
			},
		] );
		expect( validateDoc( editor.getJSON() ).ok ).toBe( true );
	} );

	it( 'keeps typing in one insertion', () => {
		editor.commands.setTextSelection( at( 'ships' ) );
		editor.commands.insertContent( 'qu' );
		editor.commands.insertContent( 'ietly ' );

		const list = suggestionsOf( editor.state.doc );
		expect( list ).toHaveLength( 1 );
		expect( list[ 0 ].text ).toBe( 'quietly ' );
	} );

	it( 'keeps deleted text, marked as a deletion', () => {
		const from = at( 'in Q4' );
		editor.commands.setTextSelection( { from, to: from + 5 } );
		editor.commands.deleteSelection();

		expect( plain( editor ) ).toBe( TEXT );
		expect( synced( editor ) ).toBe( TEXT );
		expect( suggestionsOf( editor.state.doc ) ).toEqual( [
			expect.objectContaining( {
				kind: 'deletion',
				text: 'in Q4',
				user_id: 7,
			} ),
		] );
	} );

	it( 'grows one deletion with repeated backspaces and moves the caret left', () => {
		const end = at( '.' );
		editor.commands.setTextSelection( end );
		for ( let i = 0; i < 2; i++ ) {
			const { from } = editor.state.selection;
			editor.commands.deleteRange( { from: from - 1, to: from } );
		}

		expect( plain( editor ) ).toBe( TEXT );
		const list = suggestionsOf( editor.state.doc );
		expect( list ).toHaveLength( 1 );
		expect( list[ 0 ].text ).toBe( 'Q4' );
		expect( editor.state.selection.from ).toBe( end - 2 );
	} );

	it( 'shows a replacement as a deletion and an insertion', () => {
		const from = at( 'Q4' );
		editor.commands.setTextSelection( { from, to: from + 2 } );
		editor.commands.insertContent( 'October' );

		expect( plain( editor ) ).toBe( 'The plan ships in Q4October.' );
		expect( synced( editor ) ).toBe( TEXT );
		expect(
			suggestionsOf( editor.state.doc ).map( ( item ) => [
				item.kind,
				item.text,
			] )
		).toEqual( [
			[ 'deletion', 'Q4' ],
			[ 'insertion', 'October' ],
		] );
	} );

	it( 'really removes your own pending insertion when you delete it', () => {
		editor.commands.setTextSelection( at( 'ships' ) );
		editor.commands.insertContent( 'quietly ' );
		const from = at( 'ships' );
		editor.commands.deleteRange( { from, to: from + 8 } );

		expect( plain( editor ) ).toBe( TEXT );
		expect( suggestionsOf( editor.state.doc ) ).toEqual( [] );
	} );

	it( 'refuses changes a mark can’t show (new paragraph, formatting)', () => {
		editor.commands.setTextSelection( at( 'ships' ) );
		editor.commands.splitBlock();
		expect( editor.state.doc.childCount ).toBe( 1 );

		editor.commands.setTextSelection( { from: 1, to: 4 } );
		editor.commands.toggleMark( 'bold' );
		expect( editor.getHTML() ).not.toContain( '<strong>' );
	} );

	it( 'doesn’t track loading a doc or changes made in Editing mode', () => {
		editor
			.chain()
			.setMeta( SKIP_META, true )
			.setContent( '<p>Loaded text.</p>', false )
			.run();
		expect( suggestionsOf( editor.state.doc ) ).toEqual( [] );

		mode.suggesting = false;
		editor.commands.setTextSelection( 1 );
		editor.commands.insertContent( 'Plain ' );
		expect( plain( editor ) ).toBe( 'Plain Loaded text.' );
		expect( suggestionsOf( editor.state.doc ) ).toEqual( [] );
	} );

	it( 'undo removes a suggestion in one step', () => {
		editor.commands.setTextSelection( at( 'ships' ) );
		editor.commands.insertContent( 'quietly ' );
		editor.commands.undo();

		expect( plain( editor ) ).toBe( TEXT );
		expect( suggestionsOf( editor.state.doc ) ).toEqual( [] );
	} );
} );

describe( 'accept and reject', () => {
	let editor;
	beforeEach( () => {
		( { editor } = makeEditor() );
		// Insertion s_1 ("quietly "), deletion s_2 ("in Q4"), insertion s_3 ("!").
		editor.commands.setTextSelection( at( 'ships' ) );
		editor.commands.insertContent( 'quietly ' );
		const from = editor.state.doc.textContent.indexOf( 'in Q4' ) + 1;
		editor.commands.setTextSelection( { from, to: from + 5 } );
		editor.commands.deleteSelection();
		editor.commands.setTextSelection( editor.state.doc.content.size - 1 );
		editor.commands.insertContent( '!' );
	} );
	afterEach( () => editor.destroy() );

	it( 'counts one suggestion per mark and kind', () => {
		expect( suggestionsOf( editor.getJSON() ) ).toHaveLength( 3 );
		expect( suggestionsOf( editor.state.doc ) ).toHaveLength( 3 );
	} );

	it( 'accepts one and rejects another', () => {
		decideSuggestions( editor, [
			{ mark_id: 's_1', decision: 'accept' },
			{ mark_id: 's_2', decision: 'reject' },
		] );

		expect( plain( editor ) ).toBe( 'The plan quietly ships in Q4.!' );
		expect( synced( editor ) ).toBe( 'The plan quietly ships in Q4.' );
		expect(
			suggestionsOf( editor.state.doc ).map( ( item ) => item.mark_id )
		).toEqual( [ 's_3' ] );
	} );

	it( 'accepts all: deletions go, insertions stay', () => {
		decideSuggestions(
			editor,
			suggestionsOf( editor.state.doc ).map( ( item ) => ( {
				mark_id: item.mark_id,
				decision: 'accept',
			} ) )
		);

		expect( plain( editor ) ).toBe( 'The plan quietly ships .!' );
		expect( suggestionsOf( editor.state.doc ) ).toEqual( [] );
	} );

	it( 'rejects all: back to the original text', () => {
		decideSuggestions(
			editor,
			suggestionsOf( editor.state.doc ).map( ( item ) => ( {
				mark_id: item.mark_id,
				decision: 'reject',
			} ) )
		);

		expect( plain( editor ) ).toBe( TEXT );
		expect( suggestionsOf( editor.state.doc ) ).toEqual( [] );
	} );

	it( 'finds a suggestion’s range', () => {
		const range = suggestionRange( editor, 's_1' );
		expect( editor.state.doc.textBetween( range.from, range.to ) ).toBe(
			'quietly '
		);
		expect( suggestionRange( editor, 'missing' ) ).toBeNull();
	} );
} );

describe( 'hover titles', () => {
	it( 'names who suggested it and when', () => {
		const editor = new Editor( {
			element: document.createElement( 'div' ),
			extensions: createExtensions( {
				suggestions: {
					isSuggesting: () => true,
					userId: () => 7,
					now: () => '2026-12-04T10:00:00Z',
					newId: () => 's_t',
					describe: ( attrs, kind ) =>
						`${ kind } by ${ attrs.user_id } at ${ attrs.at }`,
				},
			} ),
			content: `<p>${ TEXT }</p>`,
		} );
		editor.commands.setTextSelection( at( 'ships' ) );
		editor.commands.insertContent( 'quietly ' );

		const titled = editor.view.dom.querySelector( '[title]' );
		expect( titled.getAttribute( 'title' ) ).toBe(
			'insertion by 7 at 2026-12-04T10:00:00Z'
		);
		expect(
			titled.closest( 'ins' ) || titled.querySelector( 'ins' )
		).toBeTruthy();
		editor.destroy();
	} );
} );

describe( 'toolbars while suggesting', () => {
	it( 'keep Undo, Redo and Comment only', () => {
		const { editor } = makeEditor();
		const noop = () => {};
		const top = toolbarItems( editor, {
			onLink: noop,
			onImage: noop,
			onEmbed: noop,
			suggesting: true,
		} );
		expect(
			top
				.filter( ( item ) => item.group !== 'history' )
				.every( ( item ) => item.isDisabled )
		).toBe( true );
		const floating = selectionItems( editor, {
			onLink: noop,
			onComment: noop,
			canComment: true,
			suggesting: true,
		} );
		expect( floating.map( ( item ) => item.id ) ).toEqual( [ 'comment' ] );
		editor.destroy();
	} );
} );

describe( 'isInlineSlice', () => {
	it( 'tells text from blocks', () => {
		const { editor } = makeEditor( { suggesting: false } );
		const doc = editor.state.doc;
		expect( isInlineSlice( doc.slice( 2, 6 ) ) ).toBe( true );
		expect( isInlineSlice( doc.slice( 0, doc.content.size ) ) ).toBe(
			false
		);
		editor.destroy();
	} );
} );

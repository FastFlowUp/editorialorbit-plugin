/*
 * Comments anchored to text in the editor (M1-T81, EO-WF-025): the `eoComment` mark in a real
 * Tiptap editor in jsdom, the selection toolbar's Comment and the highlight CSS.
 *
 * @covers TC-WF-025 (unit part) a selection becomes an `eoComment` mark with a mark ID and the
 *         quote of the selected words; the doc still passes the schema check; open anchors
 *         are highlighted.
 * @covers TC-WF-025b (unit part) the anchor follows edits inside and around it, typing at its
 *         edge doesn't grow it, and deleting its text removes it (so the comment is orphaned).
 * @covers TC-WF-025c (unit part) only open anchors are highlighted: a resolved one isn't.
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
	addCommentMark,
	anchorStyles,
	isMarkId,
	markRange,
	selectionAnchor,
} from '../comments';
import { selectionItems } from '../toolbar';
import { anchorIdsOf } from '../../common/comments/anchors';

const TEXT = 'Onboarding time fell by 40% in six weeks.';

function makeEditor( content = `<p>${ TEXT }</p>` ) {
	return new Editor( {
		element: document.createElement( 'div' ),
		extensions: createExtensions(),
		content,
	} );
}

/**
 * Positions of a substring in the first paragraph (text starts at 1).
 *
 * @param {string} text Substring of TEXT.
 * @return {{from: number, to: number}} Range.
 */
const span = ( text ) => {
	const from = 1 + TEXT.indexOf( text );
	return { from, to: from + text.length };
};

describe( 'comment marks', () => {
	let editor;
	afterEach( () => editor?.destroy() );

	it( 'anchors a selection with a mark ID and keeps the doc valid', () => {
		editor = makeEditor();
		editor.commands.setTextSelection( span( 'fell by 40%' ) );
		const anchor = selectionAnchor( editor );
		expect( anchor ).toEqual( {
			...span( 'fell by 40%' ),
			quote: 'fell by 40%',
		} );

		expect( addCommentMark( editor, anchor, 'c_abc123' ) ).toBe( true );
		const doc = editor.getJSON();
		expect( validateDoc( doc ) ).toEqual( { ok: true } );
		expect( [ ...anchorIdsOf( doc ) ] ).toEqual( [ 'c_abc123' ] );
		expect( markRange( editor, 'c_abc123' ) ).toEqual(
			span( 'fell by 40%' )
		);
		expect( editor.getHTML() ).toContain(
			'<span data-eo-comment="c_abc123" class="eo-editor__comment">fell by 40%</span>'
		);
	} );

	it( 'refuses bad mark IDs and empty selections', () => {
		editor = makeEditor();
		expect( addCommentMark( editor, span( 'fell' ), 'bad id;' ) ).toBe(
			false
		);
		expect( addCommentMark( editor, { from: 3, to: 3 }, 'c_1' ) ).toBe(
			false
		);
		editor.commands.setTextSelection( 4 );
		expect( selectionAnchor( editor ) ).toBeNull();
		expect( isMarkId( 'c_9f2' ) ).toBe( true );
		expect( isMarkId( 'x'.repeat( 65 ) ) ).toBe( false );
	} );

	it( 'reads the mark back from HTML, and ignores spans with a bad ID', () => {
		editor = makeEditor(
			'<p>A <span data-eo-comment="c_1">quoted</span> and <span data-eo-comment="no way">plain</span></p>'
		);
		expect( [ ...anchorIdsOf( editor.getJSON() ) ] ).toEqual( [ 'c_1' ] );
	} );

	it( 'follows edits inside and before the range; typing at its end does not grow it', () => {
		editor = makeEditor();
		addCommentMark( editor, span( 'fell by 40%' ), 'c_1' );
		const before = markRange( editor, 'c_1' );

		// Inside the range.
		editor.view.dispatch(
			editor.state.tr.insertText( 'nearly ', before.from + 5 )
		);
		expect( markRange( editor, 'c_1' ) ).toEqual( {
			from: before.from,
			to: before.to + 7,
		} );

		// Before it: the range moves.
		editor.view.dispatch( editor.state.tr.insertText( 'Our ', 1 ) );
		const moved = markRange( editor, 'c_1' );
		expect( moved ).toEqual( {
			from: before.from + 4,
			to: before.to + 11,
		} );
		expect( editor.state.doc.textBetween( moved.from, moved.to ) ).toBe(
			'fell nearly by 40%'
		);

		// At its end: typed text isn't commented.
		editor.commands.setTextSelection( moved.to );
		editor.view.dispatch( editor.state.tr.insertText( '!' ) );
		expect( markRange( editor, 'c_1' ) ).toEqual( moved );
	} );

	it( 'is gone when its text is deleted', () => {
		editor = makeEditor();
		addCommentMark( editor, span( 'fell by 40%' ), 'c_1' );
		const range = markRange( editor, 'c_1' );
		editor.commands.deleteRange( range );
		expect( markRange( editor, 'c_1' ) ).toBeNull();
		expect( anchorIdsOf( editor.getJSON() ).size ).toBe( 0 );
		// Undo brings it back.
		editor.commands.undo();
		expect( markRange( editor, 'c_1' ) ).toEqual( range );
	} );

	it( 'lets two comments cover the same words', () => {
		editor = makeEditor();
		addCommentMark( editor, span( 'fell by 40%' ), 'c_1' );
		addCommentMark( editor, span( 'by 40% in six' ), 'c_2' );
		expect( markRange( editor, 'c_1' ) ).toEqual( span( 'fell by 40%' ) );
		expect( markRange( editor, 'c_2' ) ).toEqual( span( 'by 40% in six' ) );
		expect( validateDoc( editor.getJSON() ) ).toEqual( { ok: true } );
	} );
} );

describe( 'anchorStyles', () => {
	it( 'highlights open anchors only, and the active one more', () => {
		const css = anchorStyles( 'eo-write-canvas', [ 'c_1', 'c_2' ], 'c_2' );
		expect( css ).toContain( '#eo-write-canvas [data-eo-comment="c_1"]' );
		expect( css ).toContain( '#eo-write-canvas [data-eo-comment="c_2"]' );
		expect( css.match( /c_2/g ) ).toHaveLength( 2 );
		expect( anchorStyles( 'eo-write-canvas', [], 'c_1' ) ).toBe( '' );
		// A resolved (not open) anchor isn't ringed either.
		expect( anchorStyles( 'x', [ 'c_1' ], 'c_9' ) ).not.toContain( 'c_9' );
		// Nothing odd gets into the CSS.
		expect( anchorStyles( 'x', [ 'c_1"]{}*{' ] ) ).toBe( '' );
	} );
} );

describe( 'selection toolbar Comment', () => {
	let editor;
	afterEach( () => editor?.destroy() );

	it( 'is there only when the screen takes comments, and needs text', () => {
		editor = makeEditor();
		const onLink = jest.fn();
		expect(
			selectionItems( editor, { onLink } ).map( ( item ) => item.id )
		).toEqual( [ 'bold', 'italic', 'link' ] );

		const onComment = jest.fn();
		const items = selectionItems( editor, {
			onLink,
			onComment,
			canComment: false,
		} );
		const comment = items.find( ( item ) => item.id === 'comment' );
		expect( comment ).toMatchObject( {
			label: 'Comment',
			icon: 'icon-IconAddComment',
			isDisabled: true,
		} );
		expect( comment.shortcut ).toMatch( /⌥M$/ );

		const ready = selectionItems( editor, {
			onLink,
			onComment,
			canComment: true,
		} ).find( ( item ) => item.id === 'comment' );
		expect( ready.isDisabled ).toBe( false );
		ready.onSelect();
		expect( onComment ).toHaveBeenCalled();
	} );
} );

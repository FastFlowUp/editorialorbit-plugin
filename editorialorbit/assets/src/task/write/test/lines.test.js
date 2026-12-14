/*
 * Write tab lines and the open editor (EO-SET-018 AC4, M3-T42).
 *
 * @covers TC-SET-018g (unit part) a registered line renders above the strip; queued lines register.
 */
// eslint-disable-next-line import/no-extraneous-dependencies
import { render, screen } from '@testing-library/react';
import {
	WriteLines,
	registerLine,
	resetLines,
	setActiveEditor,
} from '../lines';

describe( 'WriteLines', () => {
	afterEach( () => resetLines() );

	it( 'renders registered lines in order and skips empty ones', () => {
		registerLine( { key: 'b', order: 20, render: () => 'Second' } );
		registerLine( { key: 'a', order: 10, render: () => 'First' } );
		registerLine( { key: 'c', render: () => null } );
		render( <WriteLines task={ { id: 1 } } /> );
		const lines = screen.getAllByText( /First|Second/ );
		expect( lines.map( ( line ) => line.textContent ) ).toEqual( [
			'First',
			'Second',
		] );
	} );

	it( 'shares the open editor', () => {
		const editor = { insertParagraph: jest.fn() };
		setActiveEditor( editor );
		expect( window.editorialOrbit.write.editor() ).toBe( editor );
		setActiveEditor( null );
		expect( window.editorialOrbit.write.editor() ).toBeNull();
	} );
} );

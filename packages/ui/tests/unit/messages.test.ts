/**
 * @jest-environment node
 *
 * @covers TC-DS-013c No __() in the package; built-in strings come from messages,
 *                    and missing ones fall back to English with a development warning.
 */
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join, resolve } from 'node:path';
import {
	defaultMessages,
	formatMessage,
	messageKeys,
	resolveMessages,
} from '../../src/provider/messages';

const SRC = resolve( __dirname, '../../src' );

function sourceFiles( dir: string ): string[] {
	return readdirSync( dir ).flatMap( ( name ) => {
		const path = join( dir, name );
		if ( statSync( path ).isDirectory() ) {
			return sourceFiles( path );
		}
		return /\.(t|j)sx?$/.test( name ) ? [ path ] : [];
	} );
}

describe( 'messages', () => {
	it( 'has no translation calls in the package source', () => {
		for ( const file of sourceFiles( SRC ) ) {
			const code = readFileSync( file, 'utf8' );
			expect( {
				file,
				match: code.match( /\b(__|_n|_x|_nx)\(/ ),
			} ).toEqual( {
				file,
				match: null,
			} );
		}
	} );

	it( 'falls back to English for missing keys and warns once in strict mode', () => {
		const warn = jest.fn();
		const messages = resolveMessages(
			{ close: 'Schließen', undo: '' },
			{ strict: true, warn }
		);
		expect( messages.close ).toBe( 'Schließen' );
		expect( messages.undo ).toBe( defaultMessages.undo );
		expect( messages.cancel ).toBe( 'Cancel' );
		expect( warn ).toHaveBeenCalledTimes( 1 );
		expect( warn.mock.calls[ 0 ][ 0 ] ).toContain( 'undo' );
		expect( Object.keys( messages ).sort() ).toEqual(
			[ ...messageKeys ].sort()
		);
	} );

	it( 'does not warn outside strict mode', () => {
		const warn = jest.fn();
		resolveMessages( {}, { strict: false, warn } );
		expect( warn ).not.toHaveBeenCalled();
	} );

	it( 'fills placeholders', () => {
		expect(
			formatMessage( defaultMessages.movedTo, {
				column: 'In review',
				position: 2,
				total: 5,
			} )
		).toBe( 'Moved to In review, position 2 of 5' );
		expect( formatMessage( 'Remove {label}', {} ) ).toBe(
			'Remove {label}'
		);
	} );
} );

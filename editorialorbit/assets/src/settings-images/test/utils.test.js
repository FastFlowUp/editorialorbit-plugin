/**
 * Settings › Images helpers (TC-IMG-001b, 001d, 003e, 012b, 014c).
 */
import {
	cantWrite,
	editorLine,
	formatBytes,
	formatEta,
	pillState,
	progressText,
	ratioText,
	resizeErrors,
	savedPercent,
	sizeSlug,
	usedForText,
	validateSize,
} from '../utils';

describe( 'settings-images utils', () => {
	it( 'labels each pill with text (TC-IMG-001b, 001h)', () => {
		expect( pillState( { read: true, write: true } ).word ).toBe( 'Yes' );
		expect( pillState( { read: true, write: false } ) ).toEqual( {
			word: 'Read only',
			tone: 'read',
		} );
		expect( pillState( undefined ).tone ).toBe( 'no' );
		expect(
			editorLine( { editor: 'imagick', editor_version: '7.1.1' } )
		).toBe( 'Imagick 7.1.1' );
		expect( editorLine( { editor: null } ) ).toBe( 'No image tools' );
	} );

	it( 'says why a format is off (TC-IMG-001d)', () => {
		expect( cantWrite( 'avif' ) ).toContain(
			'add AVIF support to Imagick or GD'
		);
		expect( cantWrite( 'webp' ) ).toContain( 'WebP' );
	} );

	it( 'checks resize limits (TC-IMG-003e)', () => {
		expect(
			resizeErrors( { on: true, max_width: 639, max_height: 8001 } )
		).toEqual( {
			max_width: 'Use 640 to 8000 pixels.',
			max_height: 'Use 640 to 8000 pixels.',
		} );
		expect(
			resizeErrors( { on: false, max_width: 1, max_height: 1 } )
		).toEqual( {} );
	} );

	it( 'shows the ratio and machine name while typing (TC-IMG-012b)', () => {
		expect( ratioText( 1200, 400 ) ).toBe( '3 : 1' );
		expect( ratioText( 1200, 630 ) ).toBe( '1.9 : 1' );
		expect( ratioText( 1080, 1080 ) ).toBe( '1 : 1' );
		expect( ratioText( 1201, 631 ) ).toBe( '1.9 : 1' );
		expect( ratioText( '', 1 ) ).toBe( '' );
		expect( sizeSlug( 'Newsletter banner' ) ).toBe(
			'eorb-newsletter-banner'
		);
		expect( sizeSlug( 'É' ) ).toBe( 'eorb-size' );
	} );

	it( 'validates the size drawer (TC-IMG-012b)', () => {
		const presets = [ { slug: 'hero', name: 'Hero' } ];
		expect(
			validateSize(
				{ name: 'Hero', width: 15, height: 6001 },
				presets,
				null
			)
		).toEqual( {
			name: 'There’s already a size called Hero.',
			width: 'Width must be between 16 and 6000',
			height: 'Height must be between 16 and 6000',
		} );
		expect(
			validateSize(
				{ name: 'N', width: 100, height: 100 },
				presets,
				null
			).name
		).toBe( 'Use 2 to 40 characters.' );
		expect(
			validateSize(
				{ name: 'Hero', width: 100, height: 100 },
				presets,
				'hero'
			)
		).toEqual( {} );
		expect( usedForText( [ 'social' ] ) ).toBe( 'Social share image' );
		expect( usedForText( [] ) ).toBe( 'Blocks only' );
	} );

	it( 'formats savings and time (TC-IMG-004c, 014c)', () => {
		expect( formatBytes( 1887437 ) ).toBe( '1.8 MB' );
		expect( formatBytes( 512 ) ).toBe( '512 B' );
		expect( savedPercent( 1000, 380 ) ).toBe( 62 );
		expect( savedPercent( 1000, 1200 ) ).toBe( 0 );
		expect( formatEta( 30 ) ).toBe( 'less than a minute' );
		expect( formatEta( 600 ) ).toBe( 'about 10 min' );
		expect( formatEta( 3 * 3600 + 120 ) ).toBe( 'about 3 hours' );
		expect( formatEta( 3600 + 50 * 60 ) ).toBe( 'about 1 h 50 min' );
		expect(
			progressText( {
				done: 3418,
				failed: 2,
				total: 8412,
				eta_seconds: 6600,
			} )
		).toBe( '3,420 of 8,412 · about 1 h 50 min left' );
	} );
} );

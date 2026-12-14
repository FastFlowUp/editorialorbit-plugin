/**
 * The browser crop box matches the server's (TC-IMG-013b, TC-IMG-013d; images.md §5.1).
 */
import table from '../../../../tests/fixtures/crop-boxes.json';
import { cropBox, nudge, previewStyle } from '../cropBox';

describe( 'cropBox', () => {
	it( 'gives the same box as Presets\\CropBox for every fixture', () => {
		expect( table.cases.length ).toBeGreaterThanOrEqual( 40 );
		table.cases.forEach( ( item ) => {
			expect(
				cropBox(
					item.orig[ 0 ],
					item.orig[ 1 ],
					item.dest[ 0 ],
					item.dest[ 1 ],
					item.focal
				)
			).toEqual( item.expect );
		} );
	} );

	it( 'moves 1% per arrow and 10% with Shift', () => {
		let point = { x: 0.5, y: 0.5 };
		for ( let i = 0; i < 12; i++ ) {
			point = nudge( point, 'ArrowRight', false );
			point = nudge( point, 'ArrowUp', false );
		}
		point = nudge( point, 'ArrowLeft', true );
		expect( point ).toEqual( { x: 0.52, y: 0.38 } );
		expect( nudge( { x: 0, y: 1 }, 'ArrowDown', true ) ).toEqual( {
			x: 0,
			y: 1,
		} );
		expect( nudge( point, 'Enter', false ) ).toBeNull();
	} );

	it( 'positions the preview image', () => {
		expect(
			previewStyle( { x: 0, y: 425, w: 6000, h: 3150 }, 6000, 4000 )
		).toEqual( {
			width: '100%',
			height: `${ ( 4000 / 3150 ) * 100 }%`,
			left: '0%',
			top: `${ ( -425 / 3150 ) * 100 }%`,
		} );
	} );
} );

/*
 * Image sizes and the focal point in Edit image (EO-WF-046).
 *
 * @covers TC-WF-046 (unit part) after the basic ratios the Image sizes list has Social, Hero,
 *         Square, Newsletter; Hero sets its ratio, a box around the focal point and 1920 × 800.
 */
// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render, screen } from '@testing-library/react';
import { makeFocal, makeSizes, resetCaches } from '../CropExtras';
import { focalInSpace, sizeBox } from '../../image-tools/focal';
import { editBody, initialState, setPreset } from '../../task/featured/crop';

jest.mock( '@editorialorbit/ui', () => require( './support/ui' ), {
	virtual: true,
} );

const PRESETS = [
	{
		size: 'eorb-social',
		name: 'Social',
		width: 1200,
		height: 630,
		crop: true,
		enabled: true,
	},
	{
		size: 'eorb-hero',
		name: 'Hero',
		width: 1920,
		height: 800,
		crop: true,
		enabled: true,
	},
	{
		size: 'eorb-square',
		name: 'Square',
		width: 1080,
		height: 1080,
		crop: true,
		enabled: true,
	},
	{
		size: 'eorb-wide',
		name: 'Wide',
		width: 2000,
		height: 600,
		crop: true,
		enabled: false,
	},
	{
		size: 'eorb-newsletter',
		name: 'Newsletter',
		width: 600,
		height: 300,
		crop: true,
		enabled: true,
	},
];

const flush = () => act( () => new Promise( ( r ) => setTimeout( r, 0 ) ) );

const api = jest.fn( async ( path ) => {
	if ( path === '/images/presets' ) {
		return PRESETS;
	}
	if ( path === '/images/41' ) {
		return { focal_point: { x: 0.58, y: 0.42 } };
	}
	throw new Error( path );
} );

beforeEach( () => {
	resetCaches();
	api.mockClear();
} );

describe( 'Image sizes', () => {
	it( 'lists enabled cropping sizes and places the box around the focal point', async () => {
		const Sizes = makeSizes( api );
		const onPick = jest.fn();
		const state = initialState( 4000, 3000 );
		render(
			<Sizes
				image={ { attachment_id: 41 } }
				state={ state }
				onPick={ onPick }
			/>
		);
		await flush();
		const labels = [ ...document.querySelectorAll( 'option' ) ]
			.map( ( option ) => option.textContent )
			.slice( 1 );
		expect( labels ).toEqual( [
			'Social · 1200 × 630',
			'Hero · 1920 × 800',
			'Square · 1080 × 1080',
			'Newsletter · 600 × 300',
		] );
		expect( screen.getByText( 'Image sizes' ) ).toBeTruthy();

		fireEvent.change( document.querySelector( 'select' ), {
			target: { value: 'eorb-hero' },
		} );
		await flush();
		const pick = onPick.mock.calls[ 0 ][ 0 ];
		expect( pick ).toMatchObject( {
			key: 'eorb-hero',
			width: 1920,
			height: 800,
		} );
		expect( pick.crop ).toEqual(
			sizeBox(
				{ width: 4000, height: 3000 },
				{ width: 1920, height: 800 },
				{ x: 0.58, y: 0.42 }
			)
		);
		expect( pick.crop.w / pick.crop.h ).toBeCloseTo( 2.4, 2 );

		const next = setPreset( state, pick );
		expect( next.ratio ).toBe( 'eorb-hero' );
		expect( next.size ).toEqual( { width: 1920, height: 800 } );
		expect( editBody( next ).preset ).toBe( 'eorb-hero' );
	} );

	it( 'shows nothing without cropping sizes', async () => {
		const Sizes = makeSizes( async () => [] );
		const { container } = render(
			<Sizes
				image={ { id: 2 } }
				state={ initialState( 100, 100 ) }
				onPick={ jest.fn() }
			/>
		);
		await flush();
		expect( container.innerHTML ).toBe( '' );
	} );
} );

describe( 'Focal marker in Edit image', () => {
	it( 'turns with the picture', async () => {
		const Focal = makeFocal( api );
		const state = { ...initialState( 400, 200 ), rotate: 90 };
		const { container } = render(
			<Focal image={ { attachment_id: 41 } } state={ state } />
		);
		await flush();
		const marker = container.querySelector( '.eo-image-edit__focal' );
		expect( parseFloat( marker.style.left ) ).toBeCloseTo( 58 );
		expect( parseFloat( marker.style.top ) ).toBeCloseTo( 58 );
		expect( marker.getAttribute( 'aria-label' ) ).toBe(
			'Focal point, 58% across, 42% down'
		);
	} );

	it( 'maps like the server', () => {
		const point = { x: 0.2, y: 0.1 };
		expect( focalInSpace( point, 90 ) ).toEqual( { x: 0.9, y: 0.2 } );
		expect( focalInSpace( point, 180 ).x ).toBeCloseTo( 0.8 );
		expect( focalInSpace( point, 270 ) ).toEqual( { x: 0.1, y: 0.8 } );
		expect( focalInSpace( point, 0, { h: true, v: true } ).y ).toBeCloseTo(
			0.9
		);
	} );
} );

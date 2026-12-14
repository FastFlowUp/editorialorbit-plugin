/*
 * Edit image maths (M1-T136, SCR-WF-23, crop.js).
 *
 * @covers TC-WF-045 (unit part) 1.91:1 keeps its shape while dragging; Width 1200 with Lock
 *         ratio on gives Height 628; the body has the crop in original pixels and the resize.
 * @covers TC-WF-045d (unit part) Reset is the original with no changes; with the lock off
 *         Height stays and the crop box follows the new ratio.
 * @covers TC-WF-045f (unit part) a 300 × 150 result is "small"; it still saves.
 * @covers TC-WF-045g (unit part) arrows move the box, Alt+arrows resize it, within the image.
 */
import {
	clampBox,
	editBody,
	hasChanges,
	initialState,
	isSmall,
	keyCrop,
	mirror,
	resizeBox,
	resultSize,
	setCrop,
	setRatio,
	setSize,
	sizeError,
	spaceOf,
	turn,
} from '../crop';

const inside = ( state ) => {
	const space = spaceOf( state );
	const { x, y, w, h } = state.crop;
	return x >= 0 && y >= 0 && x + w <= space.width && y + h <= space.height;
};

describe( 'crop', () => {
	it( 'starts on the whole image with nothing changed', () => {
		const state = initialState( 2400, 1500 );
		expect( state.crop ).toEqual( { x: 0, y: 0, w: 2400, h: 1500 } );
		expect( hasChanges( state ) ).toBe( false );
		expect( resultSize( state ) ).toEqual( { width: 2400, height: 1500 } );
	} );

	it( 'takes a ratio centred on the box and keeps it while resizing', () => {
		const state = setRatio( initialState( 2400, 1500 ), '1.91:1' );
		expect( state.crop.w ).toBe( 2400 );
		expect( state.crop.h ).toBe( 1257 );
		expect( state.crop.y ).toBe( Math.round( ( 1500 - 1257 ) / 2 ) );

		const box = resizeBox(
			state.crop,
			'se',
			-600,
			-10,
			spaceOf( state ),
			1.91
		);
		expect( Math.abs( box.w / box.h - 1.91 ) ).toBeLessThan( 0.01 );
		expect( box.x ).toBe( state.crop.x );
		expect( box.y ).toBe( state.crop.y );

		const square = setRatio( state, '1:1' );
		expect( square.crop.w ).toBe( square.crop.h );
		expect( inside( square ) ).toBe( true );
	} );

	it( 'follows the ratio with the lock on: Width 1200 gives Height 628', () => {
		const state = setSize(
			setRatio( initialState( 2400, 1500 ), '1.91:1' ),
			'width',
			'1200'
		);
		expect( resultSize( state ) ).toEqual( { width: 1200, height: 628 } );
		expect( sizeError( state ) ).toBe( '' );
		expect( editBody( state ) ).toEqual( {
			crop: { x: 0, y: 122, w: 2400, h: 1257 },
			rotate: 0,
			flip: { h: false, v: false },
			resize: { width: 1200, height: 628 },
		} );
	} );

	it( 'keeps Height with the lock off and reshapes the box', () => {
		let state = initialState( 2400, 1500 );
		state = { ...state, lock: false };
		state = setSize( state, 'width', '1500' );
		expect( resultSize( state ) ).toEqual( { width: 1500, height: 1500 } );
		expect( state.crop.w ).toBe( state.crop.h );
		expect( inside( state ) ).toBe( true );
	} );

	it( 'refuses a result larger than the crop or outside 16–6000', () => {
		const state = setSize( initialState( 1920, 1080 ), 'width', '3000' );
		expect( sizeError( state ) ).toBe(
			'Can’t be larger than the crop (1920 × 1080).'
		);
		expect( sizeError( setSize( state, 'width', '10' ) ) ).toBe(
			'Use sizes from 16 to 6000 pixels.'
		);
	} );

	it( 'flags a small result but lets it save', () => {
		const state = setCrop( initialState( 2400, 1500 ), {
			x: 10,
			y: 10,
			w: 300,
			h: 150,
		} );
		expect( isSmall( state ) ).toBe( true );
		expect( sizeError( state ) ).toBe( '' );
		expect( hasChanges( state ) ).toBe( true );
	} );

	it( 'turns and mirrors with the box inside the image', () => {
		let state = setCrop( initialState( 2400, 1500 ), {
			x: 100,
			y: 200,
			w: 800,
			h: 400,
		} );
		state = turn( state, 'right' );
		expect( state.rotate ).toBe( 90 );
		expect( spaceOf( state ) ).toEqual( { width: 1500, height: 2400 } );
		expect( state.crop ).toEqual( { x: 900, y: 100, w: 400, h: 800 } );
		expect( inside( state ) ).toBe( true );

		state = mirror( state, 'v' );
		expect( state.flip ).toEqual( { h: false, v: true } );
		expect( state.crop.y ).toBe( 2400 - 100 - 800 );

		// With one flip on, a visible turn right is a turn left of the original.
		const turned = turn( state, 'right' );
		expect( turned.rotate ).toBe( 0 );
		expect( inside( turned ) ).toBe( true );

		// Reset is the original again.
		expect( hasChanges( initialState( 2400, 1500 ) ) ).toBe( false );
	} );

	it( 'moves with arrows and resizes with Alt+arrows, never outside', () => {
		const state = setCrop( initialState( 1000, 800 ), {
			x: 0,
			y: 0,
			w: 400,
			h: 300,
		} );
		expect(
			keyCrop( state, { key: 'ArrowRight', shiftKey: true }, 2 ).crop.x
		).toBe( 20 );
		expect( keyCrop( state, { key: 'ArrowLeft' }, 2 ).crop.x ).toBe( 0 );
		const bigger = keyCrop( state, { key: 'ArrowDown', altKey: true }, 1 );
		expect( bigger.crop ).toEqual( { x: 0, y: 0, w: 400, h: 301 } );
		expect( keyCrop( state, { key: 'a' }, 1 ) ).toBeNull();

		const ratio = setRatio( state, '1:1' );
		const grown = keyCrop(
			setCrop( ratio, { x: 0, y: 0, w: 300, h: 300 } ),
			{ key: 'ArrowRight', altKey: true, shiftKey: true },
			1
		);
		expect( grown.crop.w ).toBe( grown.crop.h );
		expect( grown.crop.w ).toBe( 310 );
	} );

	it( 'keeps boxes whole and inside', () => {
		expect(
			clampBox(
				{ x: -5.4, y: 900, w: 120.6, h: 50 },
				{ width: 100, height: 100 }
			)
		).toEqual( { x: 0, y: 50, w: 100, h: 50 } );
	} );
} );

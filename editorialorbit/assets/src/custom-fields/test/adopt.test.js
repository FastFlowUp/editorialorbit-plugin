/*
 * Custom fields as native WordPress custom fields (EO-SET-019, SCR-SET-03, M9-T01).
 *
 * @covers TC-SET-019d (unit part) an existing custom field is offered with its key, posts and
 *                     guessed type; picking it opens the editor with the key locked and
 *                     `source: meta` sent; an underscore key is allowed only when adopted.
 * @covers TC-SET-019e (unit part) ACF fields are grouped, unsupported ones can't be picked,
 *                     and picking one sends `source: acf` with the ACF key.
 * @covers TC-SET-019f (unit part) the move banner says how far it is, or what was kept.
 */
// eslint-disable-next-line import/no-extraneous-dependencies
import { render, screen, waitFor, fireEvent } from '@testing-library/react';

jest.mock( '@editorialorbit/ui', () => require( './support/ui' ), {
	virtual: true,
} );

import AdoptField from '../AdoptField';
import MoveNotice from '../MoveNotice';
import {
	ADOPT_KEY_PATTERN,
	KEY_PATTERN,
	bodyFrom,
	draftFrom,
	labelFromKey,
	matchCandidates,
	moveNotice,
	postsText,
	presetFromAcf,
	presetFromCustomField,
	validateDraft,
} from '../utils';

const postTypes = [
	{ value: 'post', label: 'Posts' },
	{ value: 'page', label: 'Pages' },
];

const existing = {
	custom_fields: [
		{
			key: '_legacy_price',
			posts: 12,
			type: 'number',
			choices: [],
			example: '12.50',
		},
		{
			key: 'subtitle',
			posts: 1,
			type: 'text',
			choices: [],
			example: 'A short line',
		},
	],
	acf: {
		active: true,
		groups: [
			{
				key: 'group_story',
				title: 'Story details',
				fields: [
					{
						key: 'field_market',
						name: 'market',
						label: 'Market',
						acf_type: 'select',
						type: 'dropdown',
						choices: [ 'emea', 'apac' ],
						used: false,
						adoptable: true,
					},
					{
						key: 'field_rows',
						name: 'rows',
						label: 'Rows',
						acf_type: 'repeater',
						type: null,
						choices: [],
						used: false,
						adoptable: false,
					},
				],
			},
		],
	},
};

beforeEach( () => {
	window.editorialOrbitPro = {
		customFields: { postTypes, acfActive: true },
	};
} );

describe( 'adopting custom fields: helpers', () => {
	it( 'allows a leading underscore only for adopted keys', () => {
		expect( KEY_PATTERN.test( '_legacy_price' ) ).toBe( false );
		expect( ADOPT_KEY_PATTERN.test( '_legacy_price' ) ).toBe( true );
		expect( ADOPT_KEY_PATTERN.test( 'Legacy-Price' ) ).toBe( false );

		const adopted = draftFrom(
			null,
			postTypes,
			presetFromCustomField( existing.custom_fields[ 0 ], [ 'post' ] )
		);
		expect( adopted ).toMatchObject( {
			key: '_legacy_price',
			label: 'Legacy price',
			type: 'number',
			source: 'meta',
			post_types: [ 'post' ],
		} );
		expect( validateDraft( adopted, [], true ) ).toEqual( {} );
		expect(
			validateDraft( { ...adopted, source: 'new' }, [], true ).key
		).toMatch( /Start with a letter/ );
		expect( bodyFrom( adopted, true ) ).toMatchObject( {
			key: '_legacy_price',
			source: 'meta',
			acf_field_key: null,
		} );
		// A new field sends no source.
		expect(
			bodyFrom( { ...draftFrom( null, postTypes ), key: 'x' }, true )
				.source
		).toBeUndefined();
	} );

	it( 'takes an ACF field’s name, type, choices and key', () => {
		const acf = draftFrom(
			null,
			postTypes,
			presetFromAcf( existing.acf.groups[ 0 ].fields[ 0 ], [ 'post' ] )
		);
		expect( acf ).toMatchObject( {
			key: 'market',
			label: 'Market',
			type: 'dropdown',
			choices: [ 'emea', 'apac' ],
			source: 'acf',
			use_acf: true,
			acf_field_key: 'field_market',
		} );
		expect( validateDraft( acf, [], true ) ).toEqual( {} );
		expect( bodyFrom( acf, true ) ).toMatchObject( {
			source: 'acf',
			acf_field_key: 'field_market',
		} );
	} );

	it( 'names, counts and searches', () => {
		expect( labelFromKey( '__hero_image-url' ) ).toBe( 'Hero image url' );
		expect( postsText( 1 ) ).toBe( 'On 1 post' );
		expect( postsText( 1200 ) ).toBe(
			`On ${ ( 1200 ).toLocaleString() } posts`
		);
		expect(
			matchCandidates( existing.custom_fields, 'short' ).map(
				( item ) => item.key
			)
		).toEqual( [ 'subtitle' ] );
		expect( matchCandidates( existing.custom_fields, '' ) ).toHaveLength(
			2
		);
	} );

	it( 'says how the move is going', () => {
		expect( moveNotice( null ) ).toBeNull();
		expect( moveNotice( { state: 'done', kept: 0 } ) ).toBeNull();
		expect(
			moveNotice( { state: 'running', moved: 40, left: 10 } )
		).toMatchObject( { kind: 'info' } );
		expect(
			moveNotice( { state: 'running', moved: 40, left: 10 } ).text
		).toMatch( /40 moved, 10 left/ );
		expect( moveNotice( { state: 'done', kept: 2 } ) ).toMatchObject( {
			kind: 'warning',
		} );
	} );
} );

describe( 'Use an existing custom field', () => {
	it( 'lists custom fields and ACF fields and opens the editor with one', async () => {
		const api = jest.fn().mockResolvedValue( existing );
		const onPick = jest.fn();
		render(
			<AdoptField
				boot={ { restRoot: 'https://example.test/wp-json/' } }
				api={ api }
				onClose={ () => {} }
				onPick={ onPick }
			/>
		);

		await waitFor( () =>
			expect( screen.getByText( '_legacy_price' ) ).toBeTruthy()
		);
		expect( api.mock.calls[ 0 ][ 0 ] ).toBe(
			'/fields/existing?post_types%5B%5D=post'
		);
		expect( screen.getByText( /On 12 posts/ ) ).toBeTruthy();
		expect( screen.queryByText( /meta/i ) ).toBeNull();

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Use _legacy_price' } )
		);
		expect( onPick ).toHaveBeenCalledWith(
			expect.objectContaining( { source: 'meta', key: '_legacy_price' } )
		);

		fireEvent.click( screen.getByRole( 'radio', { name: /ACF fields/ } ) );
		expect( screen.getByText( 'Story details' ) ).toBeTruthy();
		expect( screen.getByText( 'Can’t be shown yet' ) ).toBeTruthy();
		expect(
			screen.queryByRole( 'button', { name: 'Use Rows' } )
		).toBeNull();
		fireEvent.click( screen.getByRole( 'button', { name: 'Use Market' } ) );
		expect( onPick ).toHaveBeenLastCalledWith(
			expect.objectContaining( {
				source: 'acf',
				key: 'market',
				acf_field_key: 'field_market',
			} )
		);
	} );

	it( 'shows the move banner only while it matters', () => {
		window.editorialOrbitPro.customFields.move = {
			state: 'running',
			moved: 3,
			left: 7,
			kept: 0,
		};
		const { container, rerender } = render( <MoveNotice /> );
		expect( container.textContent ).toMatch( /3 moved, 7 left/ );
		window.editorialOrbitPro.customFields.move = {
			state: 'done',
			moved: 10,
			left: 0,
			kept: 0,
		};
		rerender( <MoveNotice /> );
		expect( container.textContent ).toBe( '' );
	} );
} );

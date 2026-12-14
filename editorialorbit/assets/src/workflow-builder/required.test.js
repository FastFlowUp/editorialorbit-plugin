/*
 * Fields required at a step in the builder (EO-WF-020, M1-T98).
 *
 * @covers TC-WF-020 (unit part) label types and custom fields are offered and the choice is
 *         stored as `required_fields` `{labels, fields}`.
 */
import {
	requiredFromValue,
	requiredLists,
	requiredNames,
	requiredOptions,
	requiredToValue,
} from './required';

const labelTypes = [ { slug: 'audience', name: 'Audience' } ];
const fields = [ { key: 'target_market', label: 'Target market' } ];

describe( 'fields required at a step', () => {
	it( 'offers label types and custom fields, each in its group', () => {
		expect( requiredOptions( labelTypes, fields ) ).toEqual( [
			{ value: 'label:audience', label: 'Audience', group: 'Labels' },
			{
				value: 'field:target_market',
				label: 'Target market',
				group: 'Custom fields',
			},
		] );
	} );

	it( 'round-trips the picked values to required_fields', () => {
		const stored = requiredFromValue( [
			'label:audience',
			'field:target_market',
			'field:target_market',
		] );
		expect( stored ).toEqual( {
			labels: [ 'audience' ],
			fields: [ 'target_market' ],
		} );
		expect( requiredToValue( stored ) ).toEqual( [
			'label:audience',
			'field:target_market',
		] );
		expect( requiredFromValue( [] ) ).toEqual( {} );
	} );

	it( 'reads PHP’s empty list and ignores junk', () => {
		expect( requiredLists( [] ) ).toEqual( { labels: [], fields: [] } );
		expect( requiredLists( { labels: [ 'a', 3, 'a' ] } ) ).toEqual( {
			labels: [ 'a' ],
			fields: [],
		} );
		expect( requiredFromValue( [ 'nonsense', 'other:x' ] ) ).toEqual( {} );
	} );

	it( 'names what a step needs and marks ones that were deleted', () => {
		expect(
			requiredNames(
				{ labels: [ 'audience' ], fields: [ 'gone_field' ] },
				labelTypes,
				fields
			)
		).toEqual( [
			{ value: 'label:audience', name: 'Audience', gone: false },
			{ value: 'field:gone_field', name: 'gone_field', gone: true },
		] );
	} );
} );

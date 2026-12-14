/*
 * Custom fields in the Plan filters (EO-SET-007, M1-T21). The fields come from
 * `GET /tasks/filters` `fields[]`.
 *
 * @covers TC-SET-007h (unit part) a field with "Show in filters" is a Plan filter and its
 *         values go to `GET /tasks` as `field[]`.
 */
import {
	fieldFilterDef,
	filtersToParams,
	knownFilters,
	planFilterDefs,
	readPlanUrl,
	writePlanUrl,
} from '../plan-filters';

const meta = {
	statuses: [ { slug: 'draft', label: 'Draft' } ],
	fields: [
		{
			key: 'target_market',
			label: 'Target market',
			type: 'dropdown',
			choices: [ 'EMEA', 'APAC' ],
			options: [],
		},
		{ key: 'launch', label: 'Launch date', type: 'date', choices: [] },
		{ key: 'words', label: 'Word goal', type: 'number', choices: [] },
		{ key: 'legal_ok', label: 'Legal OK', type: 'checkbox', choices: [] },
		{
			key: 'source',
			label: 'Source',
			type: 'text',
			choices: [],
			options: [ 'Newsletter' ],
		},
		{ key: 'empty_text', label: 'Empty', type: 'text', options: [] },
	],
};

describe( 'custom field filters', () => {
	it( 'offers one filter per field, typed by the field', () => {
		const defs = planFilterDefs( meta );
		const byId = Object.fromEntries(
			defs.map( ( def ) => [ def.id, def ] )
		);

		expect( byId[ 'field:target_market' ] ).toMatchObject( {
			label: 'Target market',
			type: 'multiple',
			group: 'Custom fields',
			options: [
				{ value: 'EMEA', label: 'EMEA' },
				{ value: 'APAC', label: 'APAC' },
			],
		} );
		expect( byId[ 'field:launch' ].type ).toBe( 'date-range' );
		expect( byId[ 'field:words' ].type ).toBe( 'number-range' );
		expect(
			byId[ 'field:legal_ok' ].options.map( ( o ) => o.value )
		).toEqual( [ '1', '0' ] );
		expect( byId[ 'field:source' ].options ).toEqual( [
			{ value: 'Newsletter', label: 'Newsletter' },
		] );
		// A text field nobody has filled in has nothing to offer yet.
		expect( byId[ 'field:empty_text' ] ).toBeUndefined();
	} );

	it( 'leaves out types that cannot filter', () => {
		expect(
			fieldFilterDef( { key: 'notes', type: 'textarea' } )
		).toBeNull();
		expect( fieldFilterDef( { key: 'img', type: 'image' } ) ).toBeNull();
		expect( fieldFilterDef( {} ) ).toBeNull();
	} );

	it( 'sends lists and ranges as field[] parameters', () => {
		expect(
			filtersToParams( {
				'field:target_market': [ 'EMEA', 'APAC' ],
				'field:launch': { from: '2026-01-01', to: '2026-03-31' },
				'field:words': { from: 500 },
			} )
		).toEqual( {
			field: [
				'target_market:EMEA',
				'target_market:APAC',
				'launch:2026-01-01..2026-03-31',
				'words:500..',
			],
		} );
	} );

	it( 'round-trips through the URL', () => {
		const filters = {
			'field:target_market': [ 'EMEA' ],
			'field:launch': { from: '2026-01-01', to: '2026-03-31' },
			'field:words': { to: 900 },
		};
		const href = writePlanUrl(
			'https://example.test/wp-admin/admin.php?page=eorb-plan',
			{ view: 'list', filters }
		);
		expect( readPlanUrl( new URL( href ).search ).filters ).toEqual(
			filters
		);
	} );

	it( 'drops a field filter once the field is no longer offered', () => {
		const defs = planFilterDefs( { statuses: [] } );
		expect(
			knownFilters( { 'field:target_market': [ 'EMEA' ] }, defs )
		).toEqual( {} );
	} );
} );

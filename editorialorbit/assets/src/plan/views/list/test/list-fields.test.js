/*
 * Custom fields as List columns (EO-SET-007, EO-PLAN-005, M1-T21).
 *
 * @covers TC-SET-007h (unit part) a field with "Show in filters" is offered as a List column.
 */
import { FIELD_COLUMN, fieldText, listColumns } from '../columns';

const meta = {
	label_types: [],
	fields: [
		{ key: 'target_market', label: 'Target market', type: 'dropdown' },
		{ key: 'regions', label: 'Regions', type: 'multi_select' },
		{ key: 'legal_ok', label: 'Legal OK', type: 'checkbox' },
		{ key: 'launch', label: 'Launch date', type: 'date' },
	],
};

describe( 'custom field columns', () => {
	it( 'offers one column per field, before Last changed and Last updated', () => {
		const ids = listColumns( { meta } ).map( ( column ) => column.id );
		expect( ids ).toEqual(
			expect.arrayContaining( [
				`${ FIELD_COLUMN }target_market`,
				`${ FIELD_COLUMN }regions`,
			] )
		);
		expect( ids.slice( -2 ) ).toEqual( [ 'updated', 'post_updated' ] );
		expect(
			listColumns( { meta } ).find(
				( column ) => column.id === 'field:target_market'
			).label
		).toBe( 'Target market' );
	} );

	it( 'offers none without fields', () => {
		expect(
			listColumns( { meta: { label_types: [] } } ).some( ( column ) =>
				column.id.startsWith( FIELD_COLUMN )
			)
		).toBe( false );
	} );

	it( 'shows values as text', () => {
		const task = {
			fields: {
				target_market: 'EMEA',
				regions: [ 'EMEA', 'APAC' ],
				legal_ok: false,
				launch: null,
			},
		};
		expect( fieldText( task, meta, 'target_market' ) ).toBe( 'EMEA' );
		expect( fieldText( task, meta, 'regions' ) ).toBe( 'EMEA, APAC' );
		expect( fieldText( task, meta, 'legal_ok' ) ).toBe( 'No' );
		expect( fieldText( task, meta, 'launch' ) ).toBe( '' );
		expect( fieldText( {}, meta, 'target_market' ) ).toBe( '' );
		expect(
			fieldText( { fields: { launch: '2026-03-31' } }, meta, 'launch', {
				today: () => '2026-12-04',
				locale: 'en-US',
			} )
		).toMatch( /Mar/ );
	} );
} );

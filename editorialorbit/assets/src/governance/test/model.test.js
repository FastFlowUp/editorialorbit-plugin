/*
 * Governance bundle helpers (EO-SET-018, EO-WF-038).
 *
 * @covers TC-SET-018b (unit part) a run answer's `warnings.disclosures` opens the warning.
 * @covers TC-WF-038 (unit part) the record URL carries the format and parts.
 * @covers TC-WF-038f (unit part) the preview line for each decision.
 */
import {
	decisionLine,
	includeOptions,
	missingDisclosures,
	rangeErrors,
	recordUrl,
	runRequest,
	warningTitle,
} from '../model';

describe( 'runRequest', () => {
	it( 'finds submit, approve and complete posts only', () => {
		expect(
			runRequest( {
				method: 'POST',
				path: '/editorialorbit/v1/tasks/12/run/submit',
			} )
		).toEqual( {
			taskId: 12,
			action: 'submit',
		} );
		expect(
			runRequest( {
				method: 'post',
				url: 'https://site.test/?rest_route=%2Feditorialorbit%2Fv1%2Ftasks%2F3%2Frun%2Fapprove',
			} )
		).toEqual( { taskId: 3, action: 'approve' } );
		expect(
			runRequest( {
				method: 'GET',
				path: '/editorialorbit/v1/tasks/12/run/submit',
			} )
		).toBeNull();
		expect(
			runRequest( {
				method: 'POST',
				path: '/editorialorbit/v1/tasks/12/run/withdraw',
			} )
		).toBeNull();
	} );
} );

describe( 'warnings', () => {
	it( 'reads the missing notes and names them', () => {
		const missing = missingDisclosures( {
			warnings: {
				disclosures: [
					{
						rule_id: 1,
						message: 'This post needs the Sponsored note',
					},
				],
			},
		} );
		expect( warningTitle( missing ) ).toBe(
			'This post needs the Sponsored note'
		);
		expect( warningTitle( [ {}, {} ] ) ).toBe( 'This post needs 2 notes' );
		expect( missingDisclosures( { task: {} } ) ).toEqual( [] );
	} );
} );

describe( 'record', () => {
	it( 'builds the file URL for pretty and plain permalinks', () => {
		expect(
			recordUrl( 'https://s.test/wp-json/', 'n1', 7, 'pdf', [
				'comments',
				'checks',
			] )
		).toBe(
			'https://s.test/wp-json/editorialorbit/v1/tasks/7/approval-record?format=pdf&include[]=comments&include[]=checks&_wpnonce=n1'
		);
		// The screens' boot root already names the namespace (TC-WF-038).
		expect(
			recordUrl(
				'https://s.test/wp-json/editorialorbit/v1',
				'n1',
				7,
				'pdf',
				[]
			)
		).toBe(
			'https://s.test/wp-json/editorialorbit/v1/tasks/7/approval-record?format=pdf&_wpnonce=n1'
		);
		expect(
			recordUrl(
				'https://s.test/?rest_route=/editorialorbit/v1',
				'',
				7,
				'csv',
				[]
			)
		).toBe(
			'https://s.test/?rest_route=/editorialorbit/v1/tasks/7/approval-record&format=csv'
		);
		expect(
			recordUrl( 'https://s.test/?rest_route=/', '', 7, 'csv', [] )
		).toBe(
			'https://s.test/?rest_route=/editorialorbit/v1/tasks/7/approval-record&format=csv'
		);
		expect( includeOptions().map( ( option ) => option.value ) ).toEqual( [
			'comments',
			'checks',
			'ai_use',
			'changes',
		] );
	} );

	it( 'describes a decision in one line', () => {
		expect(
			decisionLine( {
				step: 'Legal',
				reviewer: '',
				person: 'Maya Chen',
				decision: 'Approved',
				version: 14,
				at_site: '2026-11-06 15:02 GMT',
			} )
		).toBe(
			'Legal · Maya Chen · Approved · version 14 · 2026-11-06 15:02 GMT'
		);
	} );

	it( 'checks the bulk dates', () => {
		expect( rangeErrors( '2026-10-01', '2026-10-31' ) ).toEqual( {} );
		expect( Object.keys( rangeErrors( '', 'x' ) ) ).toEqual( [
			'from',
			'to',
		] );
		expect( rangeErrors( '2026-11-01', '2026-10-01' ).to ).toBeTruthy();
	} );
} );

/*
 * The Bulk edit dialog's helpers (EO-PLAN-041, M9-T05).
 *
 * @covers TC-PLAN-041a (unit part) Replace with, Add and Remove become `labels_set`, `labels_add`, `labels_remove`.
 * @covers TC-PLAN-041d (unit part) custom field values; an empty value clears the field.
 * @covers TC-PLAN-041e (unit part) the preview reads as one sentence.
 * @covers TC-PLAN-041f (unit part) a background job is followed until it is done.
 * @covers TC-PLAN-006l (unit part) a picked campaign becomes `campaign_id`; "No campaign" clears it.
 */
jest.mock( '@editorialorbit/ui', () => ( {} ), { virtual: true } );
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

import {
	buildChanges,
	campaignChange,
	campaignOptions,
	emptyBulkState,
	fieldControl,
	fieldValue,
	previewSentence,
	runBulk,
} from '../bulk';

const OPTIONS = {
	label_types: [ { slug: 'categories', name: 'Categories', terms: [] } ],
};

describe( 'bulk edit dialog', () => {
	it( 'builds nothing until a part is on and filled', () => {
		const state = emptyBulkState();
		expect( buildChanges( state, OPTIONS ) ).toEqual( {} );
		state.status.on = true;
		expect( buildChanges( state, OPTIONS ) ).toEqual( {} );
		state.status.value = 'published';
		expect( buildChanges( state, OPTIONS ) ).toEqual( {
			status: 'published',
		} );
	} );

	it( 'maps the label modes and lets Replace with clear a type', () => {
		const state = emptyBulkState();
		state.labels = { on: true, type: '', mode: 'add', terms: [ 'news' ] };
		expect( buildChanges( state, OPTIONS ) ).toEqual( {
			labels_add: { categories: [ 'news' ] },
		} );
		state.labels = { on: true, type: '', mode: 'remove', terms: [] };
		expect( buildChanges( state, OPTIONS ) ).toEqual( {} );
		state.labels = { on: true, type: 'categories', mode: 'set', terms: [] };
		expect( buildChanges( state, OPTIONS ) ).toEqual( {
			labels_set: { categories: [] },
		} );
	} );

	it( 'sends the author as a number and fields by key', () => {
		const state = emptyBulkState();
		state.author = { on: true, value: '12' };
		state.fields = {
			on: true,
			rows: [
				{ key: 'region', value: 'DE' },
				{ key: 'notes', value: '' },
				{ key: '', value: 'ignored' },
			],
		};
		expect( buildChanges( state, OPTIONS ) ).toEqual( {
			author_id: 12,
			fields: { region: 'DE', notes: null },
		} );
		expect( fieldValue( [] ) ).toBeNull();
		expect( fieldValue( false ) ).toBe( false );
	} );

	it( 'picks a control per field type', () => {
		expect( fieldControl( { type: 'dropdown' } ) ).toBe( 'select' );
		expect( fieldControl( { type: 'multi_select' } ) ).toBe( 'multi' );
		expect( fieldControl( { type: 'checkbox' } ) ).toBe( 'checkbox' );
		expect( fieldControl( { type: 'text' } ) ).toBe( 'text' );
	} );

	it( 'reads the preview as one sentence', () => {
		expect(
			previewSentence( {
				total: 14,
				will_change: 11,
				blocked: 3,
				needs_approval: 2,
				background: false,
			} )
		).toBe(
			'11 of 14 tasks will change. 2 need approval first. 1 can’t change.'
		);
		expect(
			previewSentence( {
				total: 60,
				will_change: 60,
				blocked: 0,
				needs_approval: 0,
				background: true,
			} )
		).toContain( 'runs in the background' );
		expect( previewSentence( null ) ).toBe( '' );
	} );

	it( 'follows a background job to the end', async () => {
		const answers = [
			{ job_id: 'abc', status: 'queued', done: 0, total: 60 },
			{ job_id: 'abc', status: 'running', done: 25, total: 60 },
			{
				job_id: 'abc',
				status: 'done',
				done: 60,
				total: 60,
				updated: [ 1 ],
				failed: [],
				undo_token: 'tok',
			},
		];
		const api = jest.fn( () => Promise.resolve( answers.shift() ) );
		const progress = [];
		const result = await runBulk(
			api,
			[ 1 ],
			{ status: 'draft' },
			( step ) => progress.push( step.done ),
			0
		);

		expect( api ).toHaveBeenCalledWith( '/tasks/bulk/jobs/abc' );
		expect( result.undo_token ).toBe( 'tok' );
		expect( progress ).toEqual( [ 0, 25, 60 ] );
	} );

	it( 'returns a quick edit as it is', async () => {
		const api = jest.fn( () =>
			Promise.resolve( { updated: [ 1 ], failed: [], undo_token: 't' } )
		);
		const result = await runBulk( api, [ 1 ], { status: 'draft' } );
		expect( api ).toHaveBeenCalledTimes( 1 );
		expect( result.updated ).toEqual( [ 1 ] );
	} );

	it( 'sets or clears the campaign', () => {
		expect( campaignChange( '' ) ).toBeUndefined();
		expect( campaignChange( 'x' ) ).toBeUndefined();
		expect( campaignChange( '0' ) ).toBeNull();
		expect( campaignChange( '12' ) ).toBe( 12 );

		const state = emptyBulkState();
		state.campaign.value = '12';
		expect( buildChanges( state, OPTIONS ) ).toEqual( {} );
		state.campaign.on = true;
		expect( buildChanges( state, OPTIONS ) ).toEqual( { campaign_id: 12 } );
		state.campaign.value = '0';
		expect( buildChanges( state, OPTIONS ) ).toEqual( {
			campaign_id: null,
		} );

		expect(
			campaignOptions(
				[ { id: 3, title: 'Q4 Launch', ref: 'CPN-3' } ],
				'None'
			)
		).toEqual( [
			{ value: '0', label: 'None' },
			{ value: '3', label: 'Q4 Launch', hint: 'CPN-3' },
		] );
		expect( campaignOptions( undefined, 'None' ) ).toHaveLength( 1 );
	} );
} );

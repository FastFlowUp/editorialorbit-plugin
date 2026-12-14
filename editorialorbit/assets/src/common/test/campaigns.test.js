/*
 * Campaign helpers for the Campaigns list and campaign page (M1-T50).
 *
 * @covers TC-PLAN-011c (unit part) an end date before the start is refused in the form.
 * @covers TC-PLAN-012 (unit part) sub-campaigns show nested under their parent.
 * @covers TC-PLAN-012b (unit part) a campaign can't be chosen inside itself or its descendants.
 * @covers TC-PLAN-012d (unit part) the deepest level can't take a sub-campaign.
 * @covers TC-PLAN-013c (unit part) progress shows done of total and the late count.
 * @covers TC-PLAN-011d (unit part) the list's "Campaign deleted" flag survives WordPress's
 *         admin address clean-up (`wp_removable_query_args()`).
 * @covers TC-PLAN-011 (unit part) a date range in one month keeps the month with both days.
 * @covers TC-PLAN-024 (unit part) someone outside a campaign's members isn't told it was
 *         deleted: the 404 sentence covers deleted and hidden campaigns (R308).
 */
import {
	DELETED_PARAM,
	countTree,
	dateRange,
	filterTree,
	flattenTree,
	formRequest,
	formValues,
	listUrl,
	parentOptions,
	progressOf,
	serverErrors,
	unavailableMessage,
	validateForm,
} from '../campaigns';

const tree = [
	{
		id: 3,
		title: 'Q4 Product Launch',
		children: [
			{
				id: 4,
				title: 'Launch week',
				children: [ { id: 5, title: 'Day one', children: [] } ],
			},
		],
	},
	{ id: 2, title: 'Webinar', children: [] },
];

describe( 'flattenTree', () => {
	it( 'lists children under their parent with their level', () => {
		const rows = flattenTree( tree );
		expect( rows.map( ( row ) => [ row.campaign.id, row.level ] ) ).toEqual(
			[
				[ 3, 0 ],
				[ 4, 1 ],
				[ 5, 2 ],
				[ 2, 0 ],
			]
		);
		expect( rows[ 0 ] ).toMatchObject( {
			hasChildren: true,
			expanded: true,
		} );
	} );

	it( 'hides the children of a collapsed parent', () => {
		const rows = flattenTree( tree, new Set( [ 4 ] ) );
		expect( rows.map( ( row ) => row.campaign.id ) ).toEqual( [ 3, 4, 2 ] );
		expect( rows[ 1 ].expanded ).toBe( false );
	} );

	it( 'counts top-level and sub-campaigns', () => {
		expect( countTree( tree ) ).toEqual( { top: 2, sub: 2 } );
	} );

	it( 'keeps ancestors of a match when filtering', () => {
		const kept = filterTree( tree, ( campaign ) => campaign.id === 5 );
		expect( kept ).toHaveLength( 1 );
		expect( kept[ 0 ].children[ 0 ].children[ 0 ].id ).toBe( 5 );
	} );
} );

describe( 'parentOptions', () => {
	const flat = [
		{ id: 1, parent_id: null, depth: 0, title: 'A' },
		{ id: 2, parent_id: 1, depth: 1, title: 'B' },
		{ id: 3, parent_id: 2, depth: 2, title: 'C' },
		{ id: 4, parent_id: 3, depth: 3, title: 'D' },
		{ id: 5, parent_id: 4, depth: 4, title: 'E' },
		{ id: 6, parent_id: null, depth: 0, title: 'F' },
	];

	it( 'leaves out the deepest level and indents by depth', () => {
		const options = parentOptions( flat );
		expect( options.map( ( option ) => option.value ) ).toEqual( [
			'1',
			'2',
			'3',
			'4',
			'6',
		] );
		expect( options[ 1 ].label ).toMatch( /↳ B$/ );
	} );

	it( 'leaves out the campaign itself and its descendants', () => {
		expect(
			parentOptions( flat, 2 ).map( ( option ) => option.value )
		).toEqual( [ '1', '6' ] );
	} );
} );

describe( 'the form', () => {
	it( 'needs a title and an end on or after the start', () => {
		const errors = validateForm( {
			...formValues(),
			start_date: '2026-10-10',
			end_date: '2026-10-01',
		} );
		expect( Object.keys( errors ).sort() ).toEqual( [
			'end_date',
			'title',
		] );
		expect(
			validateForm( {
				...formValues(),
				title: 'Launch',
				start_date: '2026-10-01',
				end_date: '2026-10-01',
			} )
		).toEqual( {} );
	} );

	it( 'sends every field and the parent for a new campaign', () => {
		const body = formRequest( {
			...formValues(),
			title: ' Launch ',
			parent: '3',
			color: '#3858e9',
			owner: '7',
		} );
		expect( body ).toEqual( {
			title: 'Launch',
			parent_id: 3,
			color: '#3858e9',
			owner_id: 7,
			start_date: null,
			end_date: null,
		} );
	} );

	it( 'sends only changes for an edit, never the parent', () => {
		const campaign = {
			id: 9,
			parent_id: 3,
			title: 'Launch',
			color: '#3858e9',
			start_date: '2026-10-01',
			end_date: '2026-10-31',
			owner: { id: 7, name: 'Maya' },
			labels: {},
		};
		const before = formValues( campaign );
		expect( formRequest( before, before ) ).toEqual( {} );
		expect(
			formRequest( { ...before, end_date: '2026-11-30' }, before )
		).toEqual( { end_date: '2026-11-30' } );
	} );

	it( 'maps server field errors to the form', () => {
		expect(
			serverErrors( {
				code: 'rest_invalid_param',
				data: { params: { owner_id: 'Nope', end_date: 'Late' } },
			} )
		).toEqual( { owner: 'Nope', end_date: 'Late' } );
		expect( serverErrors( { code: 'x' } ) ).toBeNull();
	} );
} );

describe( 'progressOf', () => {
	it( 'reads done, late and open with a spoken label', () => {
		expect(
			progressOf( { progress: { done: 4, late: 2, total: 10 } } )
		).toMatchObject( {
			done: 4,
			late: 2,
			open: 4,
			text: '4/10',
			label: '4 of 10 done, 2 late',
		} );
	} );
} );

describe( 'dateRange', () => {
	const year = new Date().getUTCFullYear();
	const plain = ( text ) => text.replace( /[\u2009\u202f]/g, ' ' );

	it( 'keeps the month on a range inside one month', () => {
		expect(
			plain( dateRange( `${ year }-12-05`, `${ year }-12-11`, 'en-US' ) )
		).toBe( 'Dec 5 – 11' );
		expect(
			plain( dateRange( `${ year }-12-05`, `${ year }-12-11`, 'en-GB' ) )
		).toMatch( /^5\s?–\s?11 Dec$/ );
	} );

	it( 'shows both months, and the years when they differ', () => {
		expect(
			plain( dateRange( `${ year }-10-27`, `${ year }-11-26`, 'en-US' ) )
		).toBe( 'Oct 27 – Nov 26' );
		expect(
			plain(
				dateRange( `${ year }-12-20`, `${ year + 1 }-01-15`, 'en-US' )
			)
		).toBe( `Dec 20, ${ year } – Jan 15, ${ year + 1 }` );
	} );
} );

describe( 'unavailableMessage', () => {
	it( 'covers a hidden campaign as well as a deleted one', () => {
		expect( unavailableMessage() ).toBe(
			'This campaign doesn’t exist, was deleted, or you don’t have access to it.'
		);
	} );
} );

describe( 'back to the list after a delete', () => {
	// wp_removable_query_args() (WordPress 6.6+): the admin header removes these from the
	// address with history.replaceState before any screen script runs.
	const REMOVED_BY_WORDPRESS = [
		'activate',
		'activated',
		'admin_email_remind_later',
		'approved',
		'core-major-auto-updates-saved',
		'deactivate',
		'deleted',
		'disabled',
		'doing_wp_cron',
		'enabled',
		'error',
		'hotkeys_highlight_first',
		'hotkeys_highlight_last',
		'ids',
		'locked',
		'message',
		'same',
		'saved',
		'settings-updated',
		'skipped',
		'spammed',
		'trashed',
		'unspammed',
		'untrashed',
		'update',
		'updated',
		'wp-post-new-reload',
	];

	it( 'uses a flag WordPress leaves in the address', () => {
		expect( REMOVED_BY_WORDPRESS ).not.toContain( DELETED_PARAM );
		expect(
			listUrl( 'https://lumen.test/wp-admin/', {
				[ DELETED_PARAM ]: '1',
			} )
		).toBe(
			'https://lumen.test/wp-admin/admin.php?page=eorb-campaigns&campaign_deleted=1'
		);
	} );
} );

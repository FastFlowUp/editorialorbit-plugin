/*
 * The header's campaign picker (M1-T70, EO-PLAN-033, SCR-WF-05 "Campaign breadcrumb").
 *
 * @covers TC-PLAN-033 (unit part) the campaign breadcrumb can be changed inline: nested
 *         campaigns and "No campaign", saved with `PATCH /tasks/{id}` `campaign_id`, then a
 *         refresh and a toast with Undo that moves it back.
 */
import { NO_CAMPAIGN, moveCampaign, pickerOptions } from '../campaign/model';

const CAMPAIGNS = [
	{ id: 3, title: 'Q4 Product Launch', parent_id: null, depth: 0 },
	{ id: 4, title: 'Launch week', parent_id: 3, depth: 1 },
	{ id: 7, title: 'Evergreen', parent_id: null, depth: 0 },
];

const copy = {
	moved: ( title ) => `Moved to ${ title }`,
	removed: 'Removed from its campaign',
	failed: () => 'Couldn’t change the campaign.',
	undoFailed: () => 'Couldn’t undo.',
};

describe( 'pickerOptions', () => {
	it( 'offers No campaign first, then campaigns with sub-campaigns under their parents', () => {
		expect(
			pickerOptions( { campaigns: CAMPAIGNS }, 'No campaign' )
		).toEqual( [
			{ value: NO_CAMPAIGN, label: 'No campaign' },
			{ value: '3', label: 'Q4 Product Launch' },
			{ value: '4', label: 'Q4 Product Launch / Launch week' },
			{ value: '7', label: 'Evergreen' },
		] );
	} );

	it( 'hides No campaign while Require a campaign is on (R244)', () => {
		const options = pickerOptions(
			{ campaigns: CAMPAIGNS, require_campaign: true },
			'No campaign'
		);
		expect( options.map( ( option ) => option.value ) ).toEqual( [
			'3',
			'4',
			'7',
		] );
	} );

	it( 'copes with filters that have no campaigns', () => {
		expect( pickerOptions( {}, 'No campaign' ) ).toEqual( [
			{ value: NO_CAMPAIGN, label: 'No campaign' },
		] );
	} );
} );

describe( 'moveCampaign', () => {
	const setup = () => {
		const shown = [];
		return {
			shown,
			patch: jest.fn( async () => ( {} ) ),
			refresh: jest.fn( async () => {} ),
			toast: { show: jest.fn( ( toast ) => shown.push( toast ) ) },
		};
	};

	it( 'saves campaign_id, refreshes and offers Undo, which moves it back', async () => {
		const { shown, patch, refresh, toast } = setup();
		const moved = await moveCampaign( {
			patch,
			refresh,
			toast,
			from: 3,
			to: 4,
			title: 'Q4 Product Launch / Launch week',
			copy,
		} );
		expect( moved ).toBe( true );
		expect( patch ).toHaveBeenCalledWith( { campaign_id: 4 } );
		expect( refresh ).toHaveBeenCalledTimes( 1 );
		expect( shown[ 0 ].message ).toBe(
			'Moved to Q4 Product Launch / Launch week'
		);
		expect( typeof shown[ 0 ].onUndo ).toBe( 'function' );

		await shown[ 0 ].onUndo();
		expect( patch ).toHaveBeenLastCalledWith( { campaign_id: 3 } );
		expect( refresh ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'removes the campaign with No campaign, and Undo puts it back', async () => {
		const { shown, patch, refresh, toast } = setup();
		await moveCampaign( {
			patch,
			refresh,
			toast,
			from: 3,
			to: null,
			copy,
		} );
		expect( patch ).toHaveBeenCalledWith( { campaign_id: null } );
		expect( shown[ 0 ].message ).toBe( 'Removed from its campaign' );
		await shown[ 0 ].onUndo();
		expect( patch ).toHaveBeenLastCalledWith( { campaign_id: 3 } );
	} );

	it( 'does nothing when the campaign is the same', async () => {
		const { patch, refresh, toast } = setup();
		expect(
			await moveCampaign( {
				patch,
				refresh,
				toast,
				from: null,
				to: null,
				copy,
			} )
		).toBe( false );
		expect( patch ).not.toHaveBeenCalled();
		expect( toast.show ).not.toHaveBeenCalled();
	} );

	it( 'shows an error and keeps the task when saving fails', async () => {
		const { patch, refresh, toast } = setup();
		patch.mockRejectedValueOnce( new Error( 'nope' ) );
		expect(
			await moveCampaign( {
				patch,
				refresh,
				toast,
				from: 3,
				to: 7,
				copy,
			} )
		).toBe( false );
		expect( refresh ).not.toHaveBeenCalled();
		expect( toast.show ).toHaveBeenCalledWith( {
			variant: 'error',
			message: 'Couldn’t change the campaign.',
		} );
	} );

	it( 'shows an error when Undo fails', async () => {
		const { shown, patch, refresh, toast } = setup();
		await moveCampaign( {
			patch,
			refresh,
			toast,
			from: 3,
			to: 7,
			title: 'Evergreen',
			copy,
		} );
		patch.mockRejectedValueOnce( new Error( 'nope' ) );
		await shown[ 0 ].onUndo();
		expect( shown[ 1 ] ).toEqual( {
			variant: 'error',
			message: 'Couldn’t undo.',
		} );
	} );
} );

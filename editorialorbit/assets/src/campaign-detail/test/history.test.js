/*
 * Campaign History wording (M1-T105, EO-PLAN-028).
 *
 * @covers TC-PLAN-028b (unit part) campaign events read as plain sentences: dates, parent
 *         (moved), members, tasks added or removed, sub-campaigns added, files removed.
 * @covers TC-PLAN-027c (unit part) health changes read as plain sentences in History.
 * @covers TC-BRF-008f (unit part) campaign brief changes read as plain sentences in History.
 */
import { dateRange } from '../../common/campaigns';
import { changedFields, describeCampaignEntry } from '../history';

const thisYear = new Date().getUTCFullYear();

describe( 'describeCampaignEntry', () => {
	it( 'names an added sub-campaign (R191)', () => {
		expect(
			describeCampaignEntry( {
				action: 'campaign.updated',
				after: { sub_campaign_added: 7 },
				meta: { sub_campaign: { id: 7, title: 'Launch emails' } },
			} )
		).toEqual( { label: 'Added a sub-campaign', detail: 'Launch emails' } );
	} );

	it( 'names tasks added and removed', () => {
		const meta = { task: { id: 4, ref: 'TSK-4', title: 'Launch FAQ' } };
		expect(
			describeCampaignEntry( {
				action: 'campaign.updated',
				after: { task_added: 4 },
				meta,
			} )
		).toEqual( { label: 'Added a task', detail: 'TSK-4 · Launch FAQ' } );
		expect(
			describeCampaignEntry( {
				action: 'campaign.updated',
				before: { task_removed: 4 },
				meta,
			} )
		).toEqual( { label: 'Removed a task', detail: 'TSK-4 · Launch FAQ' } );
	} );

	it( 'says where a moved campaign went and what moved with it', () => {
		const titles = { 2: 'Q4 Product Launch' };
		expect(
			describeCampaignEntry(
				{
					action: 'campaign.moved',
					before: { parent_id: null },
					after: { parent_id: 2 },
					meta: { moved_descendants: 2 },
				},
				( id ) => titles[ id ]
			)
		).toEqual( {
			detail: 'Now inside Q4 Product Launch · with 2 sub-campaigns',
		} );
		expect(
			describeCampaignEntry( {
				action: 'campaign.moved',
				before: { parent_id: 2 },
				after: { parent_id: null },
				meta: { moved_descendants: 0 },
			} )
		).toEqual( { detail: 'Now at the top level' } );
		expect(
			describeCampaignEntry( {
				action: 'campaign.moved',
				after: { parent_id: 9 },
			} )
		).toEqual( { detail: 'Now inside CPN-9' } );
	} );

	it( 'lists the fields an update changed', () => {
		expect(
			describeCampaignEntry( {
				action: 'campaign.updated',
				before: {
					title: 'Launch',
					members: 'changed',
					start_date: `${ thisYear }-11-01`,
				},
				after: {
					title: 'Launch week',
					members: 'changed',
					start_date: `${ thisYear }-11-09`,
				},
			} )
		).toEqual( {
			detail: `Renamed to “Launch week” · Dates ${ dateRange(
				`${ thisYear }-11-09`,
				null
			) } · Members changed`,
		} );
	} );

	it( 'keeps the default wording for other entries', () => {
		expect(
			describeCampaignEntry( {
				action: 'campaign.created',
				after: { title: 'Launch' },
			} )
		).toBeNull();
		expect(
			describeCampaignEntry( { action: 'campaign.updated', after: {} } )
		).toBeNull();
		expect(
			describeCampaignEntry( {
				action: 'campaign.attachment_removed',
				before: { title: 'brief.pdf' },
			} )
		).toEqual( { detail: 'brief.pdf' } );
	} );
} );

describe( 'changedFields', () => {
	it( 'uses the unchanged date with the changed one', () => {
		expect(
			changedFields(
				{
					start_date: `${ thisYear }-11-09`,
					end_date: `${ thisYear }-11-14`,
				},
				{ end_date: `${ thisYear }-11-15` }
			)
		).toEqual( [
			`Dates ${ dateRange(
				`${ thisYear }-11-09`,
				`${ thisYear }-11-15`
			) }`,
		] );
		expect(
			changedFields(
				{ start_date: `${ thisYear }-11-09` },
				{ start_date: null }
			)
		).toEqual( [ 'Dates removed' ] );
	} );

	it( 'words health changes (M1-T104)', () => {
		expect(
			describeCampaignEntry( {
				action: 'campaign.health_changed',
				before: { health: 'on_track', manual: false },
				after: { health: 'at_risk', manual: true },
				meta: { reason: 'manual', note: 'Legal is slow' },
			} )
		).toEqual( {
			label: 'Set the health to At risk',
			detail: 'Legal is slow',
		} );
		expect(
			describeCampaignEntry( {
				action: 'campaign.health_changed',
				before: { health: 'on_track', manual: false },
				after: { health: 'off_track', manual: false },
				meta: { reason_text: '30% of the tasks are overdue' },
			} )
		).toEqual( {
			label: 'Health is now Off track',
			detail: 'Was On track · 30% of the tasks are overdue',
		} );
		expect(
			describeCampaignEntry( {
				action: 'campaign.health_changed',
				before: { health: 'at_risk', manual: true },
				after: { health: 'at_risk', manual: false },
				meta: { reason_text: '1 task is overdue' },
			} )
		).toEqual( {
			label: 'Health worked out from the tasks again',
			detail: '1 task is overdue',
		} );
	} );

	it( 'names campaign brief changes (M1-T107)', () => {
		expect(
			describeCampaignEntry( {
				action: 'campaign.brief_updated',
				before: { source: 'written' },
				after: { source: 'upload' },
				meta: { source: 'upload', filename: 'brief.pdf', version: 4 },
			} )
		).toEqual( {
			label: 'Replaced the campaign brief',
			detail: 'Uploaded brief.pdf · Version 4',
		} );
	} );
} );

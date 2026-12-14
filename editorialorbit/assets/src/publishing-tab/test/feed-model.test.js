/*
 * Feed cards under "Where to publish" (SCR-WF-10, M4-T33).
 *
 * @covers TC-FEED-007  (unit part) the card reads "Feed · <name>" and "Included".
 * @covers TC-FEED-007b (unit part) "Scheduled · after approval" uses the amber outline.
 * @covers TC-FEED-007c (unit part) "Included by rule".
 * @covers TC-FEED-007d (unit part) a removed feed can be picked again; site cards never get feed targets.
 */
import { feedChoices, feedPill, feedTitle, splitTargets } from '../feed-model';

describe( 'feed cards', () => {
	it( 'keeps feed targets out of the site cards', () => {
		const targets = [
			{ id: 1, target_type: 'site', site: { id: 2 } },
			{
				id: 3,
				target_type: 'feed',
				feed: { id: 9, name: 'Partner newsletter' },
			},
		];
		const { sites, feeds } = splitTargets( targets );
		expect( sites.map( ( t ) => t.id ) ).toEqual( [ 1 ] );
		expect( feeds.map( ( t ) => t.id ) ).toEqual( [ 3 ] );
		expect( splitTargets( null ) ).toEqual( { sites: [], feeds: [] } );
	} );

	it( 'names every status', () => {
		expect( feedPill( 'included' ).label ).toBe( 'Included' );
		expect( feedPill( 'included_by_rule' ).label ).toBe(
			'Included by rule'
		);
		expect( feedPill( 'scheduled' ).label ).toBe( 'Scheduled' );
		const after = feedPill( 'scheduled_after_approval' );
		expect( after.label ).toBe( 'Scheduled · after approval' );
		expect( after.afterApproval ).toBe( true );
		expect( feedPill( 'removed' ).label ).toBe( 'Removed' );
		expect( feedTitle( { feed: { name: 'Partner newsletter' } } ) ).toBe(
			'Feed · Partner newsletter'
		);
	} );

	it( 'marks feeds already added, but not removed ones', () => {
		const choices = feedChoices(
			[
				{ id: 9, name: 'Partner newsletter' },
				{ id: 10, name: 'App' },
			],
			[
				{ feed: { id: 9 }, display_status: 'included' },
				{ feed: { id: 10 }, display_status: 'removed' },
			]
		);
		expect( choices ).toEqual( [
			{ id: 9, name: 'Partner newsletter', added: true },
			{ id: 10, name: 'App', added: false },
		] );
	} );
} );

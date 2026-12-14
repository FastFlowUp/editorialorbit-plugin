/*
 * Custom feeds on Settings › Sites & feeds (SCR-HUB-01, SCR-HUB-06, M4-T31).
 *
 * @covers TC-FEED-005  (unit part) the form builds the POST /feeds body; the list words.
 * @covers TC-FEED-005b (unit part) the form refuses what the server refuses: name, slug, formats, item count.
 * @covers TC-FEED-005d (unit part) Delete names how many tasks will show Removed.
 */
import {
	bodyFromDraft,
	deleteSentence,
	draftFromFeed,
	emptyDraft,
	feedPath,
	feedUrl,
	formErrors,
	postsNow,
	readFeedRoute,
	ruleHasConditions,
	slugify,
	sourceSummary,
	validateDraft,
	visibilityLabel,
} from '../feeds/feeds-model';
import { viewUrl } from '../model';

describe( 'feed routes', () => {
	it( 'reads new, an ID and the preview', () => {
		expect( readFeedRoute( '?page=eorb-settings&tab=sites' ) ).toBeNull();
		expect( readFeedRoute( '?feed=new' ) ).toEqual( {
			feed: 'new',
			preview: false,
		} );
		expect( readFeedRoute( '?feed=7&view=preview' ) ).toEqual( {
			feed: 7,
			preview: true,
		} );
		expect( readFeedRoute( '?feed=abc' ) ).toBeNull();
	} );

	it( 'builds feed URLs and leaving a feed drops the parameter', () => {
		const base =
			'https://lumen.test/wp-admin/admin.php?page=eorb-settings&tab=sites';
		const url = feedUrl( base + '&site=3', 9, true );
		expect( url ).toContain( 'feed=9' );
		expect( url ).toContain( 'view=preview' );
		expect( url ).not.toContain( 'site=3' );
		expect( feedUrl( url, 0 ) ).toBe( base );
		expect( viewUrl( base + '&feed=9', 'problems' ) ).not.toContain(
			'feed='
		);
	} );
} );

describe( 'feed form', () => {
	it( 'makes slugs from names', () => {
		expect( slugify( 'Partner newsletter' ) ).toBe( 'partner-newsletter' );
		expect( slugify( '  Café  Été!! ' ) ).toBe( 'cafe-ete' );
		expect( slugify( 'x'.repeat( 80 ) ) ).toHaveLength( 60 );
	} );

	it( 'starts new feeds with RSS + JSON, private, 20 posts', () => {
		const draft = emptyDraft();
		expect( draft.formats ).toEqual( [ 'rss', 'json' ] );
		expect( draft.visibility ).toBe( 'private' );
		expect( draft.item_count ).toBe( '20' );
	} );

	it( 'refuses what the server refuses', () => {
		const errors = validateDraft( {
			...emptyDraft(),
			name: 'n'.repeat( 101 ),
			slug: 'Bad Slug',
			formats: [],
			item_count: '0',
			targeted: false,
		} );
		expect( Object.keys( errors ).sort() ).toEqual( [
			'formats',
			'item_count',
			'name',
			'selection',
			'slug',
		] );
		expect(
			validateDraft( {
				...emptyDraft(),
				name: 'Partner newsletter',
				slug: 'partner-newsletter',
			} )
		).toEqual( {} );
		expect(
			validateDraft( { ...emptyDraft(), item_count: '101' } ).item_count
		).toBeTruthy();
	} );

	it( 'builds the request body with the rule only when it has conditions', () => {
		const draft = {
			...emptyDraft(),
			name: ' Partner newsletter ',
			slug: 'partner-newsletter',
			formats: [ 'json', 'rss' ],
			useRule: true,
			rule: {
				campaign: [ '5' ],
				include_sub_campaigns: true,
				label: [ 'content_pillar:pricing' ],
				category: [],
				site: [],
			},
			extensions: {
				labels: [ 'content_pillar' ],
				fields: [ 'target_market' ],
			},
			visibility: 'public',
		};
		expect( bodyFromDraft( draft ) ).toEqual( {
			name: 'Partner newsletter',
			slug: 'partner-newsletter',
			formats: [ 'rss', 'json' ],
			selection: {
				targeted: true,
				rule: {
					campaign: [ 5 ],
					include_sub_campaigns: true,
					label: [ 'content_pillar:pricing' ],
					category: [],
					site: [],
				},
			},
			item_count: 20,
			content_mode: 'excerpt',
			include_image: true,
			extensions: {
				labels: [ 'content_pillar' ],
				fields: [ 'target_market' ],
			},
			visibility: 'public',
		} );
		expect(
			bodyFromDraft( { ...draft, rule: emptyDraft().rule } ).selection
				.rule
		).toBeNull();
		expect( ruleHasConditions( emptyDraft().rule ) ).toBe( false );
	} );

	it( 'round-trips a saved feed', () => {
		const feed = {
			name: 'Partner newsletter',
			slug: 'partner-newsletter',
			formats: [ 'rss' ],
			selection: { targeted: false, rule: { category: [ 4 ] } },
			item_count: 5,
			content_mode: 'full',
			include_image: false,
			extensions: { labels: [], fields: [] },
			visibility: 'private',
		};
		const draft = draftFromFeed( feed );
		expect( draft.useRule ).toBe( true );
		expect( draft.rule.category ).toEqual( [ '4' ] );
		expect( bodyFromDraft( draft ).selection ).toEqual( {
			targeted: false,
			rule: {
				campaign: [],
				include_sub_campaigns: true,
				label: [],
				category: [ 4 ],
				site: [],
			},
		} );
	} );

	it( 'maps server errors to fields', () => {
		expect( formErrors( { 'selection.rule': 'x', slug: 'y' } ) ).toEqual( {
			selection: 'x',
			slug: 'y',
		} );
	} );
} );

describe( 'feed list words', () => {
	it( 'says source, posts, visibility, path and delete', () => {
		expect(
			sourceSummary( { source: { targeted: true, rule: true } } )
		).toBe( 'Tasks that add it and a rule' );
		expect(
			sourceSummary( { source: { targeted: false, rule: true } } )
		).toBe( 'Posts that match a rule' );
		expect( postsNow( 1 ) ).toBe( '1 post now' );
		expect( postsNow( 12 ) ).toBe( '12 posts now' );
		expect(
			visibilityLabel( { visibility: 'private', token_last4: 'a1b2' } )
		).toBe( 'Private link …a1b2' );
		expect(
			feedPath( {
				urls: {
					rss: 'https://lumen.test/feed/eo/partner-newsletter.rss',
				},
			} )
		).toBe( '/feed/eo/partner-newsletter' );
		expect( deleteSentence( { targets: 2 } ) ).toContain(
			'2 tasks will show it as Removed.'
		);
		expect( deleteSentence( { targets: 0 } ) ).not.toContain( 'Removed' );
	} );
} );

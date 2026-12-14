/*
 * Settings › General › Site feed (settings-schema.md §7, M4-T11).
 *
 * @covers TC-FEED-001b (unit part) the feed address with plain permalinks is `?feed=json`.
 */
import { feedSettingsChanged, siteFeedUrl } from '../sections/site-feed-utils';

describe( 'site feed card', () => {
	it( 'finds the feed address from the REST root', () => {
		expect(
			siteFeedUrl( 'https://lumen.test/wp-json/editorialorbit/v1/' )
		).toBe( 'https://lumen.test/feed/json' );
		expect(
			siteFeedUrl( 'https://lumen.test/?rest_route=/editorialorbit/v1' )
		).toBe( 'https://lumen.test/?feed=json' );
		expect( siteFeedUrl( '' ) ).toBe( '' );
	} );

	it( 'notices changes only', () => {
		const saved = {
			post_types: [ 'post', 'page' ],
			discovery_link: true,
			expose_campaigns: false,
		};
		expect(
			feedSettingsChanged(
				{ ...saved, post_types: [ 'page', 'post' ] },
				saved
			)
		).toBe( false );
		expect(
			feedSettingsChanged( { ...saved, expose_campaigns: true }, saved )
		).toBe( true );
	} );
} );

/**
 * Visual regression: every story at 1440 × 900 and 390 × 844 (EO-DS-012). Each shot is
 * clipped to the story's content, so the 0.001 ratio applies to the component.
 * Baselines live in tests/visual/__screenshots__/ and are generated in the Playwright
 * Docker image only (`npm run visual:update`).
 *
 * @covers TC-DS-012 A diff above maxDiffPixelRatio 0.001 at 1440 or 390 fails, with the diff attached
 * @covers TC-DS-012e Same commit, same images: bundled fonts, animations off, fixed clock
 */
import { expect, test } from '@playwright/test';
import { openStory, readStories, storyClip } from '../storybook';

const VIEWPORTS = [
	{ width: 1440, height: 900 },
	{ width: 390, height: 844 },
];

// A fixed clock, so nothing date-dependent moves between runs (9 Nov 2026, ds.md).
const FIXED_NOW = new Date( '2026-11-09T09:00:00Z' );

for ( const story of readStories() ) {
	for ( const viewport of VIEWPORTS ) {
		test( `${ story.id } @ ${ viewport.width }`, async ( { page } ) => {
			await page.clock.setFixedTime( FIXED_NOW );
			await page.setViewportSize( viewport );
			await openStory( page, story.id );
			await expect( page ).toHaveScreenshot(
				`${ story.id }-${ viewport.width }.png`,
				{ fullPage: true, clip: await storyClip( page ) }
			);
		} );
	}
}

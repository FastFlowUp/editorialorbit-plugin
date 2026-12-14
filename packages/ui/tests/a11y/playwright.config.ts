/**
 * `npm run test:a11y`: axe over every Storybook story, target sizes and reduced motion
 * (EO-DS-003, TC-DS-003, TC-DS-003c, TC-DS-003d; CI ui-a11y).
 */
import { defineConfig, devices } from '@playwright/test';
import { BASE_URL, ensureStaticStorybook, webServer } from '../storybook';

ensureStaticStorybook();

export default defineConfig( {
	testDir: '.',
	testMatch: '*.spec.ts',
	fullyParallel: true,
	forbidOnly: !! process.env.CI,
	retries: 0,
	reporter: process.env.CI ? [ [ 'list' ], [ 'github' ] ] : 'list',
	outputDir: '../../test-results/a11y',
	use: {
		...devices[ 'Desktop Chrome' ],
		baseURL: BASE_URL,
		viewport: { width: 1440, height: 900 },
	},
	webServer,
} );

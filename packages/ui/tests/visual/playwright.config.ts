/**
 * `npm run test:visual`: screenshots of every story at 1440 and 390 px (EO-DS-012,
 * TC-DS-012; CI ui-visual). Meant to run inside the official Playwright Docker image
 * (`npm run visual`), so fonts and rendering are the same on every machine.
 * `VISUAL_SNAPSHOT_DIR` writes the baselines somewhere else (local trial runs).
 */
import { defineConfig, devices } from '@playwright/test';
import { BASE_URL, ensureStaticStorybook, webServer } from '../storybook';

ensureStaticStorybook();

const snapshotDir =
	process.env.VISUAL_SNAPSHOT_DIR || '{testDir}/__screenshots__';

export default defineConfig( {
	testDir: '.',
	testMatch: 'stories.spec.ts',
	fullyParallel: true,
	forbidOnly: !! process.env.CI,
	retries: 0,
	reporter: process.env.CI
		? [ [ 'list' ], [ 'html', { open: 'never' } ] ]
		: 'list',
	outputDir: '../../test-results/visual',
	snapshotPathTemplate: `${ snapshotDir }/{arg}{ext}`,
	expect: {
		toHaveScreenshot: {
			maxDiffPixelRatio: 0.001,
			threshold: 0,
			animations: 'disabled',
			caret: 'hide',
			scale: 'css',
		},
	},
	use: {
		...devices[ 'Desktop Chrome' ],
		baseURL: BASE_URL,
		deviceScaleFactor: 1,
		reducedMotion: 'reduce',
		timezoneId: 'Europe/London',
		locale: 'en-GB',
	},
	webServer,
} );

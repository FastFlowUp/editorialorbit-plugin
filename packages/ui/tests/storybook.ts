/**
 * Shared helpers for the Playwright runs over the static Storybook (a11y and visual).
 */
import { execSync } from 'node:child_process';
import { existsSync, readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import type { Page } from '@playwright/test';

export const PACKAGE_ROOT = resolve(
	dirname( fileURLToPath( import.meta.url ) ),
	'..'
);
export const STATIC_DIR = resolve( PACKAGE_ROOT, 'storybook-static' );
export const PORT = Number( process.env.STORYBOOK_PORT ?? 6006 );
export const BASE_URL =
	process.env.STORYBOOK_URL ?? `http://localhost:${ PORT }`;

export interface StoryEntry {
	id: string;
	title: string;
	name: string;
	type: 'story' | 'docs';
}

/** Builds the static Storybook once when it is missing (local runs). */
export function ensureStaticStorybook(): void {
	if ( process.env.STORYBOOK_URL ) {
		return;
	}
	if ( ! existsSync( resolve( STATIC_DIR, 'index.json' ) ) ) {
		execSync( 'npm run build-storybook', {
			cwd: PACKAGE_ROOT,
			stdio: 'inherit',
		} );
	}
}

/** Every story (not docs page) in storybook-static/index.json. */
export function readStories(): StoryEntry[] {
	const index = JSON.parse(
		readFileSync( resolve( STATIC_DIR, 'index.json' ), 'utf8' )
	) as { entries: Record< string, StoryEntry > };
	return Object.values( index.entries ).filter(
		( entry ) => entry.type === 'story'
	);
}

/** The same server for both configs. */
export const webServer = process.env.STORYBOOK_URL
	? undefined
	: {
			command: `node scripts/serve-storybook.mjs ${ PORT }`,
			cwd: PACKAGE_ROOT,
			url: `${ BASE_URL }/index.json`,
			reuseExistingServer: ! process.env.CI,
			timeout: 60_000,
	  };

/**
 * Opens one story in the preview iframe and waits until it has rendered and played,
 * the Orbit root is ready, fonts are loaded and pseudo-states are applied.
 */
export async function openStory( page: Page, id: string ): Promise< void > {
	await page.goto(
		`/iframe.html?id=${ encodeURIComponent( id ) }&viewMode=story`
	);
	const phase = await page.waitForFunction(
		() => {
			const render = (
				window as unknown as {
					__STORYBOOK_PREVIEW__?: {
						currentRender?: { phase?: string };
					};
				}
			 ).__STORYBOOK_PREVIEW__?.currentRender;
			const current = render?.phase;
			return current &&
				[ 'completed', 'finished', 'errored', 'aborted' ].includes(
					current
				)
				? current
				: false;
		},
		undefined,
		{ timeout: 15_000 }
	);
	const settled = await phase.jsonValue();
	if ( settled === 'errored' || settled === 'aborted' ) {
		throw new Error( `Story ${ id } ${ settled }.` );
	}
	await page.locator( '[data-orbit-ready]' ).first().waitFor();
	await page.evaluate( async () => {
		await document.fonts.ready;
		// Two frames: pseudo-states applies its classes in a timeout after render.
		await new Promise( ( done ) =>
			requestAnimationFrame( () => requestAnimationFrame( done ) )
		);
	} );
}

/**
 * The box around what the story renders (inside the Orbit root and the portal), plus a
 * margin for focus rings and shadows. Screenshots are clipped to it so
 * `maxDiffPixelRatio: 0.001` measures the component, not an empty page around it.
 */
export async function storyClip(
	page: Page,
	margin = 12
): Promise< { x: number; y: number; width: number; height: number } > {
	const box = await page.evaluate( () => {
		const union = { left: Infinity, top: Infinity, right: 0, bottom: 0 };
		const nodes = document.querySelectorAll(
			'#storybook-root .eo-root > *, #storybook-root .eo-root > * *, .eo-portal *'
		);
		nodes.forEach( ( node ) => {
			const rect = node.getBoundingClientRect();
			if ( ! rect.width || ! rect.height ) {
				return;
			}
			union.left = Math.min( union.left, rect.left + window.scrollX );
			union.top = Math.min( union.top, rect.top + window.scrollY );
			union.right = Math.max( union.right, rect.right + window.scrollX );
			union.bottom = Math.max(
				union.bottom,
				rect.bottom + window.scrollY
			);
		} );
		return {
			...union,
			pageWidth: document.documentElement.scrollWidth,
			pageHeight: document.documentElement.scrollHeight,
		};
	} );
	if ( ! Number.isFinite( box.left ) ) {
		return { x: 0, y: 0, width: box.pageWidth, height: box.pageHeight };
	}
	const x = Math.max( 0, Math.floor( box.left - margin ) );
	const y = Math.max( 0, Math.floor( box.top - margin ) );
	return {
		x,
		y,
		width: Math.min( box.pageWidth, Math.ceil( box.right + margin ) ) - x,
		height:
			Math.min( box.pageHeight, Math.ceil( box.bottom + margin ) ) - y,
	};
}

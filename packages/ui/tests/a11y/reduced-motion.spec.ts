/**
 * Overlays with `prefers-reduced-motion: reduce` emulated appear without motion.
 *
 * @covers TC-DS-003d Drawer, Dialog, Popover and Toast: computed transition-duration 0s, no transform animation
 */
import { expect, test } from '@playwright/test';
import { openStory } from '../storybook';

const STORIES = [
	// The open state of each overlay (`Default` is the closed trigger for the first three).
	'components-drawer--active',
	'components-dialog--active',
	'components-popover--active',
	'components-toast--default',
];

test.use( { reducedMotion: 'reduce' } );

for ( const id of STORIES ) {
	test( `reduced motion: ${ id }`, async ( { page } ) => {
		await openStory( page, id );
		const moving = await page.evaluate( () => {
			const found: string[] = [];
			const seconds = ( value: string ) =>
				value
					.split( ',' )
					.map(
						( part ) =>
							parseFloat( part ) *
							( part.trim().endsWith( 'ms' ) ? 0.001 : 1 )
					);
			document
				.querySelectorAll(
					'#storybook-root .eo-root, #storybook-root .eo-root *, .eo-portal, .eo-portal *'
				)
				.forEach( ( element ) => {
					const style = getComputedStyle( element );
					const name = `${ element.tagName.toLowerCase() }.${ String(
						( element as HTMLElement ).className
					)
						.trim()
						.split( /\s+/ )
						.join( '.' ) }`;
					if (
						seconds( style.transitionDuration ).some(
							( s ) => s > 0.001
						)
					) {
						found.push(
							`${ name } transition ${ style.transitionDuration }`
						);
					}
					if (
						style.animationName !== 'none' &&
						seconds( style.animationDuration ).some(
							( s ) => s > 0.001
						)
					) {
						found.push(
							`${ name } animation ${ style.animationName } ${ style.animationDuration }`
						);
					}
				} );
			return found;
		} );
		expect( moving, `${ id } still moves with reduced motion` ).toEqual(
			[]
		);
		// The overlay is actually on screen, so the check above saw it.
		await expect(
			page
				.locator(
					'[role="dialog"], [role="alertdialog"], .eo-popover, .eo-toast'
				)
				.first()
		).toBeVisible();
	} );
}

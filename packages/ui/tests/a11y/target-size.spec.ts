/**
 * Target size over every story in the static Storybook (WCAG 2.2 SC 2.5.8, AA).
 *
 * Every pointer target is at least 24 × 24 px, measured on the element a pointer
 * actually hits: a native checkbox or radio that sits in its `<label>` is measured
 * with the label. The two WCAG exceptions apply: a link inside running text, and an
 * undersized target whose 24 px circle (centred on it) touches no other target and no
 * other undersized target's circle. Visually hidden controls (Ariakit's 1 × 1 px
 * "Dismiss popup" button for screen readers) and disabled ones (axe skips them too)
 * are not checked.
 *
 * @covers TC-DS-003c Every interactive element in every story is at least 24 × 24 px
 */
import { expect, test } from '@playwright/test';
import { openStory, readStories } from '../storybook';

const MIN = 24;

const INTERACTIVE = [
	'button',
	'a[href]',
	'input:not([type="hidden"])',
	'select',
	'textarea',
	'summary',
	'[role="button"]',
	'[role="link"]',
	'[role="tab"]',
	'[role="menuitem"]',
	'[role="menuitemcheckbox"]',
	'[role="menuitemradio"]',
	'[role="option"]',
	'[role="checkbox"]',
	'[role="radio"]',
	'[role="switch"]',
	'[role="slider"]',
	'[role="treeitem"]',
].join( ', ' );

for ( const story of readStories() ) {
	test( `target size: ${ story.title } › ${ story.name }`, async ( {
		page,
	} ) => {
		await openStory( page, story.id );
		const small = await page.evaluate(
			( { selector, min } ) => {
				interface Target {
					element: Element;
					rect: DOMRect;
					undersized: boolean;
				}
				const describe = ( element: Element, rect: DOMRect ) => {
					const classes =
						typeof element.className === 'string'
							? element.className
									.trim()
									.split( /\s+/ )
									.join( '.' )
							: '';
					const name = (
						element.getAttribute( 'aria-label' ) ??
						element.textContent ??
						''
					)
						.trim()
						.slice( 0, 40 );
					return `${ element.tagName.toLowerCase() }${
						classes ? '.' + classes : ''
					} "${ name }" ${ Math.round( rect.width ) }×${ Math.round(
						rect.height
					) }`;
				};
				const targets: Target[] = [];
				const seen = new Set< Element >();
				document
					.querySelectorAll( '#storybook-root .eo-root, .eo-portal' )
					.forEach( ( root ) => {
						root.querySelectorAll( selector ).forEach(
							( element ) => {
								if (
									element.closest(
										'[inert], [aria-hidden="true"]'
									) ||
									( element as HTMLElement ).matches(
										':disabled, [aria-disabled="true"]'
									)
								) {
									return;
								}
								const style = getComputedStyle( element );
								if (
									style.display === 'none' ||
									style.visibility === 'hidden'
								) {
									return;
								}
								let target: Element = element;
								// A native control in its label: the label is what a pointer hits.
								if (
									element instanceof HTMLInputElement &&
									[ 'checkbox', 'radio' ].includes(
										element.type
									)
								) {
									const label =
										element.closest( 'label' ) ??
										( element.id
											? document.querySelector(
													`label[for="${ CSS.escape(
														element.id
													) }"]`
											  )
											: null );
									if ( label ) {
										target = label;
									}
								}
								const rect = target.getBoundingClientRect();
								// Visually hidden (screen-reader only) controls.
								if ( rect.width <= 1 || rect.height <= 1 ) {
									return;
								}
								// WCAG 2.5.8 inline exception: a link inside a sentence.
								if (
									target.tagName === 'A' &&
									getComputedStyle( target ).display ===
										'inline'
								) {
									return;
								}
								if ( seen.has( target ) ) {
									return;
								}
								seen.add( target );
								targets.push( {
									element: target,
									rect,
									// Rounded: sub-pixel layout is not a smaller target.
									undersized:
										Math.round( rect.width ) < min ||
										Math.round( rect.height ) < min,
								} );
							}
						);
					} );

				const radius = min / 2;
				const centre = ( rect: DOMRect ) => ( {
					x: rect.left + rect.width / 2,
					y: rect.top + rect.height / 2,
				} );
				const related = ( a: Element, b: Element ) =>
					a === b || a.contains( b ) || b.contains( a );
				const circleHitsRect = ( rect: DOMRect, other: DOMRect ) => {
					const { x, y } = centre( rect );
					const dx = Math.max( other.left - x, 0, x - other.right );
					const dy = Math.max( other.top - y, 0, y - other.bottom );
					return dx * dx + dy * dy < radius * radius;
				};
				const found: string[] = [];
				targets
					.filter( ( target ) => target.undersized )
					.forEach( ( target ) => {
						// WCAG 2.5.8 spacing exception.
						const crowded = targets.some( ( other ) => {
							if ( related( target.element, other.element ) ) {
								return false;
							}
							if ( circleHitsRect( target.rect, other.rect ) ) {
								return true;
							}
							if ( ! other.undersized ) {
								return false;
							}
							const a = centre( target.rect );
							const b = centre( other.rect );
							return Math.hypot( a.x - b.x, a.y - b.y ) < min;
						} );
						if ( crowded ) {
							found.push(
								describe( target.element, target.rect )
							);
						}
					} );
				return found;
			},
			{ selector: INTERACTIVE, min: MIN }
		);
		expect(
			small,
			`${ story.id } has crowded targets under 24 × 24 px`
		).toEqual( [] );
	} );
}

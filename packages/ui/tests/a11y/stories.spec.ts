/**
 * axe-core over every story in the static Storybook.
 *
 * @covers TC-DS-003 0 violations at wcag2a, wcag2aa, wcag21a, wcag21aa and wcag22aa on every story;
 *                   the number of stories checked equals the number in index.json
 */
import AxeBuilder from '@axe-core/playwright';
import { expect, test } from '@playwright/test';
import { openStory, readStories } from '../storybook';
import { AXE_RULES, AXE_TAGS } from './axe-options';

const stories = readStories();

test( `checks all ${ stories.length } stories in index.json`, () => {
	expect( stories.length ).toBeGreaterThan( 0 );
	expect( new Set( stories.map( ( story ) => story.id ) ).size ).toBe(
		stories.length
	);
} );

for ( const story of stories ) {
	test( `axe: ${ story.title } › ${ story.name }`, async ( { page } ) => {
		await openStory( page, story.id );
		// One options object: AxeBuilder.options() replaces what withTags() set.
		const results = await new AxeBuilder( { page } )
			.options( {
				runOnly: { type: 'tag', values: AXE_TAGS },
				rules: AXE_RULES,
			} )
			.exclude( '#storybook-docs' )
			.analyze();
		const violations = results.violations.map( ( violation ) => ( {
			rule: violation.id,
			impact: violation.impact,
			help: violation.help,
			targets: violation.nodes.map( ( node ) => node.target.join( ' ' ) ),
		} ) );
		expect( violations, `${ story.id } has axe violations` ).toEqual( [] );
	} );
}

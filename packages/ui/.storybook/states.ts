/**
 * Story parameters that force a state with storybook-addon-pseudo-states
 * (architecture §3: Hover, Focus and Active stories are forced, not hovered).
 * Each takes the selector of the element that receives the state.
 */
export const forceHover = ( selector: string ) => ( {
	pseudo: { hover: [ selector ] },
} );

export const forceFocus = ( selector: string ) => ( {
	pseudo: { focusVisible: [ selector ], focus: [ selector ] },
} );

export const forceActive = ( selector: string ) => ( {
	pseudo: { hover: [ selector ], active: [ selector ] },
} );

/** The wiki page a story's docs link back to. */
export const wikiPage = ( file: string ) => ( {
	docs: {
		description: {
			component: `Spec: wiki page \`docs/02-design/design-system/components/${ file }.md\` · catalogue \`docs/02-design/mockups.html#ds-${ file }\`.`,
		},
	},
} );

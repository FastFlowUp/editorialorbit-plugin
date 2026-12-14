import type { Meta, StoryObj } from '@storybook/react';
import { Tooltip } from './Tooltip';
import { Button } from '../../primitives/Button';
import { IconButton } from '../../primitives/IconButton';
import { IconMore } from '../../icons';
import { forceActive, wikiPage } from '../../../.storybook/states';

const meta = {
	title: 'Components/Tooltip',
	component: Tooltip,
	parameters: {
		...wikiPage( 'tooltip' ),
		// Room for the bubble above the anchor.
		orbitLayout: 'padded',
	},
	args: {
		content: 'More actions',
		children: (
			<IconButton
				icon={ IconMore }
				label="More actions"
				tooltip={ false }
			/>
		),
	},
	decorators: [
		( Story ) => (
			<div style={ { paddingBlockStart: 'var(--eo-space-12)' } }>
				<Story />
			</div>
		),
	],
} satisfies Meta< typeof Tooltip >;

export default meta;
type Story = StoryObj< typeof meta >;

/**
 * Opens the bubble the way a keyboard user does (focus shows it at once), then waits
 * until it is placed, so screenshots don't depend on the hover timer.
 */
const showBubble: Story[ 'play' ] = async ( { canvasElement } ) => {
	canvasElement
		.querySelector< HTMLElement >( 'button, [tabindex="0"]' )
		?.focus();
	for ( let tries = 0; tries < 50; tries++ ) {
		const bubble = document.querySelector( '.eo-portal .eo-tooltip' );
		if ( bubble?.hasAttribute( 'data-enter' ) ) {
			return;
		}
		await new Promise( ( resolve ) => setTimeout( resolve, 20 ) );
	}
};

// States (tooltip.md "States"; Loading and Error don't apply).
/** Hidden until the anchor is hovered or focused. */
export const Default: Story = {};
/** As it shows 500 ms after the pointer rests on the anchor. */
export const Hover: Story = { play: showBubble };
/** Keyboard focus shows it at once. */
export const Focus: Story = { play: showBubble };
/** Pointer down hides it, so it never covers a menu that opens. */
export const Active: Story = {
	parameters: forceActive( '.eo-icon-button' ),
};
/** A disabled control still shows why. */
export const Disabled: Story = {
	args: {
		kind: 'description',
		content: "You can't publish this task. Ask Maya Chen.",
		children: (
			<Button variant="primary" disabled>
				Publish
			</Button>
		),
	},
	play: showBubble,
};
/** No content: the anchor renders on its own. */
export const Empty: Story = { args: { content: '' }, play: showBubble };

// Variants
export const Description: Story = {
	args: {
		kind: 'description',
		content: 'Mon 9 Nov 2026, 10:12',
		children: (
			<Button variant="tertiary" size="sm">
				3 hours ago
			</Button>
		),
	},
	play: showBubble,
};
export const WithShortcut: Story = {
	args: { content: 'More actions', shortcut: [ 'Mod', 'Shift', 'M' ] },
	play: showBubble,
};
export const PlacementBottom: Story = {
	args: { placement: 'bottom' },
	play: showBubble,
};

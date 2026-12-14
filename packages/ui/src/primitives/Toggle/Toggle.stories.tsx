import type { Meta, StoryObj } from '@storybook/react';
import { Toggle } from './Toggle';
import { forceFocus, forceHover, wikiPage } from '../../../.storybook/states';

const meta = {
	title: 'Components/Toggle',
	component: Toggle,
	parameters: wikiPage( 'toggle' ),
	args: {
		label: 'Include sub-campaigns',
		description: 'Show tasks from every sub-campaign in this view.',
	},
} satisfies Meta< typeof Toggle >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (toggle.md "States"; Empty doesn't apply).
export const Default: Story = {};
export const Hover: Story = { parameters: forceHover( '.eo-toggle' ) };
export const Focus: Story = {
	parameters: forceFocus( '.eo-toggle__track' ),
	args: { defaultChecked: true },
};
export const Active: Story = { args: { defaultChecked: true } };
export const Disabled: Story = {
	args: {
		label: 'Pause all publishing',
		description: 'Turn on Workflows first',
		disabled: true,
	},
};
export const Loading: Story = {
	args: { label: 'Briefs', defaultChecked: true, loading: true },
};
export const Error: Story = {
	args: {
		label: 'AI',
		description: 'Writers can ask AI for help.',
		onChange: () =>
			Promise.reject(
				new globalThis.Error( "Couldn't turn on AI. Check your key." )
			),
	},
	play: async ( { canvasElement } ) => {
		canvasElement
			.querySelector< HTMLButtonElement >( '[role="switch"]' )
			?.click();
		// Let the rejected save settle before the story counts as rendered.
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
	},
};

// Variants
export const Trailing: Story = {
	args: {
		variant: 'trailing',
		label: 'Briefs',
		description: 'Write a brief before the draft starts.',
		defaultChecked: true,
	},
	decorators: [
		( Story ) => (
			<div style={ { maxWidth: 'var(--eo-size-layout-drawer)' } }>
				<Story />
			</div>
		),
	],
};

// Sizes
export const SizeSm: Story = { args: { size: 'sm', defaultChecked: true } };
export const SizeMd: Story = { args: { size: 'md', defaultChecked: true } };

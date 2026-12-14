import type { Meta, StoryObj } from '@storybook/react';
import { Button } from '../../primitives/Button';
import { Banner } from './Banner';
import { forceFocus, wikiPage } from '../../../.storybook/states';

const meta = {
	title: 'Components/Banner',
	component: Banner,
	parameters: wikiPage( 'banner' ),
	args: {
		kind: 'info',
		children: 'Reports stopped updating on 3 Nov.',
		actions: <Button size="sm">Reconnect Google</Button>,
		dismissible: true,
	},
} satisfies Meta< typeof Banner >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (banner.md "States"; hover, active, disabled and empty don't apply).
export const Default: Story = {};
export const Focus: Story = {
	parameters: forceFocus( '.eo-banner__actions .eo-button' ),
};
export const Loading: Story = {
	args: {
		actions: (
			<Button size="sm" loading>
				Reconnect Google
			</Button>
		),
	},
};
export const Error: Story = {
	args: {
		kind: 'error',
		title: "Couldn't load tasks",
		children: 'The server took too long to answer. Try again.',
		actions: <Button size="sm">Try again</Button>,
		dismissible: false,
		details: 'EOC-504 · request 7f3a2c',
	},
};

// Variants
export const Info: Story = {
	args: { children: 'Managed by EditorialOrbit.', actions: null },
};
export const Success: Story = {
	args: {
		kind: 'success',
		children: 'Import finished: 412 tasks.',
		actions: <Button size="sm">View tasks</Button>,
	},
};
export const Warning: Story = {
	args: {
		kind: 'warning',
		title: 'The approval check is off',
		children: 'Tasks can be published without an approval.',
		actions: <Button size="sm">Turn it on</Button>,
		dismissible: false,
	},
};
export const Page: Story = {
	args: {
		kind: 'warning',
		placement: 'page',
		children: 'Publishing is paused for all sites.',
		actions: <Button size="sm">Turn publishing back on</Button>,
		dismissible: false,
	},
	parameters: { orbitLayout: 'fullscreen' },
};
export const PageError: Story = {
	args: {
		kind: 'error',
		placement: 'page',
		children:
			'This site looks like a copy. Publishing is off until you confirm.',
		actions: <Button size="sm">Review</Button>,
		dismissible: false,
	},
	parameters: { orbitLayout: 'fullscreen' },
};

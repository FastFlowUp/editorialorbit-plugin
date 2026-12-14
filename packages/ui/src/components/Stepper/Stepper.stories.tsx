import type { Meta, StoryObj } from '@storybook/react';
import { Stepper } from './Stepper';
import type { StepperStepData } from './Stepper';
import {
	forceActive,
	forceFocus,
	forceHover,
	wikiPage,
} from '../../../.storybook/states';

const onboarding: StepperStepData[] = [
	{ id: 'welcome', label: 'Welcome' },
	{ id: 'features', label: 'Features' },
	{ id: 'steps', label: 'Review steps' },
	{ id: 'team', label: 'Your team' },
];

const addSite: StepperStepData[] = [
	{ id: 'address', label: 'Address' },
	{ id: 'install', label: 'Install the Connector' },
	{ id: 'done', label: 'Done' },
];

const meta = {
	title: 'Components/Stepper',
	component: Stepper,
	parameters: wikiPage( 'stepper' ),
	args: {
		steps: onboarding,
		current: 'features',
		onStepSelect: () => {},
	},
} satisfies Meta< typeof Stepper >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (stepper.md "States"; Empty is not applicable: always two steps or more).
export const Default: Story = {};
export const Hover: Story = {
	parameters: forceHover( '.eo-stepper__item--button' ),
};
export const Focus: Story = {
	parameters: forceFocus( '.eo-stepper__item--button' ),
};
export const Active: Story = {
	args: { current: 'steps' },
	parameters: forceActive( '.eo-stepper__item--button' ),
};
export const Disabled: Story = {
	args: {
		steps: [
			{ id: 'welcome', label: 'Welcome' },
			{ id: 'features', label: 'Features' },
			{ id: 'sso', label: 'Single sign-on', status: 'unavailable' },
			{ id: 'team', label: 'Your team' },
		],
	},
};
export const Loading: Story = { args: { busy: true } };
export const Error: Story = {
	args: {
		steps: [
			{ id: 'address', label: 'Address', status: 'done' },
			{ id: 'install', label: 'Install the Connector', status: 'error' },
			{ id: 'done', label: 'Done' },
		],
		current: 'install',
	},
};

// Variants
export const Horizontal: Story = {
	args: { orientation: 'horizontal', steps: addSite, current: 'install' },
};
export const Vertical: Story = {
	args: {
		orientation: 'vertical',
		style: { width: 240 },
		steps: [
			...onboarding,
			{ id: 'task', label: 'First task', optional: true },
		],
	},
};
/** Under 600px wide (the 390 screenshot) the list folds to "Step 2 of 4 · Features". */
export const CounterOnly: Story = {
	parameters: { viewport: { defaultViewport: 'mobile1' } },
};

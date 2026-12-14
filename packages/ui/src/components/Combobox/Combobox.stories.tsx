import type { Meta, StoryObj } from '@storybook/react';
import { FormField } from '../FormField';
import { Combobox } from './Combobox';
import type { ComboboxOption } from './Combobox';
import { forceFocus, forceHover, wikiPage } from '../../../.storybook/states';
import { openWith } from '../../../.storybook/open';

const open = openWith( '.eo-combobox__input', '.eo-combobox__list' );

const people: ComboboxOption[] = [
	{
		value: '12',
		label: 'Priya Shah',
		hint: 'Approver',
		group: 'People',
		avatarId: 12,
	},
	{
		value: '7',
		label: 'Daniel Okafor',
		hint: 'Author',
		group: 'People',
		avatarId: 7,
	},
	{
		value: '31',
		label: 'Maya Chen',
		hint: 'Editor',
		group: 'People',
		avatarId: 31,
	},
	{
		value: 'team-1',
		label: 'Lumen editors',
		hint: '4 people',
		group: 'Teams',
		kind: 'team',
		avatarId: 'team-1',
	},
];

const labels: ComboboxOption[] = [
	{ value: 'pillar', label: 'Pillar' },
	{ value: 'launch', label: 'Product launch' },
	{ value: 'q4', label: 'Q4' },
	{ value: 'faq', label: 'FAQ' },
];

const meta = {
	title: 'Components/Combobox',
	component: Combobox,
	parameters: wikiPage( 'combobox' ),
	args: {
		options: [
			{ value: 'q4', label: 'Q4 Product Launch' },
			{ value: 'spring', label: 'Spring refresh' },
			{ value: 'summit', label: 'Lumen Summit 2027' },
		],
		placeholder: 'Search campaigns…',
	},
	render: ( args ) => (
		<FormField label="Campaign">
			<Combobox { ...args } />
		</FormField>
	),
	decorators: [
		( Story ) => (
			<div
				style={ {
					maxWidth: 'calc(var(--eo-space-16) * 6)',
					minHeight: 'calc(var(--eo-space-16) * 5)',
					padding: 'var(--eo-space-4)',
				} }
			>
				<Story />
			</div>
		),
	],
} satisfies Meta< typeof Combobox >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (combobox.md "States")
export const Default: Story = {};
export const Hover: Story = { parameters: forceHover( '.eo-combobox' ) };
export const Focus: Story = { parameters: forceFocus( '.eo-combobox__input' ) };
export const Active: Story = { play: open };
export const Disabled: Story = {
	args: {
		disabled: true,
		multiple: true,
		options: labels,
		defaultValue: [ 'pillar', 'q4' ],
	},
};
export const Loading: Story = {
	args: { options: () => new Promise( () => {} ) },
	play: open,
};
export const Error: Story = {
	args: {
		options: () => Promise.reject( new globalThis.Error( 'offline' ) ),
	},
	play: async ( context ) => {
		await open( context );
		await new Promise( ( resolve ) => setTimeout( resolve, 300 ) );
	},
};
export const Empty: Story = {
	args: { options: [] },
	play: open,
};

// Variants
export const Single: Story = { args: { defaultValue: 'q4' } };
export const Multiple: Story = {
	args: {
		variant: 'multiple',
		options: labels,
		defaultValue: [ 'pillar', 'launch' ],
		placeholder: 'Add labels…',
		onCreate: ( query ) =>
			Promise.resolve( { value: query.toLowerCase(), label: query } ),
	},
	play: open,
};
export const People: Story = {
	args: {
		variant: 'people',
		multiple: true,
		options: people,
		defaultValue: [ '12' ],
		placeholder: 'Search people…',
	},
	play: open,
};
export const Inline: Story = {
	args: { variant: 'inline', options: people, placeholder: '@mention' },
};

// Sizes
export const SizeSm: Story = { args: { size: 'sm' } };
export const SizeMd: Story = { args: { size: 'md' } };

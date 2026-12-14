import type { Meta, StoryObj } from '@storybook/react';
import { FormField } from './FormField';
import { Input } from '../../primitives/Input';
import { RadioGroup } from '../../primitives/Radio';
import { Toggle } from '../../primitives/Toggle';
import { wikiPage } from '../../../.storybook/states';

const meta = {
	title: 'Components/FormField',
	component: FormField,
	parameters: wikiPage( 'form-field' ),
	args: {
		label: 'Search description',
		help: 'Shown under the title in search results.',
		children: (
			<Input width="full" placeholder="e.g. How we plan a launch" />
		),
	},
	decorators: [
		( Story ) => (
			<div style={ { maxWidth: 'var(--eo-size-layout-dialog)' } }>
				<Story />
			</div>
		),
	],
} satisfies Meta< typeof FormField >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (form-field.md "States"; the control owns hover, focus and active).
export const Default: Story = {};
export const Disabled: Story = {
	args: {
		label: 'Feed link',
		help: 'Turn on Distribution to get a feed.',
		children: <Input width="full" disabled defaultValue="" />,
	},
};
export const Loading: Story = {
	args: {
		label: 'Web address',
		help: 'Checking…',
		children: (
			<Input width="full" loading defaultValue="https://blog.lumen.com" />
		),
	},
};
export const Error: Story = {
	args: {
		required: true,
		error: 'Add a search description before you submit.',
		counter: { value: 0, max: 160 },
	},
};

// Variants (layouts)
export const Stacked: Story = {
	args: { layout: 'stacked', optional: true },
};
export const Inline: Story = {
	args: {
		layout: 'inline',
		label: 'Include sub-campaigns',
		help: 'Show tasks from every sub-campaign in this view.',
		children: <Toggle label="Include sub-campaigns" defaultChecked />,
	},
};
export const SettingsRow: Story = {
	args: {
		layout: 'settings-row',
		label: 'Email sender name',
		help: 'Default: your site title.',
		children: <Input width="wide" defaultValue="Lumen editorial" />,
	},
	decorators: [
		( Story ) => (
			<div
				style={ {
					maxWidth: 'var(--eo-size-layout-settings-body-max)',
				} }
			>
				<Story />
			</div>
		),
	],
};
export const Group: Story = {
	args: {
		layout: 'group',
		label: 'Who must approve',
		help: 'Applies to every review step in this workflow.',
		children: (
			<RadioGroup
				defaultValue="all"
				options={ [
					{ value: 'all', label: 'Everyone listed' },
					{ value: 'any', label: 'Any one of them' },
				] }
			/>
		),
	},
};

export const Counter: Story = {
	args: {
		label: 'Title',
		counter: { value: 152, max: 160 },
		children: (
			<Input
				width="full"
				defaultValue="How we plan a product launch across three sites, two teams and one calendar without losing track of a single task"
			/>
		),
	},
};

export const ErrorSummary: Story = {
	render: () => (
		<form noValidate>
			<FormField.ErrorSummary
				focusOnShow={ false }
				errors={ [
					{
						fieldId: 'story-description',
						message: 'Add a search description before you submit.',
					},
					{ fieldId: 'story-due', message: 'Pick a due date.' },
				] }
			/>
			<FormField
				id="story-description"
				label="Search description"
				required
				error="Add a search description before you submit."
			>
				<Input width="full" />
			</FormField>
			<FormField
				id="story-due"
				label="Due date"
				required
				error="Pick a due date."
			>
				<Input placeholder="e.g. 20 Nov 2026" />
			</FormField>
		</form>
	),
};

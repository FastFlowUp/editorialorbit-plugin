import type { Meta, StoryObj } from '@storybook/react';
import { IconChevronDown } from '../../icons';
import { Button } from '../../primitives/Button';
import { Checkbox } from '../../primitives/Checkbox';
import { Input } from '../../primitives/Input';
import { SkeletonRows } from '../../primitives/Skeleton';
import { FormField } from '../FormField';
import { Popover, PopoverFooter } from './Popover';
import { forceHover, wikiPage } from '../../../.storybook/states';

const columns = (
	<>
		<Checkbox label="Status" defaultChecked />
		<Checkbox label="Due date" defaultChecked />
		<Checkbox label="Depends on" />
		<PopoverFooter>
			<Button variant="tertiary" size="sm">
				Reset
			</Button>
			<Button variant="primary" size="sm">
				Done
			</Button>
		</PopoverFooter>
	</>
);

const quickCreate = (
	<>
		<FormField label="Title">
			<Input width="full" placeholder="e.g. Lumen 3.0 launch FAQ" />
		</FormField>
		<FormField label="Due date">
			<Input width="full" defaultValue="12 Nov 2026" />
		</FormField>
		<PopoverFooter>
			<Button variant="primary" size="sm">
				Create task
			</Button>
		</PopoverFooter>
	</>
);

const meta = {
	title: 'Components/Popover',
	component: Popover,
	parameters: wikiPage( 'popover' ),
	args: {
		trigger: (
			<Button trailing={ <IconChevronDown aria-hidden /> }>
				Columns
			</Button>
		),
		title: 'Columns',
		children: columns,
	},
	decorators: [
		( Story ) => (
			<div style={ { minHeight: 'calc(var(--eo-space-16) * 6)' } }>
				<Story />
			</div>
		),
	],
} satisfies Meta< typeof Popover >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (popover.md "States").
export const Default: Story = {};
export const Hover: Story = {
	args: {
		hover: true,
		open: true,
		title: undefined,
		'aria-label': 'Lumen 3.0 launch FAQ',
		trigger: <a href="#task-1">Lumen 3.0 launch FAQ</a>,
		children: (
			<p style={ { margin: 0 } }>In review · due 12 Nov · Priya Shah</p>
		),
	},
	parameters: forceHover( 'a' ),
};
export const Focus: Story = {
	args: {
		open: true,
		title: 'New task',
		size: 'lg',
		trigger: <Button>New task</Button>,
		children: quickCreate,
	},
};
export const Active: Story = { args: { open: true } };
export const Disabled: Story = {
	args: { trigger: <Button disabled>Columns</Button> },
};
export const Loading: Story = {
	args: {
		open: true,
		children: (
			<>
				<SkeletonRows rows={ 3 } rowHeight={ 40 } />
				<PopoverFooter>
					<Button variant="primary" size="sm" loading>
						Done
					</Button>
				</PopoverFooter>
			</>
		),
	},
};
export const Error: Story = {
	args: {
		open: true,
		title: 'New task',
		size: 'lg',
		trigger: <Button>New task</Button>,
		children: (
			<>
				<FormField label="Title" error="Add a title.">
					<Input width="full" />
				</FormField>
				<PopoverFooter>
					<span
						role="alert"
						style={ {
							color: 'var(--eo-color-danger)',
							fontSize: 'var(--eo-font-size-sm)',
						} }
					>
						{ "Couldn't create the task. Try again." }
					</span>
					<Button variant="primary" size="sm">
						Create task
					</Button>
				</PopoverFooter>
			</>
		),
	},
};
export const Empty: Story = {
	args: {
		open: true,
		title: '12 November',
		trigger: <Button>+3 more</Button>,
		children: <p style={ { margin: 0 } }>No other tasks this day.</p>,
	},
};

// Variants and sizes
export const Sm: Story = {
	args: {
		open: true,
		size: 'sm',
		title: 'Send it back to',
		trigger: <Button>Send it back to</Button>,
		children: (
			<>
				<Checkbox label="Writing" />
				<Checkbox label="Editing" defaultChecked />
			</>
		),
	},
};
export const Md: Story = { args: { open: true, size: 'md' } };
export const Lg: Story = {
	args: {
		open: true,
		size: 'lg',
		title: 'New task',
		trigger: <Button>New task</Button>,
		children: quickCreate,
	},
};
export const Peek: Story = {
	args: {
		...Hover.args,
	},
};
export const Modal: Story = {
	args: {
		open: true,
		modal: true,
		size: 'lg',
		title: 'New task',
		trigger: <Button>New task</Button>,
		children: quickCreate,
	},
};

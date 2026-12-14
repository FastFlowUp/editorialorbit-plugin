import type { Meta, StoryObj } from '@storybook/react';
import { IconMore } from '../../icons';
import { Badge } from '../../primitives/Badge';
import { Button } from '../../primitives/Button';
import { IconButton } from '../../primitives/IconButton';
import { SkeletonText } from '../../primitives/Skeleton';
import { StatusPill } from '../../primitives/StatusPill';
import { PageHeader } from './PageHeader';
import { forceFocus, forceHover, wikiPage } from '../../../.storybook/states';

const taskArgs = {
	variant: 'task' as const,
	title: 'Introducing Lumen 3.0',
	breadcrumb: [
		{ label: 'Q4 Product Launch', href: '#cpn-12', color: 'violet' },
		{ label: 'Launch week', href: '#cpn-15' },
	],
	editableTitle: {
		value: 'Introducing Lumen 3.0',
		label: 'Rename task',
		onSave: () => Promise.resolve(),
	},
	meta: (
		<>
			<StatusPill status="in-review" />
			<Badge variant="ref">TSK-123</Badge>
			<span>Saved</span>
		</>
	),
	actions: (
		<>
			<Button>Follow</Button>
			<IconButton icon={ IconMore } label="More" variant="bordered" />
		</>
	),
	primaryAction: <Button variant="primary">Submit for review</Button>,
};

const meta = {
	title: 'Components/PageHeader',
	component: PageHeader,
	parameters: wikiPage( 'page-header' ),
	args: {
		title: 'Campaigns',
		description: 'Group related tasks and track their progress.',
		actions: <Button>Export</Button>,
		primaryAction: <Button variant="primary">New campaign</Button>,
	},
	decorators: [
		( Story ) => (
			<div style={ { padding: 'var(--eo-space-6)' } }>
				<Story />
			</div>
		),
	],
} satisfies Meta< typeof PageHeader >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (page-header.md "States")
export const Default: Story = {};
/** The editable title shows an outline and a text cursor. */
export const Hover: Story = {
	args: taskArgs,
	parameters: forceHover( '.eo-page-header__title-button' ),
};
export const Focus: Story = {
	args: taskArgs,
	parameters: forceFocus( '.eo-page-header__title-button' ),
};
/** No edit rights: plain title and no primary button. */
export const Disabled: Story = {
	args: { ...taskArgs, editableTitle: undefined, primaryAction: undefined },
};
/** Only the task page waits for its title; the h1 reads "Loading task" meanwhile. */
export const Loading: Story = {
	args: {
		...taskArgs,
		editableTitle: undefined,
		title: <SkeletonText width={ 280 } label="Loading task" />,
		meta: undefined,
	},
};
/** A failed rename reverts the title and a Toast says so. */
export const Error: Story = {
	args: {
		...taskArgs,
		editableTitle: {
			...taskArgs.editableTitle,
			onSave: () =>
				Promise.reject(
					new globalThis.Error(
						"Couldn't rename the task. Try again."
					)
				),
		},
	},
};

// Variants
export const Task: Story = { args: taskArgs };
export const Settings: Story = {
	args: {
		variant: 'settings',
		title: 'Modules',
		description: 'Turn parts of EditorialOrbit on or off for this site.',
		actions: undefined,
		primaryAction: undefined,
	},
};
export const Sticky: Story = { args: { ...taskArgs, sticky: true } };

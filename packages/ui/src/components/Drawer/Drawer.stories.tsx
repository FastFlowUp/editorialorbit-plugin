import type { Meta, StoryObj } from '@storybook/react';
import { useState } from 'react';
import { Button } from '../../primitives/Button';
import { Input } from '../../primitives/Input';
import { SkeletonRows } from '../../primitives/Skeleton';
import { Toggle } from '../../primitives/Toggle';
import { Banner } from '../Banner';
import { FormField } from '../FormField';
import { SegmentedControl } from '../SegmentedControl';
import { Drawer } from './Drawer';
import type { DrawerProps } from './Drawer';
import { wikiPage } from '../../../.storybook/states';

const siteForm = (
	<div
		style={ {
			display: 'flex',
			flexDirection: 'column',
			gap: 'var(--eo-space-5)',
		} }
	>
		<FormField label="Site name">
			<Input width="full" defaultValue="Lumen blog" />
		</FormField>
		<FormField label="Category on this site">
			<Input width="full" defaultValue="Product news" />
		</FormField>
		<Toggle
			label="Send as draft"
			description="An editor publishes it there."
		/>
	</div>
);

const notifications = (
	<ul style={ { margin: 0, padding: 0, listStyle: 'none' } }>
		<li style={ { padding: 'var(--eo-space-3) 0' } }>
			Priya asked for changes on Lumen 3.0 launch FAQ
		</li>
		<li style={ { padding: 'var(--eo-space-3) 0' } }>
			Ana approved How Lumen cut onboarding
		</li>
	</ul>
);

const tabs = (
	<SegmentedControl
		label="Show"
		defaultValue="unread"
		options={ [
			{ value: 'unread', label: 'Unread' },
			{ value: 'all', label: 'All' },
		] }
	/>
);

const saveFooter = (
	<>
		<Button variant="tertiary">Cancel</Button>
		<Button variant="primary">Save settings</Button>
	</>
);

function WithTrigger( props: DrawerProps ) {
	const [ open, setOpen ] = useState( false );
	return (
		<>
			<Button onClick={ () => setOpen( true ) }>Check connection</Button>
			<Drawer { ...props } open={ open } onOpenChange={ setOpen } />
		</>
	);
}

const meta = {
	title: 'Components/Drawer',
	component: Drawer,
	parameters: { ...wikiPage( 'drawer' ), orbitLayout: 'fullscreen' },
	args: { open: true, title: 'blog.lumen.com settings' },
} satisfies Meta< typeof Drawer >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (drawer.md "States"; hover and disabled don't apply).
export const Default: Story = {
	args: { open: false, title: 'Check connection' },
	render: ( args ) => <WithTrigger { ...args } />,
};
const form = { footer: saveFooter, children: siteForm };
export const Focus: Story = { args: form };
export const Active: Story = {
	args: {
		title: 'Notifications',
		size: 'sm',
		toolbar: tabs,
		footer: <Button variant="link">Notification settings</Button>,
		children: notifications,
	},
};
export const Loading: Story = {
	args: {
		title: 'Check connection',
		children: <SkeletonRows rows={ 4 } />,
	},
};
export const Error: Story = {
	args: {
		title: 'Check connection',
		footer: <Button variant="primary">Check again</Button>,
		children: (
			<Banner
				kind="error"
				actions={ <Button size="sm">Try again</Button> }
			>
				{
					"Couldn't reach blog.lumen.com. Check the address and try again."
				}
			</Banner>
		),
	},
};
export const Empty: Story = {
	args: {
		title: 'Notifications',
		size: 'sm',
		toolbar: tabs,
		children: <p style={ { margin: 0 } }>No notifications yet.</p>,
	},
};

// Variants (drawer.md "Variants and sizes").
export const NonModal: Story = {
	args: {
		title: 'Filters',
		modal: false,
		children: (
			<FormField label="Status">
				<Input width="full" defaultValue="In review" />
			</FormField>
		),
	},
};
export const Notifications: Story = { args: Active.args };
export const Width: Story = { args: { ...form, size: 'lg' } };
export const SizeSm: Story = { args: { ...form, size: 'sm' } };
export const SizeMd: Story = { args: { ...form, size: 'md' } };
export const SizeLg: Story = { args: { ...form, size: 'lg' } };

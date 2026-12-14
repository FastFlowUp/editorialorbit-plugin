import type { Meta, StoryObj } from '@storybook/react';
import { IconCopy, IconMore, IconPlus } from '../../icons';
import { Button } from '../../primitives/Button';
import { IconButton } from '../../primitives/IconButton';
import { SkeletonText } from '../../primitives/Skeleton';
import {
	Menu,
	MenuButton,
	MenuGroup,
	MenuItem,
	MenuItemCheckbox,
	MenuItemRadio,
	MenuNote,
	MenuSeparator,
} from './Menu';
import { forceFocus, forceHover, wikiPage } from '../../../.storybook/states';
import { openWith } from '../../../.storybook/open';

const more = <IconButton icon={ IconMore } label="More" tooltip={ false } />;
const open = openWith( 'button', '.eo-menu' );

const meta = {
	title: 'Components/Menu',
	component: Menu,
	parameters: wikiPage( 'menu' ),
	args: {
		trigger: more,
		items: [
			{ label: 'Copy link', icon: IconCopy },
			{ label: 'Save as template' },
			{ label: 'History' },
			'separator',
			{ label: 'Delete task', tone: 'danger' },
		],
	},
	decorators: [
		( Story ) => (
			<div
				style={ {
					minHeight: 'calc(var(--eo-space-16) * 5)',
					padding: 'var(--eo-space-4)',
				} }
			>
				<Story />
			</div>
		),
	],
} satisfies Meta< typeof Menu >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (menu.md "States")
/** Closed: the trigger shows ⋯. */
export const Default: Story = {};
export const Hover: Story = {
	play: open,
	parameters: forceHover( '.eo-menu__item:nth-child(2)' ),
};
/** Opened with the keyboard: the first item is active. */
export const Focus: Story = {
	play: open,
	parameters: forceFocus( '.eo-icon-button' ),
};
/** Open: the trigger has `aria-expanded` and the accent tint. */
export const Active: Story = { play: open };
export const Disabled: Story = {
	args: {
		items: [
			{ label: 'Copy link', icon: IconCopy },
			{ label: 'Unpublish', disabled: true },
		],
	},
	play: open,
};
/** Items that need data show three skeleton rows. */
export const Loading: Story = {
	args: {
		trigger: <MenuButton>Views</MenuButton>,
		items: undefined,
		children: [ 1, 2, 3 ].map( ( row ) => (
			<MenuItem key={ row } disabled aria-label="Loading…">
				<SkeletonText width={ 120 + row * 20 } />
			</MenuItem>
		) ),
	},
	play: open,
};
/** An async item keeps the menu open with a Spinner; a failure closes it and toasts. */
export const Error: Story = {
	args: {
		items: [
			{
				label: 'Duplicate',
				onSelect: () =>
					Promise.reject(
						new globalThis.Error(
							"Couldn't duplicate the task. Try again."
						)
					),
			},
		],
	},
	play: open,
};
export const Empty: Story = {
	args: {
		trigger: <MenuButton>Views</MenuButton>,
		items: undefined,
		children: (
			<>
				<MenuNote>No saved views yet.</MenuNote>
				<MenuItem>Save current view</MenuItem>
			</>
		),
	},
	play: open,
};

// Variants (menu.md "Variants and sizes")
export const NewMenu: Story = {
	args: {
		trigger: (
			<Button variant="primary" icon={ IconPlus }>
				New
			</Button>
		),
		width: 248,
		items: undefined,
		children: (
			<>
				<MenuItem shortcut={ [ 'N' ] }>Task</MenuItem>
				<MenuItem cloud>Managed AI</MenuItem>
				<MenuSeparator />
				<MenuGroup label="Create from">
					<MenuItem description="Uses a saved task or campaign">
						Start from template…
					</MenuItem>
				</MenuGroup>
			</>
		),
	},
	play: open,
};
export const CheckboxItems: Story = {
	args: {
		trigger: <MenuButton>Columns</MenuButton>,
		items: undefined,
		children: (
			<>
				<MenuItemCheckbox name="columns" value="status" defaultChecked>
					Status
				</MenuItemCheckbox>
				<MenuItemCheckbox name="columns" value="due">
					Due date
				</MenuItemCheckbox>
			</>
		),
	},
	play: open,
};
export const RadioItems: Story = {
	args: {
		trigger: <MenuButton>Show: Mine</MenuButton>,
		items: undefined,
		children: (
			<>
				<MenuItemRadio name="show" value="mine" defaultChecked>
					Mine
				</MenuItemRadio>
				<MenuItemRadio name="show" value="team">
					My team
				</MenuItemRadio>
				<MenuItemRadio name="show" value="following">
					Following
				</MenuItemRadio>
			</>
		),
	},
	play: open,
};
export const Submenu: Story = {
	args: {
		items: [
			{
				label: 'Move to…',
				items: [
					{ label: 'Status' },
					{ label: 'Date' },
					{ label: 'Campaign' },
				],
			},
			{ label: 'History' },
		],
	},
	play: open,
};
export const Destructive: Story = {
	args: {
		items: [
			{ label: 'Copy link' },
			'separator',
			{ label: 'Delete task', tone: 'danger' },
		],
	},
	play: open,
};
export const FooterNote: Story = {
	args: {
		trigger: <MenuButton>New</MenuButton>,
		items: undefined,
		children: (
			<>
				<MenuItem>Task</MenuItem>
				<MenuItem disabled>Start from template…</MenuItem>
				<MenuNote>Templates are coming soon.</MenuNote>
			</>
		),
	},
	play: open,
};

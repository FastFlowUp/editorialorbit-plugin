import type { Meta, StoryObj } from '@storybook/react';
import { CommandPalette } from './CommandPalette';
import type { CommandResultGroup } from './CommandPalette';
import { forceHover, wikiPage } from '../../../.storybook/states';
import { waitForSurface } from '../../../.storybook/open';

const groups: CommandResultGroup[] = [
	{
		id: 'tasks',
		label: 'Tasks',
		results: [
			{
				id: 't1',
				title: 'Introducing Lumen 3.0',
				status: 'In review',
				ref: 'TSK-123',
			},
			{
				id: 't2',
				title: 'Lumen 3.0 launch FAQ',
				status: 'Draft',
				ref: 'TSK-131',
			},
		],
	},
	{
		id: 'campaigns',
		label: 'Campaigns',
		results: [ { id: 'c1', title: 'Q4 Product Launch', ref: 'CPN-12' } ],
	},
];

const found = () => Promise.resolve( groups );

/** Types `query` into the search box the way React sees typing. */
const typeQuery = ( query: string ) => async () => {
	await waitForSurface( '.eo-command-palette' );
	const input = document.querySelector< HTMLInputElement >(
		'.eo-command-palette__input'
	);
	if ( ! input ) {
		return;
	}
	const setter = Object.getOwnPropertyDescriptor(
		HTMLInputElement.prototype,
		'value'
	)?.set;
	setter?.call( input, query );
	input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
	// Debounce (150ms) plus a frame.
	await new Promise( ( resolve ) => setTimeout( resolve, 400 ) );
};

const meta = {
	title: 'Components/CommandPalette',
	component: CommandPalette,
	parameters: { ...wikiPage( 'command-palette' ), orbitLayout: 'padded' },
	args: {
		open: true,
		search: found,
		recent: [
			{
				id: 't1',
				title: 'Introducing Lumen 3.0',
				status: 'In review',
				ref: 'TSK-123',
			},
			{ id: 'c1', title: 'Q4 Product Launch', ref: 'CPN-12' },
		],
		actions: [
			{ id: 'new', label: 'New task', shortcut: [ 'N' ], run: () => {} },
			{ id: 'plan', label: 'Open the Plan calendar', run: () => {} },
		],
	},
	decorators: [
		( Story ) => (
			<div style={ { minHeight: 'calc(var(--eo-space-16) * 8)' } }>
				<Story />
			</div>
		),
	],
} satisfies Meta< typeof CommandPalette >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (command-palette.md "States")
/** Empty query: Recently viewed and Actions. */
export const Default: Story = {
	play: () => waitForSurface( '.eo-command-palette' ),
};
export const Hover: Story = {
	play: typeQuery( 'lumen' ),
	parameters: forceHover( '.eo-command-palette__option:nth-of-type(2)' ),
};
/** Focus stays in the input; the active option is tinted. */
export const Focus: Story = { play: typeQuery( 'lumen' ) };
export const Active: Story = { play: typeQuery( 'lumen' ) };
/** Actions the user can't run are not listed: only one action here. */
export const Disabled: Story = {
	args: {
		actions: [
			{ id: 'plan', label: 'Open the Plan calendar', run: () => {} },
		],
	},
	play: () => waitForSurface( '.eo-command-palette' ),
};
/** The Spinner shows after 300ms while the previous results stay. */
export const Loading: Story = {
	args: { search: () => new Promise( () => {} ) },
	play: typeQuery( 'lumen' ),
};
export const Error: Story = {
	args: { search: () => Promise.reject( new globalThis.Error( 'offline' ) ) },
	play: typeQuery( 'lumen' ),
};
export const Empty: Story = {
	args: { search: () => Promise.resolve( [] ) },
	play: typeQuery( 'launch faq' ),
};

// Variants
export const ScopeTasks: Story = {
	args: { scope: 'tasks' },
	play: typeQuery( 'lumen' ),
};

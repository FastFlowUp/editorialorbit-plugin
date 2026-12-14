import { useState } from 'react';
import type { Meta, StoryObj } from '@storybook/react';
import { StatusPill } from '../../primitives/StatusPill';
import { Button } from '../../primitives/Button';
import { EmptyState } from '../EmptyState';
import { TreeList } from './TreeList';
import type { TreeListProps, TreeNode } from './TreeList';
import {
	forceActive,
	forceFocus,
	forceHover,
	wikiPage,
} from '../../../.storybook/states';

const campaigns: TreeNode[] = [
	{
		id: 'q4',
		label: 'Q4 Product launch',
		count: 2,
		trailing: <StatusPill status="on-track" variant="health" />,
		children: [
			{
				id: 'emea',
				label: 'EMEA launch',
				count: 1,
				children: [ { id: 'de', label: 'Germany' } ],
			},
			{ id: 'week', label: 'Launch week' },
		],
	},
	{
		id: 'partner',
		label: 'Partner program',
		count: 2,
		children: [
			{ id: 'p1', label: 'Reseller kit' },
			{ id: 'p2', label: 'Partner webinars' },
		],
	},
	{ id: 'evergreen', label: 'Evergreen guides' },
];

const meta = {
	title: 'Components/TreeList',
	component: TreeList,
	parameters: wikiPage( 'tree-list' ),
	args: {
		label: 'Campaigns',
		items: campaigns,
		defaultExpanded: [ 'q4' ],
		current: 'week',
		style: { maxWidth: 420 },
	},
} satisfies Meta< typeof TreeList >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (tree-list.md "States").
export const Default: Story = {};
export const Hover: Story = {
	parameters: forceHover( '.eo-tree__item:first-child > .eo-tree__row' ),
};
export const Focus: Story = {
	parameters: forceFocus( '.eo-tree > .eo-tree__item:first-child' ),
};
export const Active: Story = {
	args: { selectionMode: 'single', selected: [ 'partner' ] },
	parameters: forceActive( '.eo-tree__row[data-selected]' ),
};
export const Disabled: Story = {
	args: {
		items: [
			...campaigns.slice( 0, 2 ),
			{ id: 'private', label: 'Board update (private)', disabled: true },
		],
	},
};
export const Loading: Story = {
	args: {
		items: [
			{ id: 'lazy', label: 'Q1 Planning', hasChildren: true, count: 4 },
			...campaigns.slice( 1 ),
		],
		defaultExpanded: [ 'lazy' ],
		loadChildren: () => new Promise< TreeNode[] >( () => {} ),
	},
};
export const Error: Story = {
	args: {
		items: [
			{ id: 'lazy', label: 'Q1 Planning', hasChildren: true, count: 4 },
			...campaigns.slice( 1 ),
		],
		loadChildren: () => Promise.reject( new globalThis.Error( 'offline' ) ),
	},
	play: async ( { canvasElement } ) => {
		const first =
			canvasElement.querySelector< HTMLElement >( '.eo-tree__chevron' );
		first?.click();
	},
};
export const Empty: Story = {
	render: () => (
		<EmptyState
			message="No campaigns yet."
			action={ <Button>New campaign</Button> }
		/>
	),
};

// Variants
export const Navigation: Story = {
	args: {
		items: campaigns.map( ( node ) => ( {
			...node,
			href: `#campaign-${ node.id }`,
		} ) ),
	},
};
export const Selectable: Story = {
	args: { selectionMode: 'multiple', defaultExpanded: [ 'q4', 'partner' ] },
};
function ReorderableTree( args: TreeListProps ) {
	const [ items, setItems ] = useState( campaigns );
	return (
		<TreeList
			{ ...args }
			items={ items }
			onMove={ ( id, { parentId, index } ) => {
				if ( parentId !== null ) {
					return;
				}
				const moved = items.find( ( item ) => item.id === id );
				const rest = items.filter( ( item ) => item.id !== id );
				if ( moved ) {
					rest.splice( index, 0, moved );
					setItems( rest );
				}
			} }
		/>
	);
}

export const Reorderable: Story = { render: ReorderableTree };
export const MaxDepth: Story = {
	args: { maxDepth: 2, defaultExpanded: [ 'q4', 'emea' ] },
};

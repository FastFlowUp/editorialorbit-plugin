import { useEffect, useState } from 'react';
import type { Meta, StoryObj } from '@storybook/react';
import { Button, IconPlus, StatusPill, useToast } from '@editorialorbit/ui';
import { Board } from './Board';
import type { BoardCardData, BoardColumnData, BoardProps } from './Board';
import { BoardCard } from './BoardCard';
import { forceFocus, forceHover, wikiPage } from '../../../.storybook/states';

const status = ( slug: string ): BoardColumnData[ 'title' ] => (
	<StatusPill status={ slug } />
);

const COLUMNS: BoardColumnData[] = [
	{
		id: 'draft',
		title: status( 'draft' ),
		label: 'Draft',
		footer: (
			<Button variant="tertiary" size="sm" icon={ IconPlus }>
				Add task
			</Button>
		),
	},
	{
		id: 'needs-changes',
		title: status( 'needs-changes' ),
		label: 'Needs changes',
	},
	{ id: 'in-review', title: status( 'in-review' ), label: 'In review' },
	{
		id: 'approved',
		title: status( 'approved' ),
		label: 'Approved',
		accepts: () => false,
		hint: 'Needs approval first',
	},
	{ id: 'scheduled', title: status( 'scheduled' ), label: 'Scheduled' },
];

const CARDS: Record< string, BoardCardData[] > = {
	draft: [
		{
			id: '1',
			title: 'Customer story: Northwind Traders',
			campaign: { name: 'Q4 Product launch', color: 'violet' },
			hint: 'Brief · Dan Okafor',
			assignee: { id: 4, name: 'Dan Okafor' },
			due: '2026-11-18',
		},
		{
			id: '2',
			title: 'Webinar recap',
			hint: 'Write · Sam Lee',
			assignee: { id: 2, name: 'Sam Lee' },
			due: '2026-11-06',
			overdue: true,
		},
	],
	'needs-changes': [
		{
			id: '3',
			title: 'Lumen 3.0 launch FAQ',
			campaign: { name: 'Launch week', color: 'green' },
			hint: 'Write · Aisha Khan',
			assignee: { id: 5, name: 'Aisha Khan' },
			due: '2026-11-11',
		},
	],
	'in-review': [
		{
			id: '4',
			title: 'Introducing Lumen 3.0',
			reference: 'TSK-121',
			campaign: { name: 'Launch week', color: 'green' },
			hint: 'Approval · Priya Shah',
			assignee: { id: 1, name: 'Priya Shah' },
			due: '2026-11-10',
		},
	],
	approved: [],
	scheduled: [
		{
			id: '5',
			title: 'Release notes 3.0',
			campaign: { name: 'Launch week', color: 'green' },
			hint: 'Scheduled · Dana Ortiz',
			assignee: { id: 6, name: 'Dana Ortiz' },
			due: '2026-11-12',
		},
	],
};

const resolveLater = () =>
	new Promise< void >( ( resolve ) => setTimeout( resolve, 400 ) );

const meta = {
	title: 'Views/Board',
	component: Board,
	parameters: wikiPage( 'board' ),
	args: {
		label: 'Tasks by status',
		columns: COLUMNS,
		cards: CARDS,
		onMove: resolveLater,
		moveMenu: () => [ { label: 'Change due date…', onSelect: () => {} } ],
	},
} satisfies Meta< typeof Board >;

export default meta;
type Story = StoryObj< typeof meta >;

const wait = ( ms: number ) =>
	new Promise( ( resolve ) => setTimeout( resolve, ms ) );

const press = ( target: EventTarget, key: string, code = key ) =>
	target.dispatchEvent(
		new KeyboardEvent( 'keydown', { key, code, bubbles: true } )
	);

/** Shows the toast a refused move leaves behind. */
const ErrorToast = () => {
	const toast = useToast();
	useEffect( () => {
		toast.show( {
			variant: 'error',
			message: 'Needs approval before publishing',
		} );
	}, [ toast ] );
	return null;
};

/** Columns the screen folds and unfolds. */
const Foldable = ( args: BoardProps ) => {
	const [ folded, setFolded ] = useState< string[] >( [ 'scheduled' ] );
	return (
		<Board
			{ ...args }
			columns={ args.columns.map( ( column ) => ( {
				...column,
				collapsed: folded.includes( column.id ),
				menu: [
					{
						label: 'Fold column',
						onSelect: () => setFolded( [ ...folded, column.id ] ),
					},
				],
			} ) ) }
			onCollapsedChange={ ( id, collapsed ) =>
				setFolded(
					collapsed
						? [ ...folded, id ]
						: folded.filter( ( other ) => other !== id )
				)
			}
		/>
	);
};

// States (board.md "States").
export const Default: Story = {};

export const Hover: Story = {
	parameters: forceHover( '[data-board-card="4"]' ),
};

export const Focus: Story = {
	parameters: forceFocus( '[data-board-card="1"]' ),
};

/** A card picked up with the keyboard (`Space`) and moved one column (`→`). */
export const Active: Story = {
	play: async ( { canvasElement } ) => {
		const card = canvasElement.querySelector< HTMLElement >(
			'[data-board-card="3"]'
		);
		if ( ! card ) {
			return;
		}
		card.focus();
		press( card, ' ', 'Space' );
		await wait( 50 );
		press( card.ownerDocument, 'ArrowRight' );
		await wait( 50 );
	},
};

/** Approved refuses drops; a card people can't move has no ⋯. */
export const Disabled: Story = {
	args: {
		cards: {
			...CARDS,
			'in-review': CARDS[ 'in-review' ].map( ( card ) => ( {
				...card,
				movable: false,
			} ) ),
		},
	},
};

export const Loading: Story = { args: { busy: true } };

/** A refused move: the card is back in its column and the toast says why. */
export const Error: Story = {
	render: ( args ) => (
		<>
			<Board { ...args } />
			<ErrorToast />
		</>
	),
};

export const Empty: Story = {
	args: {
		cards: Object.fromEntries(
			COLUMNS.map( ( column ) => [ column.id, [] ] )
		),
	},
};

// Variants (board.md "Variants and sizes").
/** `columns="status"`: the six status words (here five; Published folded below). */
export const ColumnsStatus: Story = {};

/** `columns="custom"`: any grouping the screen passes, here the current step. */
export const ColumnsCustom: Story = {
	args: {
		columns: [
			{ id: 'write', title: 'Write', label: 'Write' },
			{ id: 'review', title: 'Review', label: 'Review' },
			{ id: 'publish', title: 'Publish', label: 'Publish' },
		],
		cards: {
			write: [ ...CARDS.draft, ...CARDS[ 'needs-changes' ] ],
			review: CARDS[ 'in-review' ],
			publish: CARDS.scheduled,
		},
	},
};

/** Card `compact`: title, status dot and due only. */
export const Compact: Story = {
	args: {
		renderCard: ( card ) => (
			<BoardCard
				title={ card.title }
				due={ card.due }
				overdue={ card.overdue }
				status={ card.id === '3' ? 'needs-changes' : 'draft' }
				compact
			/>
		),
	},
};

/** Column `collapsed`: a 48px strip; activate it to expand. */
export const Collapsed: Story = { render: Foldable };

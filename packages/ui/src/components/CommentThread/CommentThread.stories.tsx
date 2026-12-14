import type { Meta, StoryObj } from '@storybook/react';
import { CommentThread } from './CommentThread';
import type { CommentData } from './CommentThread';
import { forceFocus, forceHover, wikiPage } from '../../../.storybook/states';

// The visual tests freeze the clock at 9 Nov 2026 09:00 UTC (ds.md).
const priya = {
	id: 42,
	name: 'Priya Raman',
	avatar: '',
};
const daniel = { id: 12, name: 'Daniel Okafor', avatar: '' };

const root: CommentData = {
	id: 101,
	parent_id: null,
	author: priya,
	body: 'Can we source the 40%? @[user:12]',
	body_html:
		'<p>Can we source the 40%? <span class="eo-mention" data-user-id="12">@Daniel Okafor</span></p>',
	kind: 'comment',
	mentions: [ 12 ],
	created_at: '2026-11-09T07:00:00Z',
	edited_at: null,
	deleted: false,
	can: { edit: false, delete: false },
	replies: [
		{
			id: 102,
			parent_id: 101,
			author: daniel,
			body: 'Added the link to the case study.',
			body_html: '<p>Added the link to the case study.</p>',
			kind: 'comment',
			mentions: [],
			created_at: '2026-11-09T08:00:00Z',
			edited_at: null,
			deleted: false,
			can: { edit: true, delete: true },
		},
	],
};

const second: CommentData = {
	id: 103,
	parent_id: null,
	author: { label: 'Imported user: Sam Lee' },
	body: 'Headline options are in the brief.',
	body_html: '<p>Headline options are in the brief.</p>',
	created_at: '2026-11-08T15:30:00Z',
	can: { edit: false, delete: false },
	replies: [],
};

const people = [
	{ value: '42', label: 'Priya Raman', avatarId: 42 },
	{ value: '12', label: 'Daniel Okafor', avatarId: 12 },
	{ value: '7', label: 'Maya Chen', avatarId: 7 },
];

const meta = {
	title: 'Components/CommentThread',
	component: CommentThread,
	parameters: wikiPage( 'comment-thread' ),
	args: {
		comments: [ root ],
		quote: 'cut onboarding time by 40%',
		onSubmit: () => Promise.resolve(),
		onEdit: () => Promise.resolve(),
		onDelete: () => {},
		onCopyLink: () => {},
		onResolve: () => {},
		mentionSource: ( query: string ) =>
			Promise.resolve(
				people.filter( ( person ) =>
					person.label.toLowerCase().includes( query.toLowerCase() )
				)
			),
		style: { maxWidth: 420 },
	},
} satisfies Meta< typeof CommentThread >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (comment-thread.md "States").
export const Default: Story = {};
export const Hover: Story = {
	parameters: forceHover( '.eo-comment' ),
};
export const Focus: Story = {
	args: { active: true },
	parameters: forceFocus( '.eo-comment-composer__input' ),
};
export const Active: Story = {
	play: async ( { canvasElement } ) => {
		const input = canvasElement.querySelector< HTMLTextAreaElement >(
			'.eo-comment-composer__input'
		);
		if ( input ) {
			// Typing through React's value setter so the Send button enables.
			const setter = Object.getOwnPropertyDescriptor(
				HTMLTextAreaElement.prototype,
				'value'
			)?.set;
			setter?.call( input, 'Thanks, that works.' );
			input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			input.focus();
		}
	},
};
export const Disabled: Story = { args: { readOnly: true } };
export const Loading: Story = { args: { busy: true } };
export const Error: Story = {
	args: {
		variant: 'feed',
		quote: undefined,
		comments: [ second ],
		onSubmit: () => Promise.reject( new globalThis.Error( 'offline' ) ),
	},
	play: async ( context ) => {
		await Active.play?.( context as never );
		context.canvasElement
			.querySelector< HTMLFormElement >( '.eo-comment-composer' )
			?.requestSubmit();
		await new Promise( ( done ) => setTimeout( done, 50 ) );
	},
};
export const Empty: Story = {
	args: { variant: 'feed', comments: [], quote: undefined },
};

// Variants
export const Thread: Story = { args: { variant: 'thread', active: true } };
export const Feed: Story = {
	args: {
		variant: 'feed',
		quote: undefined,
		comments: [
			second,
			{
				...root,
				replies: [
					...( root.replies ?? [] ),
					{
						id: 104,
						parent_id: 101,
						author: { id: 9, name: 'Content agent' },
						body: 'Found the source: Lumen customer survey, Oct 2026.',
						body_html:
							'<p>Found the source: Lumen customer survey, Oct 2026.</p>',
						created_at: '2026-11-09T08:30:00Z',
						by_agent: true,
						can: { edit: false, delete: false },
					},
				],
			},
			{
				id: 105,
				parent_id: null,
				author: null,
				body: '',
				body_html: '',
				created_at: '2026-11-09T08:40:00Z',
				deleted: true,
				replies: [
					{
						id: 106,
						parent_id: 105,
						author: daniel,
						body: 'Done.',
						body_html: '<p>Done.</p>',
						created_at: '2026-11-09T08:50:00Z',
						edited_at: '2026-11-09T08:52:00Z',
						can: { edit: true, delete: true },
					},
				],
			},
		],
	},
};
export const InlineRequest: Story = {
	args: {
		variant: 'inline-request',
		comments: [],
		quote: undefined,
		submitLabel: 'Ask for changes',
	},
};
export const Resolved: Story = {
	args: {
		variant: 'resolved',
		resolvedBy: 'Daniel Okafor',
		onReopen: () => {},
	},
};

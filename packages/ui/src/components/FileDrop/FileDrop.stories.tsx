import type { Meta, StoryObj } from '@storybook/react';
import { FileDrop } from './FileDrop';
import { forceFocus, forceHover, wikiPage } from '../../../.storybook/states';

const MB = 1024 * 1024;

/** Drags a file over the zone, as the browser does while files hover it. */
const dragOver =
	( selector: string ) =>
	async ( { canvasElement }: { canvasElement: HTMLElement } ) => {
		const target = canvasElement.querySelector( selector );
		const data = new DataTransfer();
		data.items.add(
			new File( [ 'x' ], 'brief.pdf', { type: 'application/pdf' } )
		);
		target?.dispatchEvent(
			new DragEvent( 'dragenter', { bubbles: true, dataTransfer: data } )
		);
		await new Promise( ( resolve ) => setTimeout( resolve, 50 ) );
	};

const meta = {
	title: 'Components/FileDrop',
	component: FileDrop,
	parameters: wikiPage( 'file-drop' ),
	args: {
		accept: [ 'application/pdf', '.docx' ],
		maxSize: 10 * MB,
	},
	decorators: [
		( Story ) => (
			<div
				style={ {
					maxWidth: 'calc(var(--eo-space-16) * 7)',
					padding: 'var(--eo-space-4)',
				} }
			>
				<Story />
			</div>
		),
	],
} satisfies Meta< typeof FileDrop >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (file-drop.md "States")
export const Default: Story = {};
export const Hover: Story = { parameters: forceHover( '.eo-file-drop__zone' ) };
export const Focus: Story = { parameters: forceFocus( '.eo-button' ) };
/** Files dragged over the zone. */
export const Active: Story = { play: dragOver( '.eo-file-drop__zone' ) };
export const Disabled: Story = {
	args: {
		disabled: true,
		rules: "You can't add files to a published task.",
	},
};
export const Loading: Story = {
	args: {
		items: [
			{ id: '1', name: 'brief-q4.pdf', size: 2.1 * MB, progress: 64 },
			{ id: '2', name: 'launch-plan.docx', size: 0.4 * MB },
		],
		onRemove: () => {},
	},
};
export const Error: Story = {
	args: {
		items: [
			{
				id: '1',
				name: 'brief-q4.pdf',
				size: 2.1 * MB,
				error: "Couldn't upload. Try again.",
			},
		],
		onRemove: () => {},
		onRetry: () => {},
	},
};
/** The zone itself is the empty state. */
export const Empty: Story = {};

// Variants
export const Zone: Story = {};
export const Button: Story = {
	args: {
		variant: 'button',
		items: [ { id: '2', name: 'launch-plan.docx', size: 0.4 * MB } ],
		onRemove: () => {},
	},
};
export const PageOverlay: Story = {
	args: {
		variant: 'page-overlay',
		children: (
			<p
				style={ {
					margin: 0,
					minHeight: 'calc(var(--eo-space-16) * 2)',
				} }
			>
				Files on this task
			</p>
		),
	},
	play: dragOver( '.eo-file-drop--page-overlay' ),
};

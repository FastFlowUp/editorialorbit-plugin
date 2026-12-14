import type { Meta, StoryObj } from '@storybook/react';
import { useToast } from '../../provider/feedback';
import { Button } from '../../primitives/Button';
import { Toast } from './Toast';
import {
	forceActive,
	forceFocus,
	forceHover,
	wikiPage,
} from '../../../.storybook/states';

const undo = { label: 'Undo', onAction: () => {} };

const meta = {
	title: 'Components/Toast',
	component: Toast,
	parameters: wikiPage( 'toast' ),
	args: { message: 'Saved' },
} satisfies Meta< typeof Toast >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (toast.md "States"; disabled and empty don't apply). Stories render the toast
// in place; screens raise toasts with useToast() and the root's ToastRegion shows them.
export const Default: Story = {};
export const Hover: Story = {
	args: { variant: 'undo', message: '3 tasks moved', action: undo },
	parameters: forceHover( '.eo-toast__action' ),
};
export const Focus: Story = {
	args: { variant: 'undo', message: '3 tasks moved', action: undo },
	parameters: forceFocus( '.eo-toast__action' ),
};
export const Active: Story = {
	args: { variant: 'undo', message: '3 tasks moved', action: undo },
	parameters: forceActive( '.eo-toast__action' ),
};
export const Loading: Story = {
	args: {
		variant: 'undo',
		message: 'Approved',
		action: {
			label: 'Undo',
			onAction: () => new Promise< void >( () => {} ),
		},
	},
	play: async ( { canvasElement } ) => {
		canvasElement
			.querySelector< HTMLButtonElement >( '.eo-toast__action' )
			?.click();
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
	},
};
export const Error: Story = {
	args: {
		variant: 'error',
		message: "Couldn't approve “Lumen 3.0 launch FAQ”. Try again.",
		action: { label: 'Try again', onAction: () => {} },
	},
};

// Variants
export const Neutral: Story = { args: { message: 'Task created' } };
export const Success: Story = {
	args: { variant: 'success', message: 'Published' },
};
export const Undo: Story = {
	args: { variant: 'undo', message: '3 tasks moved', action: undo },
};

/** `useToast()` with the root's ToastRegion: one toast at a time, bottom centre. */
function Raise() {
	const toast = useToast();
	return (
		<div style={ { display: 'flex', gap: 'var(--eo-space-2)' } }>
			<Button onClick={ () => toast.show( { message: 'Saved' } ) }>
				Save
			</Button>
			<Button
				onClick={ () =>
					toast.show( { message: '3 tasks moved', onUndo: () => {} } )
				}
			>
				Move 3 tasks
			</Button>
			<Button
				onClick={ () =>
					toast.show( {
						variant: 'error',
						message: "Couldn't save your changes.",
					} )
				}
			>
				Fail
			</Button>
		</div>
	);
}
export const Queue: Story = { render: () => <Raise /> };

import type { Meta, StoryObj } from '@storybook/react';
import { useState } from 'react';
import { useConfirm } from '../../provider/feedback';
import { Button } from '../../primitives/Button';
import { Input } from '../../primitives/Input';
import { FormField } from '../FormField';
import { Dialog } from './Dialog';
import type { DialogProps } from './Dialog';
import { ConfirmDialog as ConfirmDialogComponent } from './ConfirmDialog';
import { wikiPage } from '../../../.storybook/states';

const unpublish = {
	title: 'Unpublish from blog.lumen.com?',
	description:
		'The post comes down from blog.lumen.com. It stays on lumen.com and in EditorialOrbit.',
	primaryAction: {
		label: 'Unpublish',
		tone: 'danger' as const,
		onAction: () => {},
	},
	footerStart: <a href="#help">Learn more</a>,
};

const templateForm = (
	<FormField label="Template name" help="Shown in “+ New” for everyone.">
		<Input width="full" defaultValue="Product launch" />
	</FormField>
);

/** The closed state: the control that opens it. */
function WithTrigger( props: DialogProps ) {
	const [ open, setOpen ] = useState( false );
	return (
		<>
			<Button
				variant="danger-secondary"
				onClick={ () => setOpen( true ) }
			>
				Unpublish
			</Button>
			<Dialog { ...props } open={ open } onOpenChange={ setOpen } />
		</>
	);
}

const meta = {
	title: 'Components/Dialog',
	component: Dialog,
	parameters: wikiPage( 'dialog' ),
	args: { open: true, title: unpublish.title },
} satisfies Meta< typeof Dialog >;

export default meta;
type Story = StoryObj< typeof meta >;

// States (dialog.md "States"; hover, disabled and empty don't apply to the surface).
export const Default: Story = {
	args: { ...unpublish, open: false },
	render: ( args ) => <WithTrigger { ...args } />,
};
export const Focus: Story = {
	args: {
		title: 'Save as template',
		primaryAction: { label: 'Save template', onAction: () => {} },
		children: templateForm,
	},
};
export const Active: Story = { args: unpublish };
export const Loading: Story = {
	args: {
		...unpublish,
		primaryAction: {
			label: 'Unpublish',
			tone: 'danger',
			onAction: () => new Promise< void >( () => {} ),
		},
	},
	play: async () => {
		document
			.querySelector< HTMLButtonElement >( '.eo-dialog__primary button' )
			?.click();
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
	},
};
export const Error: Story = {
	args: {
		...unpublish,
		primaryAction: {
			label: 'Unpublish',
			tone: 'danger',
			onAction: () =>
				Promise.reject(
					new globalThis.Error(
						"Couldn't unpublish. blog.lumen.com didn't answer. Try again."
					)
				),
		},
	},
	play: async () => {
		document
			.querySelector< HTMLButtonElement >( '.eo-dialog__primary button' )
			?.click();
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
	},
};

// Variants (dialog.md "Variants and sizes").
export const VariantConfirmDialog: Story = {
	name: 'ConfirmDialog',
	args: {
		title: 'Pause publishing for all sites?',
		description: 'Nothing is published until you turn publishing back on.',
		primaryAction: {
			label: 'Pause publishing',
			tone: 'danger',
			onAction: () => {},
		},
	},
};
export const Reason: Story = {
	args: { title: 'Publish without approval?' },
	render: ( args ) => (
		<ConfirmDialogComponent
			{ ...args }
			description="The approval check is skipped for this task only."
			reason={ {
				label: 'Why are you publishing without approval?',
				help: 'Saved in the activity log.',
			} }
			primaryAction={ { label: 'Publish now', onAction: () => {} } }
		/>
	),
};
export const FormDialog: Story = { args: Focus.args };
export const Info: Story = {
	args: {
		title: 'Keyboard shortcuts',
		children: (
			<p style={ { margin: 0 } }>N new task · / search · ? this list</p>
		),
	},
};
export const VariantSize: Story = {
	name: 'Size',
	args: {
		size: 'lg',
		title: 'Switch to the “Review” steps?',
		description: 'Open steps move to the new list; done steps stay done.',
		primaryAction: { label: 'Switch steps', onAction: () => {} },
	},
};
export const SizeSm: Story = {
	args: {
		size: 'sm',
		title: 'Stop following this task?',
		primaryAction: { label: 'Unfollow', onAction: () => {} },
	},
};
export const SizeMd: Story = { args: { ...unpublish, size: 'md' } };
export const SizeLg: Story = { args: { ...unpublish, size: 'lg' } };

/** `useConfirm()`: promise-style confirm for code that used `confirm()`. */
function UseConfirmDemo() {
	const confirm = useConfirm();
	const [ answer, setAnswer ] = useState( '' );
	return (
		<>
			<Button
				onClick={ async () => {
					const ok = await confirm( {
						title: 'Disconnect blog.lumen.com?',
						description: 'Published posts stay on the site.',
						confirmLabel: 'Disconnect',
						tone: 'danger',
					} );
					setAnswer( ok ? 'Disconnected' : 'Kept' );
				} }
			>
				Disconnect
			</Button>
			<output style={ { marginInlineStart: 'var(--eo-space-3)' } }>
				{ answer }
			</output>
		</>
	);
}
export const UseConfirm: Story = {
	args: { open: false },
	render: () => <UseConfirmDemo />,
};

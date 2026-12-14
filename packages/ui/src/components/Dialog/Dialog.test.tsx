/**
 * Dialog, ConfirmDialog, the reason dialog and useConfirm() (components/dialog.md).
 *
 * @covers TC-DS-005 Focus moves in, Tab stays inside, the page is inert, Esc closes and focus
 *                   returns to the opener (initial focus per dialog.md: first field, else
 *                   Cancel for destructive confirms; see the report's open questions)
 */
import { act, fireEvent, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { renderOrbit, flush } from '../../../tests/utils/render';
import { useConfirm } from '../../provider/feedback';
import { Button } from '../../primitives/Button';
import { Input } from '../../primitives/Input';
import { FormField } from '../FormField';
import { Dialog } from './Dialog';
import type { DialogProps } from './Dialog';
import { ConfirmDialog } from './ConfirmDialog';

function Opener( {
	label = 'Delete campaign',
	children,
	...props
}: Partial< DialogProps > & { label?: string; children?: ReactNode } ) {
	const [ open, setOpen ] = useState( false );
	return (
		<>
			<Button onClick={ () => setOpen( true ) }>{ label }</Button>
			<Button>Page link</Button>
			<Dialog
				title="Delete campaign “Q4 Product Launch”?"
				description="Its tasks stay in EditorialOrbit."
				{ ...props }
				open={ open }
				onOpenChange={ setOpen }
			>
				{ children }
			</Dialog>
		</>
	);
}

describe( 'Dialog', () => {
	it( 'traps focus, makes the page inert, and returns focus on Esc (TC-DS-005)', async () => {
		const user = userEvent.setup();
		renderOrbit(
			<Opener
				primaryAction={ {
					label: 'Delete campaign',
					tone: 'danger',
					onAction: jest.fn(),
				} }
			/>
		);
		const opener = screen.getByRole( 'button', {
			name: 'Delete campaign',
		} );
		await user.click( opener );
		await flush();
		const dialog = screen.getByRole( 'alertdialog', {
			name: 'Delete campaign “Q4 Product Launch”?',
		} );
		expect( dialog ).toHaveAttribute( 'aria-modal', 'true' );
		expect( dialog ).toHaveAccessibleDescription(
			'Its tasks stay in EditorialOrbit.'
		);
		expect( dialog.closest( '.eo-portal' ) ).not.toBeNull();
		// Destructive confirm without fields: the safer Cancel gets focus.
		expect(
			screen.getByRole( 'button', { name: 'Cancel' } )
		).toHaveFocus();
		// The page behind is inert.
		const page = screen.getByRole( 'button', {
			name: 'Page link',
			hidden: true,
		} );
		expect(
			page.closest( '[inert]' ) ?? page.closest( '[aria-hidden="true"]' )
		).not.toBeNull();
		// Tab cycles inside the dialog.
		const inside = [ 'Close', 'Cancel', 'Delete campaign' ];
		for ( let i = 0; i < 6; i++ ) {
			await user.tab();
			expect( dialog ).toContainElement(
				dialog.ownerDocument.activeElement as HTMLElement
			);
			expect( inside ).toContain(
				dialog.ownerDocument.activeElement?.textContent ||
					dialog.ownerDocument.activeElement?.getAttribute(
						'aria-label'
					)
			);
		}
		await user.keyboard( '{Escape}' );
		await flush();
		expect( screen.queryByRole( 'alertdialog' ) ).not.toBeInTheDocument();
		expect( opener ).toHaveFocus();
	} );

	it( 'focuses the first field when there is one, and Cancel closes', async () => {
		const user = userEvent.setup();
		renderOrbit(
			<Opener
				label="Save as template"
				title="Save as template"
				primaryAction={ {
					label: 'Save template',
					onAction: jest.fn(),
				} }
			>
				<FormField label="Template name">
					<Input />
				</FormField>
			</Opener>
		);
		const opener = screen.getByRole( 'button', {
			name: 'Save as template',
		} );
		await user.click( opener );
		await flush();
		expect(
			screen.getByRole( 'dialog', { name: 'Save as template' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'textbox', { name: 'Template name' } )
		).toHaveFocus();
		await user.click( screen.getByRole( 'button', { name: 'Cancel' } ) );
		await flush();
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
		expect( opener ).toHaveFocus();
	} );

	it( 'focuses the primary for non-destructive confirms', async () => {
		const user = userEvent.setup();
		renderOrbit(
			<Opener
				label="Switch steps"
				title="Switch to the “Review” steps?"
				primaryAction={ { label: 'Switch steps', onAction: jest.fn() } }
			/>
		);
		await user.click(
			screen.getByRole( 'button', { name: 'Switch steps' } )
		);
		await flush();
		expect(
			screen.getByRole( 'button', {
				name: 'Switch steps',
				hidden: false,
			} )
		).toHaveFocus();
	} );

	it( 'shows a Spinner while the action runs, blocks Esc, and keeps the input on error', async () => {
		const user = userEvent.setup();
		let fail: ( reason: Error ) => void = () => {};
		const onAction = jest.fn(
			() =>
				new Promise< void >( ( _resolve, reject ) => {
					fail = reject;
				} )
		);
		renderOrbit(
			<Opener
				label="Unpublish"
				title="Unpublish from blog.lumen.com?"
				primaryAction={ {
					label: 'Unpublish',
					tone: 'danger',
					onAction,
				} }
			>
				<FormField label="Note">
					<Input />
				</FormField>
			</Opener>
		);
		await user.click( screen.getByRole( 'button', { name: 'Unpublish' } ) );
		await flush();
		await user.type(
			screen.getByRole( 'textbox', { name: 'Note' } ),
			'Hi'
		);
		const dialog = screen.getByRole( 'alertdialog' );
		const primary = dialog.querySelector(
			'.eo-dialog__primary button'
		) as HTMLButtonElement;
		await user.click( primary );
		expect( onAction ).toHaveBeenCalledTimes( 1 );
		expect( primary ).toHaveAttribute( 'aria-busy', 'true' );
		expect( dialog ).toHaveAttribute( 'aria-busy', 'true' );
		fireEvent.keyDown( primary, { key: 'Escape' } );
		await flush();
		expect( screen.getByRole( 'alertdialog' ) ).toBeInTheDocument();
		await act( async () =>
			fail(
				new Error(
					"Couldn't unpublish. blog.lumen.com didn't answer. Try again."
				)
			)
		);
		expect( screen.getByRole( 'alert' ) ).toHaveTextContent(
			"Couldn't unpublish. blog.lumen.com didn't answer. Try again."
		);
		expect( screen.getByRole( 'textbox', { name: 'Note' } ) ).toHaveValue(
			'Hi'
		);
		expect( screen.getByRole( 'alertdialog' ) ).toBeInTheDocument();
	} );

	it( 'closes after the action resolves and submits with Enter in a field', async () => {
		const user = userEvent.setup();
		const onAction = jest.fn( () => Promise.resolve() );
		renderOrbit(
			<Opener
				label="Save as template"
				title="Save as template"
				primaryAction={ { label: 'Save template', onAction } }
			>
				<FormField label="Template name">
					<Input />
				</FormField>
			</Opener>
		);
		await user.click(
			screen.getByRole( 'button', { name: 'Save as template' } )
		);
		await flush();
		await user.type(
			screen.getByRole( 'textbox', { name: 'Template name' } ),
			'Launch{Enter}'
		);
		expect( onAction ).toHaveBeenCalledTimes( 1 );
		await flush();
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
	} );

	it( 'stays open when the action resolves false (a next step in the same dialog)', async () => {
		const user = userEvent.setup();
		const onAction = jest.fn( () => Promise.resolve( false as const ) );
		renderOrbit(
			<Opener
				label="Learn"
				title="Learn from posts"
				primaryAction={ { label: 'Learn from these posts', onAction } }
			/>
		);
		await user.click( screen.getByRole( 'button', { name: 'Learn' } ) );
		await flush();
		await user.click(
			screen.getByRole( 'button', { name: 'Learn from these posts' } )
		);
		await flush();
		expect( onAction ).toHaveBeenCalledTimes( 1 );
		expect( screen.getByRole( 'dialog' ) ).toBeInTheDocument();
	} );

	it( 'asks "Discard changes?" on Esc with edits, and the scrim does nothing', async () => {
		const user = userEvent.setup();
		renderOrbit(
			<Opener
				label="Save as template"
				title="Save as template"
				primaryAction={ {
					label: 'Save template',
					onAction: jest.fn(),
				} }
			>
				<FormField label="Template name">
					<Input />
				</FormField>
			</Opener>
		);
		const opener = screen.getByRole( 'button', {
			name: 'Save as template',
		} );
		await user.click( opener );
		await flush();
		await user.type(
			screen.getByRole( 'textbox', { name: 'Template name' } ),
			'Draft'
		);
		await user.keyboard( '{Escape}' );
		await flush();
		expect(
			screen.getByRole( 'group', { name: 'Discard changes?' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Keep editing' } )
		).toHaveFocus();
		await user.click(
			screen.getByRole( 'button', { name: 'Keep editing' } )
		);
		expect( screen.getByRole( 'dialog' ) ).toBeInTheDocument();
		expect(
			screen.queryByRole( 'group', { name: 'Discard changes?' } )
		).not.toBeInTheDocument();
		await user.click( screen.getByRole( 'button', { name: 'Close' } ) );
		await user.click( screen.getByRole( 'button', { name: 'Discard' } ) );
		await flush();
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
		expect( opener ).toHaveFocus();
	} );

	it( 'sends focus to the page heading when the opener is gone', async () => {
		const user = userEvent.setup();
		function Row() {
			const [ open, setOpen ] = useState( false );
			const [ deleted, setDeleted ] = useState( false );
			return (
				<>
					<h1>Campaigns</h1>
					{ ! deleted && (
						<Button onClick={ () => setOpen( true ) }>
							Delete
						</Button>
					) }
					<Dialog
						open={ open }
						onOpenChange={ setOpen }
						title="Delete campaign “Q4”?"
						primaryAction={ {
							label: 'Delete campaign',
							tone: 'danger',
							onAction: () => setDeleted( true ),
						} }
					/>
				</>
			);
		}
		renderOrbit( <Row /> );
		await user.click( screen.getByRole( 'button', { name: 'Delete' } ) );
		await flush();
		await user.click(
			screen.getByRole( 'button', { name: 'Delete campaign' } )
		);
		await flush();
		expect( screen.queryByRole( 'alertdialog' ) ).not.toBeInTheDocument();
		expect(
			screen.getByRole( 'heading', { name: 'Campaigns' } )
		).toHaveFocus();
	} );

	it( 'renders an info dialog with one Close button', async () => {
		renderOrbit(
			<Dialog open title="Keyboard shortcuts">
				<p>N: new task</p>
			</Dialog>
		);
		await flush();
		const dialog = screen.getByRole( 'dialog', {
			name: 'Keyboard shortcuts',
		} );
		const buttons = Array.from( dialog.querySelectorAll( 'button' ) ).map(
			( button ) =>
				button.textContent || button.getAttribute( 'aria-label' )
		);
		expect( buttons ).toEqual( [ 'Close', 'Close' ] );
	} );
} );

describe( 'ConfirmDialog (reason)', () => {
	it( 'keeps the action aria-disabled until the reason is long enough and explains on press', async () => {
		const user = userEvent.setup();
		const onAction = jest.fn();
		renderOrbit(
			<ConfirmDialog
				open
				title="Publish without approval?"
				reason={ { label: 'Why are you publishing without approval?' } }
				primaryAction={ { label: 'Publish now', onAction } }
			/>
		);
		await flush();
		const field = screen.getByRole( 'textbox', {
			name: /Why are you publishing without approval\?/,
		} );
		expect( field ).toHaveFocus();
		const primary = screen.getByRole( 'button', { name: 'Publish now' } );
		expect( primary ).toHaveAttribute( 'aria-disabled', 'true' );
		await user.click( primary );
		expect( onAction ).not.toHaveBeenCalled();
		expect( field ).toHaveAttribute( 'aria-invalid', 'true' );
		expect( field ).toHaveAccessibleDescription(
			/Write at least 10 characters\./
		);
		expect( field ).toHaveFocus();
		await user.type( field, 'Launch is today' );
		const ready = screen.getByRole( 'button', { name: 'Publish now' } );
		expect( ready ).not.toHaveAttribute( 'aria-disabled' );
		await user.click( ready );
		expect( onAction ).toHaveBeenCalledWith( 'Launch is today' );
	} );

	it( 'submits with Ctrl+Enter in the textarea', async () => {
		const user = userEvent.setup();
		const onAction = jest.fn();
		renderOrbit(
			<ConfirmDialog
				open
				title="Edit in WordPress instead?"
				reason={ { label: 'Reason' } }
				primaryAction={ { label: 'Edit in WordPress', onAction } }
			/>
		);
		await flush();
		await user.type(
			screen.getByRole( 'textbox', { name: /Reason/ } ),
			'Fix a typo in the live post{Control>}{Enter}{/Control}'
		);
		expect( onAction ).toHaveBeenCalledWith(
			'Fix a typo in the live post'
		);
	} );
} );

describe( 'useConfirm()', () => {
	function Caller( { onResult }: { onResult: ( value: boolean ) => void } ) {
		const confirm = useConfirm();
		return (
			<Button
				onClick={ async () =>
					onResult(
						await confirm( {
							title: 'Pause publishing for all sites?',
							description:
								'Nothing is published until you turn it back on.',
							confirmLabel: 'Pause publishing',
							tone: 'danger',
						} )
					)
				}
			>
				Pause
			</Button>
		);
	}

	it( 'resolves true on the action and false on Cancel', async () => {
		const user = userEvent.setup();
		const onResult = jest.fn();
		renderOrbit( <Caller onResult={ onResult } /> );
		await user.click( screen.getByRole( 'button', { name: 'Pause' } ) );
		await flush();
		expect(
			screen.getByRole( 'alertdialog', {
				name: 'Pause publishing for all sites?',
			} )
		).toBeInTheDocument();
		await user.click(
			screen.getByRole( 'button', { name: 'Pause publishing' } )
		);
		await waitFor( () => expect( onResult ).toHaveBeenCalledWith( true ) );
		await flush();
		expect( screen.queryByRole( 'alertdialog' ) ).not.toBeInTheDocument();

		await user.click( screen.getByRole( 'button', { name: 'Pause' } ) );
		await flush();
		await user.click( screen.getByRole( 'button', { name: 'Cancel' } ) );
		await waitFor( () =>
			expect( onResult ).toHaveBeenLastCalledWith( false )
		);
		await flush();
		expect( screen.getByRole( 'button', { name: 'Pause' } ) ).toHaveFocus();
	} );
} );

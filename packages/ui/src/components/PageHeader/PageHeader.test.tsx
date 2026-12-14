/**
 * PageHeader (components/page-header.md).
 *
 * @covers TC-DS-008f PageHeader: one h1, breadcrumb, actions in order with the primary
 *                    last; the editable title saves with Enter and cancels with Esc
 */
import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { renderOrbit, flush } from '../../../tests/utils/render';
import { Button } from '../../primitives/Button';
import { SkeletonText } from '../../primitives/Skeleton';
import { ToastRegion } from '../Toast';
import { PageHeader, SECOND_H1_WARNING } from './PageHeader';

describe( 'PageHeader', () => {
	it( 'renders one h1, the description and actions with the primary last (TC-DS-008f)', async () => {
		const user = userEvent.setup();
		renderOrbit(
			<PageHeader
				title="Campaigns"
				description="Group related tasks and track their progress."
				breadcrumb={ [
					{ label: 'Reports', href: '#reports' },
					{ label: 'Campaigns' },
				] }
				actions={ <Button>Export</Button> }
				primaryAction={
					<Button variant="primary">New campaign</Button>
				}
			/>
		);
		expect( screen.getAllByRole( 'heading', { level: 1 } ) ).toHaveLength(
			1
		);
		// Inside wp-admin's main region it must not be a banner landmark.
		expect( screen.queryByRole( 'banner' ) ).not.toBeInTheDocument();
		expect(
			screen.getByRole( 'heading', { level: 1 } ).closest( 'header' )
		).toHaveClass( 'eo-page-header' );
		expect(
			screen.getByText( 'Group related tasks and track their progress.' )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'navigation', { name: 'Breadcrumb' } )
		).toBeInTheDocument();
		await user.tab();
		await user.tab();
		expect(
			screen.getByRole( 'button', { name: 'Export' } )
		).toHaveFocus();
		await user.tab();
		expect(
			screen.getByRole( 'button', { name: 'New campaign' } )
		).toHaveFocus();
	} );

	it( 'reads "Loading task" in the h1 while the title loads', () => {
		renderOrbit(
			<PageHeader
				variant="task"
				title={ <SkeletonText width={ 280 } label="Loading task" /> }
			/>
		);
		// Never an empty heading (axe empty-heading): the skeleton's label names it.
		expect(
			screen.getByRole( 'heading', { level: 1, name: 'Loading task' } )
		).toBeInTheDocument();
	} );

	it( 'keeps secondary actions but no primary in the settings variant', () => {
		renderOrbit(
			<PageHeader
				variant="settings"
				title="Users & roles"
				actions={ <Button>Manage people</Button> }
				primaryAction={ <Button variant="primary">Save</Button> }
			/>
		);
		expect(
			screen.getByRole( 'button', { name: 'Manage people' } )
		).toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: 'Save' } )
		).not.toBeInTheDocument();
	} );

	it( 'renames with Enter, cancels with Esc, and reverts with a toast on failure', async () => {
		const user = userEvent.setup();
		const onSave = jest
			.fn()
			.mockResolvedValueOnce( undefined )
			.mockRejectedValueOnce(
				new Error( "Couldn't rename the task. Try again." )
			);
		renderOrbit(
			<>
				<PageHeader
					variant="task"
					title="Introducing Lumen 3.0"
					editableTitle={ {
						value: 'Introducing Lumen 3.0',
						onSave,
						label: 'Rename task',
					} }
				/>
				<ToastRegion />
			</>
		);
		const button = screen.getByRole( 'button', {
			name: 'Introducing Lumen 3.0',
			description: 'Rename task',
		} );
		// The heading reads as the title alone.
		expect(
			screen.getByRole( 'heading', {
				level: 1,
				name: 'Introducing Lumen 3.0',
			} )
		).toBeInTheDocument();
		await user.click( button );
		const input = screen.getByRole( 'textbox', { name: 'Rename task' } );
		expect( input ).toHaveFocus();
		await user.clear( input );
		await user.type( input, 'Lumen 3.0 is here{Enter}' );
		expect( onSave ).toHaveBeenCalledWith( 'Lumen 3.0 is here' );
		const renamed = screen.getByRole( 'button', {
			name: 'Lumen 3.0 is here',
		} );
		expect( renamed ).toHaveFocus();
		// Esc cancels.
		await user.click( renamed );
		await user.type( screen.getByRole( 'textbox' ), ' draft{Escape}' );
		expect( onSave ).toHaveBeenCalledTimes( 1 );
		expect( screen.getByRole( 'heading', { level: 1 } ) ).toHaveTextContent(
			'Lumen 3.0 is here'
		);
		// Failure reverts.
		await user.click(
			screen.getByRole( 'button', { description: 'Rename task' } )
		);
		await user.type( screen.getByRole( 'textbox' ), ' again{Enter}' );
		await flush();
		await waitFor( () =>
			expect(
				screen.getByRole( 'heading', { level: 1 } )
			).toHaveTextContent( /^Lumen 3.0 is here$/ )
		);
		expect(
			(
				await screen.findAllByText(
					"Couldn't rename the task. Try again."
				)
			).length
		).toBeGreaterThan( 0 );
	} );

	it( 'warns in development when a second page h1 mounts', () => {
		const warn = jest
			.spyOn( console, 'warn' )
			.mockImplementation( () => {} );
		renderOrbit(
			<>
				<PageHeader title="Plan" />
				<PageHeader title="Reports" />
			</>
		);
		expect( warn ).toHaveBeenCalledWith( SECOND_H1_WARNING );
		warn.mockRestore();
	} );
} );

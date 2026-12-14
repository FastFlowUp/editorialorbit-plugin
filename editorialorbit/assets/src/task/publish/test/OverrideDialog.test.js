/*
 * Publish without approval (M1-T39, SCR-WF-04) with stand-ins for Orbit UI.
 *
 * @covers TC-WF-004ag (unit part) the link opens a reason dialog (`alertdialog`); confirming
 *         asks for the pass, then publishes; the toast says "Published without approval".
 * @covers TC-WF-004ai (unit part) no `override` action, no link.
 * @covers TC-WF-019b (unit part) the dialog names the approvers and the author who are told,
 *         and the reason is 10–5,000 characters.
 * @covers TC-WF-019 (unit part) the "Published without approval" badge shows for an
 *         overridden run once the task is published or scheduled.
 */
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

jest.mock(
	'@editorialorbit/ui',
	() => ( {
		Badge: ( { children } ) => <span data-badge>{ children }</span>,
		Banner: ( { children } ) => <div role="status">{ children }</div>,
		Button: ( { children, onClick } ) => (
			<button type="button" onClick={ onClick }>
				{ children }
			</button>
		),
		Card: ( { children } ) => <section>{ children }</section>,
		Checklist: ( { title } ) => <h4>{ title }</h4>,
		Dialog: ( { open, title, children } ) =>
			open ? (
				<div role="dialog" aria-label={ title }>
					{ children }
				</div>
			) : null,
		ConfirmDialog: ( { open, title, reason, primaryAction, children } ) =>
			open ? (
				<div
					role={
						primaryAction.tone === 'danger'
							? 'alertdialog'
							: 'dialog'
					}
					aria-label={ title }
				>
					{ children }
					<span>
						{ reason.label }
						<textarea
							aria-label={ reason.label }
							data-min={ reason.minLength }
							data-max={ reason.maxLength }
							onChange={ ( event ) =>
								primaryAction.onAction( event.target.value )
							}
						/>
					</span>
					<p>{ reason.help }</p>
					<button type="button">{ primaryAction.label }</button>
				</div>
			) : null,
		EmptyState: () => null,
		StatusPill: ( { label } ) => <span>{ label }</span>,
		useDateAdapter: () => ( { timeZone: 'UTC', today: () => '' } ),
	} ),
	{ virtual: true }
);

jest.mock( '@editorialorbit/ui/date', () => ( { DatePicker: () => null } ), {
	virtual: true,
} );

// eslint-disable-next-line import/no-extraneous-dependencies
import { act, render, renderHook, screen } from '@testing-library/react';
import { OverrideDialog, canOverride, notifyList } from '../OverrideDialog';
import { ApprovalCheckDialog } from '../PublishTab';
import { usePublish } from '../usePublish';
import {
	WithoutApprovalBadge,
	publishedWithoutApproval,
} from '../../../common/components/WithoutApprovalBadge';

const notifies = [
	{ id: 4, name: 'Priya Raman', role: 'approver' },
	{ id: 9, name: 'Daniel Okafor', role: 'author' },
];

const task = ( overrides = {} ) => ( {
	id: 19,
	title: 'Introducing Lumen 3.0',
	post_id: 30,
	post_type: 'post',
	status: 'in-review',
	planned_at: null,
	can: { edit: true, publish: true },
	run: {
		gate_state: 'pending',
		gate: { passed: false, reasons: [ 'approval_pending' ] },
		available_actions: [ 'override' ],
		override: { notifies },
	},
	...overrides,
} );

describe( 'override helpers', () => {
	it( 'offers the link only with the override action', () => {
		expect( canOverride( task() ) ).toBe( true );
		expect(
			canOverride( task( { run: { available_actions: [ 'approve' ] } } ) )
		).toBe( false );
		expect( canOverride( task( { run: null } ) ) ).toBe( false );
	} );

	it( 'names who is told, with their part', () => {
		expect( notifyList( notifies ) ).toBe(
			'Priya Raman (approver), Daniel Okafor (author)'
		);
		expect( notifyList( [] ) ).toBe( '' );
	} );

	it( 'shows the badge once an overridden task is published or scheduled', () => {
		const overridden = { gate_state: 'overridden' };
		expect(
			publishedWithoutApproval( {
				status: 'published',
				run: overridden,
			} )
		).toBe( true );
		expect(
			publishedWithoutApproval( {
				status: 'scheduled',
				run: overridden,
			} )
		).toBe( true );
		expect(
			publishedWithoutApproval( { status: 'draft', run: overridden } )
		).toBe( false );
		expect(
			publishedWithoutApproval( {
				status: 'published',
				run: { gate_state: 'passed' },
			} )
		).toBe( false );

		render(
			<WithoutApprovalBadge
				task={ { status: 'published', run: overridden } }
			/>
		);
		expect( screen.getByText( 'Published without approval' ) ).toBeTruthy();
	} );
} );

describe( 'OverrideDialog', () => {
	it( 'is an alertdialog that names the task and who is told', () => {
		render(
			<OverrideDialog
				task={ task() }
				open
				onOpenChange={ jest.fn() }
				onConfirm={ jest.fn() }
			/>
		);
		const dialog = screen.getByRole( 'alertdialog', {
			name: 'Publish without approval?',
		} );
		expect( dialog.textContent ).toContain(
			'This skips the approval step for “Introducing Lumen 3.0”. This is recorded in the activity log and Priya Raman (approver), Daniel Okafor (author) will be notified.'
		);
		expect( dialog.textContent ).toContain(
			'Priya Raman, Daniel Okafor will see this.'
		);
		const field = screen.getByRole( 'textbox', {
			name: /Why can’t this wait\?/,
		} );
		expect( field.getAttribute( 'data-min' ) ).toBe( '10' );
		expect( field.getAttribute( 'data-max' ) ).toBe( '5000' );
		expect(
			screen.getByRole( 'button', { name: 'Publish without approval' } )
		).toBeTruthy();
	} );

	it( 'says Schedule when a future time is set', () => {
		render(
			<OverrideDialog
				task={ task( { planned_at: '2030-01-01T09:00:00Z' } ) }
				open
				onOpenChange={ jest.fn() }
				onConfirm={ jest.fn() }
			/>
		);
		expect(
			screen.getByRole( 'button', { name: 'Schedule without approval' } )
		).toBeTruthy();
	} );

	it( 'is linked from the Approval check only when offered', () => {
		const onOverride = jest.fn();
		const check = { action: 'publish', items: [] };
		const { rerender } = render(
			<ApprovalCheckDialog
				check={ check }
				onClose={ jest.fn() }
				onOverride={ onOverride }
			/>
		);
		act( () => {
			screen
				.getByRole( 'button', { name: 'Publish without approval…' } )
				.click();
		} );
		expect( onOverride ).toHaveBeenCalled();

		rerender(
			<ApprovalCheckDialog check={ check } onClose={ jest.fn() } />
		);
		expect(
			screen.queryByRole( 'button', {
				name: 'Publish without approval…',
			} )
		).toBeNull();
	} );
} );

describe( 'usePublish › publishWithoutApproval', () => {
	const setup = ( apiImpl, overrides = {} ) => {
		const api = jest.fn( apiImpl );
		const fetchTask = jest.fn( () => Promise.resolve() );
		const toast = { show: jest.fn() };
		const hook = renderHook( () =>
			usePublish( {
				task: task( overrides ),
				api,
				boot: {},
				dates: { format: ( iso ) => `at ${ iso }` },
				toast,
				fetchTask,
			} )
		);
		return { api, fetchTask, toast, hook };
	};

	it( 'asks for the pass, then publishes', async () => {
		const { api, toast, hook } = setup( ( path ) =>
			Promise.resolve(
				path.endsWith( '/gate/override' )
					? { override_expires_at: '2099-01-01T00:00:00Z' }
					: {}
			)
		);
		act( () => hook.result.current.openOverride() );
		expect( hook.result.current.overriding ).toBe( true );

		await act( () =>
			hook.result.current.publishWithoutApproval(
				'Embargo lifted early by partner'
			)
		);
		expect( api.mock.calls ).toEqual( [
			[
				'/tasks/19/gate/override',
				{
					method: 'POST',
					data: { reason: 'Embargo lifted early by partner' },
				},
			],
			[ '/tasks/19', { method: 'PATCH', data: { status: 'published' } } ],
		] );
		expect( toast.show ).toHaveBeenCalledWith( {
			variant: 'success',
			message: 'Published without approval',
		} );
	} );

	it( 'schedules with a future time', async () => {
		const { api, hook } = setup(
			() => Promise.resolve( { override_expires_at: '' } ),
			{ planned_at: '2030-01-01T09:00:00Z' }
		);
		await act( () =>
			hook.result.current.publishWithoutApproval(
				'Embargo lifted early by partner'
			)
		);
		expect( api ).toHaveBeenLastCalledWith( '/tasks/19', {
			method: 'PATCH',
			data: { status: 'scheduled' },
		} );
	} );

	it( 'rejects with the dialog sentence and reuses a live pass on retry', async () => {
		let fail = true;
		const { api, hook } = setup( ( path ) => {
			if ( path.endsWith( '/gate/override' ) ) {
				return Promise.resolve( {
					override_expires_at: '2099-01-01T00:00:00Z',
				} );
			}
			if ( fail ) {
				return Promise.reject( {
					code: 'rest_forbidden',
					message: 'Sorry, you are not allowed to do that.',
				} );
			}
			return Promise.resolve( {} );
		} );

		let rejection;
		await act( async () => {
			try {
				await hook.result.current.publishWithoutApproval(
					'Embargo lifted early by partner'
				);
			} catch ( error ) {
				rejection = error;
			}
		} );
		expect( rejection.message ).toBe(
			'Couldn’t publish. The post is unchanged. Sorry, you are not allowed to do that.'
		);

		fail = false;
		await act( () =>
			hook.result.current.publishWithoutApproval(
				'Embargo lifted early by partner'
			)
		);
		const overrides = api.mock.calls.filter( ( [ path ] ) =>
			path.endsWith( '/gate/override' )
		);
		expect( overrides ).toHaveLength( 1 );
	} );
} );

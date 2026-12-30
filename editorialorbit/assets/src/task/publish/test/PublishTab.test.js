/*
 * The Publish tab and its actions (M1-T95) with stand-ins for Orbit UI.
 *
 * @covers TC-WF-034h (unit part) the "This site" card has Preview and Share preview link.
 * @covers TC-WF-034 (unit part) Preview on this site's card asks for a preview (share=false).
 * @covers TC-WF-035 (unit part) Share preview link on the card asks with share=true.
 * @covers TC-WF-005b (unit part) Schedule/Publish on the card are locked with the reason, and
 *         the Approval check lists what's missing.
 * @covers TC-ANA-025d (unit part) a refresh task's held edits show "Update on site" on this
 *         site's card, locked until the approval check passes; pressing it sends
 *         `POST …/content/sync {update_live: true}` and reloads the task.
 * @covers TC-WF-005j (unit part) with Workflows off this site's card doesn't say "Approved".
 * @covers TC-WF-006h the hint under an approved post names Complete step while the workflow's
 *         own Publish step is still open (QA round, R926).
 * @covers TC-WF-006 (unit part) Schedule sends `PATCH status=scheduled`; Unschedule sends
 *         `status=approved`; a refusal opens the Approval check instead of a toast.
 */
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

jest.mock(
	'@editorialorbit/ui',
	() => {
		const toast = { show: jest.fn() };
		return {
			__toast: toast,
			useToast: () => toast,
			useDateAdapter: () => ( {
				timeZone: 'UTC',
				today: () => '2026-12-04',
				format: ( iso ) => `at ${ iso }`,
			} ),
			Banner: ( { title, children, actions } ) => (
				<div role="status">
					<p>{ title }</p>
					{ children }
					{ actions }
				</div>
			),
			Button: ( { children, onClick, disabled, disabledReason } ) => (
				<button
					type="button"
					onClick={ onClick }
					aria-disabled={ disabled || undefined }
					title={ disabledReason }
				>
					{ children }
				</button>
			),
			Card: ( { children, ...rest } ) => (
				<section aria-label={ rest[ 'aria-label' ] }>
					{ children }
				</section>
			),
			Checklist: ( { title, items } ) => (
				<div>
					<h4>{ title }</h4>
					{ items.map( ( item ) => (
						<p key={ item.id } data-status={ item.status }>
							{ item.label }
						</p>
					) ) }
				</div>
			),
			Dialog: ( { open, title, children } ) =>
				open ? (
					<div role="dialog" aria-label={ title }>
						{ children }
					</div>
				) : null,
			EmptyState: ( { title, message } ) => (
				<div>
					{ title } { message }
				</div>
			),
			StatusPill: ( { label } ) => <span>{ label }</span>,
		};
	},
	{ virtual: true }
);

jest.mock(
	'@editorialorbit/ui/date',
	() => ( {
		DatePicker: ( { value } ) => <span>picker { value }</span>,
	} ),
	{ virtual: true }
);

// eslint-disable-next-line import/no-extraneous-dependencies
import {
	act,
	fireEvent,
	render,
	renderHook,
	screen,
} from '@testing-library/react';
import { ApprovalCheckDialog, PublishTab, publishHint } from '../PublishTab';
import { fetchPermalink, usePublish } from '../usePublish';
import { registerPublishCards } from '../slots';

const FUTURE = '2030-12-17T10:00:00Z';
const boot = {
	adminUrl: 'http://lumen.test/wp-admin/',
	restRoot: 'http://lumen.test/wp-json/editorialorbit/v1',
};

const task = ( overrides = {} ) => ( {
	id: 19,
	post_id: 30,
	post_type: 'post',
	status: 'in-review',
	post_status: 'eorb-in-review',
	planned_at: FUTURE,
	can: { edit: true, publish: true },
	run: {
		gate: { passed: false, reasons: [ 'approval_pending' ] },
		current_step: {
			is_approval: true,
			assignees: [ { name: 'Approver' } ],
		},
	},
	...overrides,
} );

const publishStub = ( extra = {} ) => ( {
	busy: '',
	permalink: 'http://lumen.test/2030/12/year-in-review/',
	when: ( iso ) => ( iso ? `at ${ iso }` : '' ),
	changeTime: jest.fn(),
	...extra,
} );

describe( 'PublishTab', () => {
	it( 'doesn’t say Approved with the Workflows module off (R815)', () => {
		const draft = task( {
			status: 'draft',
			post_status: 'draft',
			planned_at: null,
			run: undefined,
		} );
		const { unmount } = render(
			<PublishTab
				task={ draft }
				boot={ { ...boot, task: { workflows: false } } }
				api={ jest.fn() }
				publish={ publishStub() }
				onPreview={ jest.fn() }
				onError={ jest.fn() }
			/>
		);
		expect(
			screen.getByText( 'Publish it now, or set a time to schedule it.' )
		).toBeTruthy();
		expect( screen.queryByText( /Approved\./ ) ).toBeNull();
		unmount();

		render(
			<PublishTab
				task={ draft }
				boot={ boot }
				api={ jest.fn() }
				publish={ publishStub() }
				onPreview={ jest.fn() }
				onError={ jest.fn() }
			/>
		);
		expect(
			screen.getByText(
				'Approved. Publish it now, or set a time to schedule it.'
			)
		).toBeTruthy();
	} );

	it( 'says nothing about approval when the type has no review steps (R1002)', () => {
		render(
			<PublishTab
				task={ task( {
					status: 'draft',
					post_status: 'draft',
					planned_at: null,
					run: null,
				} ) }
				boot={ boot }
				api={ jest.fn() }
				publish={ publishStub() }
				onPreview={ jest.fn() }
				onError={ jest.fn() }
			/>
		);
		expect(
			screen.getByText( 'Publish it now, or set a time to schedule it.' )
		).toBeTruthy();
		expect( screen.queryByText( /Approved\./ ) ).toBeNull();
	} );

	it( 'offers Update on site for a refresh task’s held edits', async () => {
		const api = jest.fn().mockResolvedValue( { released: true } );
		const onChanged = jest.fn();
		const held = task( {
			status: 'published',
			post_status: 'publish',
			hold_sync: true,
			run: { gate: { passed: true, reasons: [] } },
		} );
		render(
			<PublishTab
				task={ held }
				boot={ boot }
				api={ api }
				publish={ publishStub() }
				onPreview={ jest.fn() }
				onError={ jest.fn() }
				onChanged={ onChanged }
			/>
		);
		expect(
			screen.getByText( 'Edits wait for Update on site' )
		).toBeTruthy();
		await act( async () => {
			fireEvent.click( screen.getByText( 'Update on site' ) );
		} );
		expect( api ).toHaveBeenCalledWith( '/tasks/19/content/sync', {
			method: 'POST',
			data: { update_live: true },
		} );
		expect( onChanged ).toHaveBeenCalled();
	} );

	it( 'locks Update on site until the refresh is approved', () => {
		render(
			<PublishTab
				task={ task( {
					status: 'published',
					post_status: 'publish',
					hold_sync: true,
				} ) }
				boot={ boot }
				api={ jest.fn() }
				publish={ publishStub() }
				onPreview={ jest.fn() }
				onError={ jest.fn() }
			/>
		);
		const button = screen.getByText( 'Update on site' );
		expect( button.getAttribute( 'aria-disabled' ) ).toBe( 'true' );
		expect( button.getAttribute( 'title' ) ).toBe(
			'Available once the approval check passes.'
		);
	} );

	it( 'shows this site with Preview, Share preview link and the R44 pill', () => {
		const onPreview = jest.fn();
		render(
			<PublishTab
				task={ task() }
				boot={ boot }
				publish={ publishStub() }
				onPreview={ onPreview }
				onError={ jest.fn() }
			/>
		);
		expect( screen.getByText( 'Where to publish' ) ).toBeTruthy();
		expect( screen.getByText( 'lumen.test' ) ).toBeTruthy();
		expect( screen.getByText( 'Scheduled · after approval' ) ).toBeTruthy();
		expect(
			screen.getByText( 'lumen.test/2030/12/year-in-review/' )
		).toBeTruthy();
		fireEvent.click( screen.getByText( 'Preview' ) );
		fireEvent.click( screen.getByText( 'Share preview link' ) );
		expect( onPreview.mock.calls ).toEqual( [ [ false ], [ true ] ] );
	} );

	it( 'locks Schedule with the reason and shows the Approval check', () => {
		render(
			<PublishTab
				task={ task() }
				boot={ boot }
				publish={ publishStub() }
				onPreview={ jest.fn() }
				onError={ jest.fn() }
			/>
		);
		const locked = screen.getByText( 'Schedule' );
		expect( locked.getAttribute( 'aria-disabled' ) ).toBe( 'true' );
		expect( locked.getAttribute( 'title' ) ).toBe(
			'Needs approval before publishing'
		);
		expect( screen.getByText( 'Approval check' ) ).toBeTruthy();
		expect(
			screen
				.getByText( 'Needs approval before publishing' )
				.getAttribute( 'data-status' )
		).toBe( 'blocking' );
	} );

	it( 'says so when there is no post yet', () => {
		render(
			<PublishTab
				task={ task( { post_id: null } ) }
				boot={ boot }
				publish={ publishStub() }
				onPreview={ jest.fn() }
				onError={ jest.fn() }
			/>
		);
		expect(
			screen.getByText( 'This task doesn’t publish anywhere yet.', {
				exact: false,
			} )
		).toBeTruthy();
	} );

	it( 'renders cards registered by add-ons', () => {
		registerPublishCards( {
			name: 'test-feeds',
			section: 'feeds',
			component: () => <p>Partner newsletter feed</p>,
		} );
		render(
			<PublishTab
				task={ task() }
				boot={ boot }
				publish={ publishStub() }
				onPreview={ jest.fn() }
				onError={ jest.fn() }
			/>
		);
		expect( screen.getByText( 'Feeds' ) ).toBeTruthy();
		expect( screen.getByText( 'Partner newsletter feed' ) ).toBeTruthy();
	} );

	it( 'lists a refusal in the Approval check dialog', () => {
		render(
			<ApprovalCheckDialog
				check={ {
					action: 'schedule',
					items: [
						{
							id: 'approval',
							label: 'Needs approval before publishing',
							status: 'blocking',
						},
					],
				} }
				onClose={ jest.fn() }
			/>
		);
		expect(
			screen.getByRole( 'dialog', { name: 'Before you schedule' } )
		).toBeTruthy();
	} );
} );

describe( 'usePublish', () => {
	const setup = ( apiImpl, overrides = {} ) => {
		const api = jest.fn( apiImpl );
		const fetchTask = jest.fn( () => Promise.resolve() );
		const toast = { show: jest.fn() };
		const hook = renderHook( () =>
			usePublish( {
				task: task( {
					status: 'approved',
					run: { gate: { passed: true } },
					...overrides,
				} ),
				api,
				boot: {},
				dates: { format: ( iso ) => `at ${ iso }` },
				toast,
				fetchTask,
			} )
		);
		return { api, fetchTask, toast, hook };
	};

	it( 'schedules, with Undo that unschedules', async () => {
		const { api, toast, hook } = setup( () => Promise.resolve( {} ) );
		await act( () => hook.result.current.schedule() );
		expect( api ).toHaveBeenCalledWith( '/tasks/19', {
			method: 'PATCH',
			data: { status: 'scheduled' },
		} );
		const shown = toast.show.mock.calls[ 0 ][ 0 ];
		expect( shown.message ).toBe( `Scheduled for at ${ FUTURE }` );
		await act( () => shown.onUndo() );
		expect( api ).toHaveBeenLastCalledWith( '/tasks/19', {
			method: 'PATCH',
			data: { status: 'approved' },
		} );
	} );

	it( 'unschedules to Draft without a run (Workflows off, TC-WF-005h)', async () => {
		const { api, toast, hook } = setup( () => Promise.resolve( {} ), {
			status: 'scheduled',
			run: null,
		} );
		await act( () => hook.result.current.unschedule() );
		expect( api ).toHaveBeenCalledWith( '/tasks/19', {
			method: 'PATCH',
			data: { status: 'draft' },
		} );
		expect( toast.show.mock.calls[ 0 ][ 0 ].message ).toBe( 'Unscheduled' );
	} );

	it( 'opens the Approval check on a gate refusal', async () => {
		const { toast, hook } = setup( () =>
			Promise.reject( {
				code: 'eorb_publish_gate',
				message: 'Needs approval before publishing',
				data: { reasons: [ 'approval_pending' ] },
			} )
		);
		await act( () => hook.result.current.publish() );
		expect( hook.result.current.check.action ).toBe( 'publish' );
		expect( toast.show ).not.toHaveBeenCalled();
	} );

	it( 'moves the publish time with PATCH planned_at', async () => {
		const { api, hook } = setup( () => Promise.resolve( {} ) );
		await act( () => hook.result.current.changeTime( FUTURE ) );
		expect( api ).toHaveBeenCalledWith( '/tasks/19', {
			method: 'PATCH',
			data: { planned_at: FUTURE },
		} );
	} );
} );

// R305: the address lookup never asks wp/v2 for a post the person can't edit (no console 403).
describe( 'fetchPermalink', () => {
	const post = {
		link: 'http://x.test/?p=7',
		status: 'draft',
		slug: 'hello',
		permalink_template: 'http://x.test/%postname%/',
	};

	it( 'asks for the edit context when the person may edit the post', async () => {
		const wp = jest.fn( () => Promise.resolve( post ) );
		const url = await fetchPermalink( wp, {
			post_type: 'post',
			post_id: 7,
			post_status: 'draft',
			can: { edit_post: true },
		} );
		expect( url ).toBe( 'http://x.test/hello/' );
		expect( wp ).toHaveBeenCalledWith( '/wp/v2/posts/7', {
			query: expect.objectContaining( { context: 'edit' } ),
		} );
	} );

	it( 'makes no request for an unpublished post the person cannot edit', async () => {
		const wp = jest.fn();
		const url = await fetchPermalink( wp, {
			post_type: 'post',
			post_id: 7,
			post_status: 'draft',
			can: { edit_post: false },
		} );
		expect( url ).toBe( '' );
		expect( wp ).not.toHaveBeenCalled();
	} );

	it( 'reads only the public link of a published post', async () => {
		const wp = jest.fn( () =>
			Promise.resolve( {
				link: 'http://x.test/hello/',
				status: 'publish',
			} )
		);
		const url = await fetchPermalink( wp, {
			post_type: 'page',
			post_id: 8,
			post_status: 'publish',
			can: {},
		} );
		expect( url ).toBe( 'http://x.test/hello/' );
		expect( wp ).toHaveBeenCalledWith( '/wp/v2/pages/8', {
			query: { _fields: 'link,status' },
		} );
	} );
} );

describe( 'publishHint', () => {
	const later = new Date( Date.now() + 86400000 ).toISOString();
	const open = { available_actions: [ 'complete' ] };

	it( 'names Complete step while the workflow step is still open', () => {
		expect( publishHint( { planned_at: later, run: open } ) ).toBe(
			'Use Complete step at the top of the page, then Schedule.'
		);
		expect( publishHint( { planned_at: null, run: open } ) ).toBe(
			'Use Complete step at the top of the page, then Publish, or set a publish time first.'
		);
	} );

	it( 'names Schedule or Publish once nothing else takes the header', () => {
		const done = { available_actions: [] };
		expect( publishHint( { planned_at: later, run: done } ) ).toBe(
			'Use Schedule at the top of the page when you’re ready.'
		);
		expect( publishHint( { planned_at: null } ) ).toBe(
			'Use Publish at the top of the page, or set a publish time first.'
		);
	} );
} );

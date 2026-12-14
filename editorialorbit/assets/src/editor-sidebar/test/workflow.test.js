/*
 * The Steps panel and the locked Publish button in the block editor for posts edited in
 * WordPress instead (M1-T35, EO-WF-005).
 *
 * @covers TC-WF-005b (unit part) Publish and Schedule locked with the reason in
 *         `aria-describedby` while the approval check hasn't passed; Save draft keeps working.
 * @covers TC-WF-005d (unit part) a later read that passes unlocks Publish without a reload
 *         and announces "Approved by Priya Raman. You can now publish."; reads every 30 s
 *         and on focus.
 * @covers TC-WF-005e (unit part) a failed read keeps Publish locked, with Retry.
 * @covers TC-WF-005f (unit part) "No steps for this post. Updates are allowed."
 */
const mockEditor = {
	status: 'draft',
	canPublish: true,
	content: '<p>Hello</p>',
	dirty: false,
	saving: false,
};
const mockDispatch = {
	savePost: jest.fn( () => Promise.resolve() ),
	createNotice: jest.fn(),
	removeNotice: jest.fn(),
};

jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock(
	'@wordpress/data',
	() => ( {
		useSelect: ( fn ) =>
			fn( () => ( {
				getCurrentPost: () => ( {
					status: mockEditor.status,
					_links: mockEditor.canPublish
						? { 'wp:action-publish': [ {} ] }
						: {},
				} ),
				getEditedPostAttribute: () => mockEditor.content,
				isEditedPostDirty: () => mockEditor.dirty,
				isSavingPost: () => mockEditor.saving,
				isAutosavingPost: () => false,
			} ) ),
		useDispatch: () => mockDispatch,
	} ),
	{ virtual: true }
);
jest.mock(
	'@wordpress/editor',
	() => ( { PluginPrePublishPanel: ( { children } ) => children } ),
	{ virtual: true }
);
jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );
// Orbit UI stand-ins (the plugin's tests never load the library).
jest.mock(
	'@editorialorbit/ui',
	() => ( {
		OrbitRoot: ( { children } ) => <div>{ children }</div>,
		Banner: ( { children, actions } ) => (
			<div role="status">
				{ children }
				{ actions }
			</div>
		),
		Button: ( { children, onClick } ) => (
			<button type="button" onClick={ onClick }>
				{ children }
			</button>
		),
		StepsList: ( { steps } ) => (
			<ol aria-label="Steps">
				{ steps.map( ( step ) => (
					<li key={ step.id } data-state={ step.state }>
						{ step.name }
					</li>
				) ) }
			</ol>
		),
		Checklist: ( { items, title } ) => (
			<ul aria-label={ title }>
				{ items.map( ( item ) => (
					<li key={ item.id } data-status={ item.status }>
						{ item.label }
					</li>
				) ) }
			</ul>
		),
		ConfirmDialog: ( { open, title } ) =>
			open ? <div role="dialog" aria-label={ title } /> : null,
		Dialog: ( { open, title } ) =>
			open ? <div role="dialog" aria-label={ title } /> : null,
		FormField: ( { children } ) => <div>{ children }</div>,
		Textarea: () => <textarea />,
	} ),
	{ virtual: true }
);

// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render, screen } from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';
import { speak } from '@wordpress/a11y';
import { OrbitRoot } from '@editorialorbit/ui';
import {
	approverName,
	isLocked,
	lockReason,
	POLL_INTERVAL,
	taskWithRun,
	unlockedMessage,
	useEditorWorkflow,
} from '../workflow';
import { GateLock, NOTICE, SidebarWorkflow } from '../SidebarWorkflow';

const PENDING = {
	applies: true,
	passed: false,
	reasons: [ 'approval_pending' ],
	labels: {},
	can_publish: false,
	lock_message: 'Needs approval before publishing',
};
const PASSED = { ...PENDING, passed: true, reasons: [], lock_message: '' };

const RUN = {
	id: 88,
	status: 'active',
	workflow: { id: 1, name: 'Review and approve' },
	current_step_id: 2,
	steps: [
		{
			id: 1,
			name: 'Draft',
			is_approval: false,
			assignees: [],
			run: {
				status: 'completed',
				completed_by: { id: 3, name: 'Rae' },
			},
		},
		{
			id: 2,
			name: 'Approval',
			is_approval: true,
			assignees: [
				{ type: 'role', value: 'eorb_approver', name: 'Approver' },
			],
			run: { status: 'in_progress' },
		},
	],
	gate: { passed: false, checklist: [] },
	available_actions: [ 'approve', 'request_changes' ],
};

const DATA = {
	task: {
		id: 42,
		title: 'Q4 pricing explainer',
		run: { id: 88, progress: { done: 1, total: 2 } },
	},
	run: RUN,
	gate: PENDING,
	managed: false,
	detached: true,
	task_page_url: '/wp-admin/admin.php?page=eorb-task&id=42&tab=write',
	can: { reattach: false },
};

function inRoot( element ) {
	return render( <OrbitRoot>{ element }</OrbitRoot> );
}

beforeEach( () => {
	jest.clearAllMocks();
	mockEditor.status = 'draft';
	mockEditor.canPublish = true;
} );

describe( 'the lock rule', () => {
	it( 'locks while the approval check applies and has not passed', () => {
		const base = { status: 'draft', canPublish: true, failed: false };
		expect( isLocked( { ...base, gate: PENDING } ) ).toBe( true );
		expect( isLocked( { ...base, gate: PASSED } ) ).toBe( false );
		expect(
			isLocked( { ...base, gate: { ...PENDING, applies: false } } )
		).toBe( false );
	} );

	it( 'never locks updates of a live post or Submit for Review', () => {
		expect(
			isLocked( {
				gate: PENDING,
				failed: false,
				status: 'publish',
				canPublish: true,
			} )
		).toBe( false );
		expect(
			isLocked( {
				gate: PENDING,
				failed: false,
				status: 'draft',
				canPublish: false,
			} )
		).toBe( false );
	} );

	it( 'stays locked when the check could not be read', () => {
		expect(
			isLocked( {
				gate: null,
				failed: true,
				status: 'draft',
				canPublish: true,
			} )
		).toBe( true );
		expect( lockReason( null, true ) ).toBe(
			'Couldn’t check the approval. Publishing stays locked.'
		);
	} );

	it( 'gives the server’s reason', () => {
		expect( lockReason( PENDING, false ) ).toBe(
			'Needs approval before publishing'
		);
		expect(
			lockReason(
				{ ...PENDING, lock_message: 'Featured image set' },
				false
			)
		).toBe( 'Featured image set' );
		expect( lockReason( PASSED, false ) ).toBe( '' );
	} );

	it( 'names the approver when it unlocks', () => {
		const approved = {
			...RUN,
			steps: [
				RUN.steps[ 0 ],
				{
					...RUN.steps[ 1 ],
					run: {
						status: 'approved',
						completed_by: { id: 7, name: 'Priya Raman' },
					},
				},
			],
		};
		expect( approverName( approved ) ).toBe( 'Priya Raman' );
		expect( unlockedMessage( approved ) ).toBe(
			'Approved by Priya Raman. You can now publish.'
		);
		expect( unlockedMessage( RUN ) ).toBe(
			'Approved. You can now publish.'
		);
	} );

	it( 'merges the full run into the task', () => {
		const task = taskWithRun( DATA );
		expect( task.run.steps ).toHaveLength( 2 );
		expect( task.run.progress.total ).toBe( 2 );
		expect( taskWithRun( { ...DATA, task: null } ) ).toBeNull();
	} );
} );

describe( 'GateLock', () => {
	let publish;
	let saveDraft;
	let published;
	let saved;

	beforeEach( () => {
		published = jest.fn();
		saved = jest.fn();
		document.body.innerHTML =
			'<div class="editor-header"><button type="button" class="editor-post-save-draft">Save draft</button><button type="button" class="editor-post-publish-button__button">Publish</button></div>';
		publish = document.querySelector(
			'.editor-post-publish-button__button'
		);
		saveDraft = document.querySelector( '.editor-post-save-draft' );
		publish.addEventListener( 'click', published );
		saveDraft.addEventListener( 'click', saved );
	} );

	it( 'locks Publish only, says why, then unlocks and announces the approval', () => {
		const state = {
			data: DATA,
			failed: false,
			loading: false,
			refresh: jest.fn(),
		};
		const { rerender, unmount } = render( <GateLock state={ state } /> );

		expect( publish.getAttribute( 'aria-disabled' ) ).toBe( 'true' );
		expect(
			document.getElementById(
				publish.getAttribute( 'aria-describedby' )
			).textContent
		).toBe( 'Needs approval before publishing' );
		fireEvent.click( publish );
		expect( published ).not.toHaveBeenCalled();
		expect( speak ).toHaveBeenCalledWith(
			'Needs approval before publishing',
			'assertive'
		);
		// Save draft keeps working.
		expect( saveDraft.hasAttribute( 'aria-disabled' ) ).toBe( false );
		fireEvent.click( saveDraft );
		expect( saved ).toHaveBeenCalled();

		const [ kind, text, options ] =
			mockDispatch.createNotice.mock.calls.at( -1 );
		expect( kind ).toBe( 'warning' );
		expect( text ).toBe(
			'Editing in WordPress. Needs approval before publishing'
		);
		expect( options.id ).toBe( NOTICE );
		expect( options.isDismissible ).toBe( false );
		expect( options.speak ).toBe( true );
		expect( options.actions[ 0 ].url ).toBe( DATA.task_page_url );
		expect( text ).not.toMatch( /detach/i );

		const approved = {
			...DATA,
			gate: PASSED,
			run: {
				...RUN,
				steps: [
					RUN.steps[ 0 ],
					{
						...RUN.steps[ 1 ],
						run: {
							status: 'approved',
							completed_by: { id: 7, name: 'Priya Raman' },
						},
					},
				],
			},
		};
		rerender( <GateLock state={ { ...state, data: approved } } /> );
		expect( publish.hasAttribute( 'aria-disabled' ) ).toBe( false );
		fireEvent.click( publish );
		expect( published ).toHaveBeenCalledTimes( 1 );
		expect( speak ).toHaveBeenCalledWith(
			'Approved by Priya Raman. You can now publish.',
			'polite'
		);
		expect( mockDispatch.createNotice.mock.calls.at( -1 )[ 0 ] ).toBe(
			'info'
		);
		// The notice that changes with the unlock doesn't speak over the announcement.
		expect( mockDispatch.createNotice.mock.calls.at( -1 )[ 2 ].speak ).toBe(
			false
		);

		// The same notice is not raised again on every read.
		const count = mockDispatch.createNotice.mock.calls.length;
		rerender( <GateLock state={ { ...state, data: { ...approved } } } /> );
		expect( mockDispatch.createNotice.mock.calls ).toHaveLength( count );
		unmount();
		expect( mockDispatch.removeNotice ).toHaveBeenCalledWith( NOTICE );
	} );

	it( 'locks a Publish button WordPress draws later', async () => {
		render(
			<GateLock
				state={ {
					data: DATA,
					failed: false,
					loading: false,
					refresh: jest.fn(),
				} }
			/>
		);
		const toggle = document.createElement( 'button' );
		toggle.className = 'editor-post-publish-panel__toggle';
		await act( async () => {
			document.body.appendChild( toggle );
		} );
		expect( toggle.getAttribute( 'aria-disabled' ) ).toBe( 'true' );
	} );

	it( 'keeps Publish locked with Retry when the read fails', () => {
		const refresh = jest.fn();
		render(
			<GateLock
				state={ { data: null, failed: true, loading: false, refresh } }
			/>
		);
		expect( publish.getAttribute( 'aria-disabled' ) ).toBe( 'true' );
		const [ , text, options ] =
			mockDispatch.createNotice.mock.calls.at( -1 );
		expect( text ).toContain( 'Publishing stays locked.' );
		expect( options.actions[ 0 ].label ).toBe( 'Retry' );
		options.actions[ 0 ].onClick();
		expect( refresh ).toHaveBeenCalled();
	} );

	it( 'leaves a published post’s Update button alone', () => {
		mockEditor.status = 'publish';
		render(
			<GateLock
				state={ {
					data: DATA,
					failed: false,
					loading: false,
					refresh: jest.fn(),
				} }
			/>
		);
		expect( publish.hasAttribute( 'aria-disabled' ) ).toBe( false );
		fireEvent.click( publish );
		expect( published ).toHaveBeenCalled();
	} );
} );

describe( 'useEditorWorkflow', () => {
	function Probe( { postId } ) {
		const state = useEditorWorkflow( postId );
		return <p>{ state.data?.gate?.passed ? 'passed' : 'locked' }</p>;
	}

	afterEach( () => {
		jest.useRealTimers();
	} );

	it( 'reads every 30 seconds and on focus', async () => {
		jest.useFakeTimers();
		apiFetch.mockResolvedValue( DATA );
		await act( async () => {
			render( <Probe postId={ 90 } /> );
		} );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/editorialorbit/v1/editor/90',
		} );
		expect( screen.getByText( 'locked' ) ).toBeTruthy();

		apiFetch.mockResolvedValue( { ...DATA, gate: PASSED } );
		await act( async () => {
			jest.advanceTimersByTime( POLL_INTERVAL );
		} );
		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		expect( screen.getByText( 'passed' ) ).toBeTruthy();

		await act( async () => {
			window.dispatchEvent( new Event( 'focus' ) );
		} );
		expect( apiFetch ).toHaveBeenCalledTimes( 3 );
	} );
} );

describe( 'SidebarWorkflow', () => {
	const state = ( data, extra = {} ) => ( {
		data,
		failed: false,
		loading: false,
		refresh: jest.fn(),
		...extra,
	} );

	it( 'shows the steps, the reason and the way to the task, with no step actions', () => {
		inRoot( <SidebarWorkflow postId={ 90 } state={ state( DATA ) } /> );
		expect(
			screen.getByText( 'Needs approval before publishing' )
		).toBeTruthy();
		expect( screen.getByText( 'Review and approve' ) ).toBeTruthy();
		expect( screen.getByText( 'Step 2 of 2' ) ).toBeTruthy();
		expect( screen.getByText( 'Approval' ) ).toBeTruthy();
		expect(
			screen.getByText( 'Open the task' ).getAttribute( 'href' )
		).toBe( DATA.task_page_url );
		expect(
			screen.queryByRole( 'button', { name: 'Approve' } )
		).toBeNull();
		expect(
			screen.queryByRole( 'button', { name: 'Submit for review' } )
		).toBeNull();
		expect(
			screen.queryByText( 'Edit in EditorialOrbit again…' )
		).toBeNull();
		expect( screen.queryByText( 'Publish without approval…' ) ).toBeNull();
	} );

	it( 'offers the override and the way back to the people who may', () => {
		inRoot(
			<SidebarWorkflow
				postId={ 90 }
				state={ state( {
					...DATA,
					run: {
						...RUN,
						available_actions: [ 'override' ],
						override: { notifies: [] },
					},
					can: { reattach: true },
				} ) }
			/>
		);
		expect( screen.getByText( 'Publish without approval…' ) ).toBeTruthy();
		fireEvent.click( screen.getByText( 'Edit in EditorialOrbit again…' ) );
		expect(
			screen.getByRole( 'dialog', {
				name: 'Edit this post in EditorialOrbit again?',
			} )
		).toBeTruthy();
	} );

	it( 'says when there are no steps', () => {
		inRoot(
			<SidebarWorkflow
				postId={ 90 }
				state={ state( { ...DATA, run: null, gate: PASSED } ) }
			/>
		);
		expect(
			screen.getByText( 'No steps for this post. Updates are allowed.' )
		).toBeTruthy();
	} );

	it( 'keeps Publish locked when the steps can’t be read, with Retry', () => {
		const failed = state( null, { failed: true } );
		inRoot( <SidebarWorkflow postId={ 90 } state={ failed } /> );
		expect(
			screen.getByText(
				'Couldn’t load the steps. Publishing stays locked.'
			)
		).toBeTruthy();
		fireEvent.click( screen.getByRole( 'button', { name: 'Retry' } ) );
		expect( failed.refresh ).toHaveBeenCalled();
	} );
} );

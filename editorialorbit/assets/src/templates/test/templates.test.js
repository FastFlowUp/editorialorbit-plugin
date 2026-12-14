/*
 * Templates helpers (M1-T110; SCR-PLAN-14, SCR-PLAN-15, EO-PLAN-029).
 *
 * @covers TC-PLAN-029 (unit part) Save as template sends the source, name, Include choices,
 *         Dates and Who can use it; assignees are off by default.
 * @covers TC-PLAN-029b (unit part) Start from template sends `template_id` + `start_date` to
 *         `POST /campaigns` (or `/tasks`) and words the result.
 * @covers TC-PLAN-029c (unit part) Edit keeps what the form doesn't show; filters, Creates
 *         and Steps columns.
 * @covers TC-PLAN-008k (unit part) the form is pre-filled with the template's title.
 */
import {
	NAME_MAX,
	campaignCreatedText,
	createsText,
	editErrors,
	editPayload,
	editServerErrors,
	editValues,
	filterTemplates,
	hasPlaceholders,
	nameError,
	ownerOptions,
	payloadTitle,
	saveRequest,
	saveValues,
	skippedCount,
	startErrors,
	startRequest,
	stepsText,
	todayDay,
	typeFromSearch,
	typeUrl,
} from '../templates';
import { usableTemplates } from '../StartFromTemplateDialog';
import { createHost } from '../host';

jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock( '@editorialorbit/ui', () => ( {} ), { virtual: true } );
jest.mock( '@editorialorbit/ui/date', () => ( {} ), { virtual: true } );

const template = ( props ) => ( {
	id: 1,
	type: 'campaign',
	name: 'Launch week',
	description: '',
	visibility: 'everyone',
	dates: 'relative',
	summary: { campaigns: 1, tasks: 5, brief: true, workflows: [] },
	used: 0,
	created_by: 1,
	created_by_name: 'admin',
	can: { edit: true, use: true },
	...props,
} );

const skeleton = ( props ) => ( {
	title: 'FAQ',
	post_type: 'post',
	workflow_id: 1,
	create_post: true,
	planned_offset: null,
	planned_time: null,
	planned_all_day: false,
	due_offset: 14,
	due_time: '17:00',
	assignee_id: null,
	labels: { topic: [ 'launch' ] },
	fields: [],
	brief: { sections: { objective: 'Why' }, links: [] },
	...props,
} );

const full = () =>
	template( {
		payload: {
			version: 1,
			dates: 'relative',
			visibility: 'everyone',
			include: { tasks: true, brief: true },
			campaign: {
				title: 'Launch week',
				color: '#1e7fb8',
				start_offset: 0,
				duration: 41,
				labels: [],
				tasks: [
					skeleton(),
					skeleton( { title: 'Teaser', due_offset: 2 } ),
				],
				children: [ { title: 'Social', tasks: [], children: [] } ],
			},
		},
	} );

describe( 'Save as template (SCR-PLAN-15)', () => {
	it( 'prefills the name and leaves assignees off', () => {
		const values = saveValues( { type: 'campaign', id: 2, title: 'Q4' } );
		expect( values ).toMatchObject( {
			name: 'Q4',
			tasks: true,
			brief: true,
			fields: true,
			assignees: false,
			dates: 'relative',
			visibility: 'everyone',
		} );
		expect( saveValues( { title: 'x'.repeat( 300 ) } ).name ).toHaveLength(
			NAME_MAX
		);
	} );

	it( 'sends the campaign and the choices', () => {
		const values = {
			...saveValues( { title: 'Q4' } ),
			name: '  Product launch ',
			brief: false,
			visibility: 'me',
		};
		expect( saveRequest( { type: 'campaign', id: '2' }, values ) ).toEqual(
			{
				type: 'campaign',
				from_campaign_id: 2,
				name: 'Product launch',
				description: '',
				include: {
					tasks: true,
					sub_campaigns: true,
					brief: false,
					fields: true,
					assignees: false,
				},
				dates: 'relative',
				visibility: 'me',
			}
		);
	} );

	it( 'sends a task with from_task_id and no sub-campaigns', () => {
		const body = saveRequest(
			{ type: 'task', id: 9 },
			{ ...saveValues( { title: 'Post' } ), dates: 'none' }
		);
		expect( body.from_task_id ).toBe( 9 );
		expect( body.from_campaign_id ).toBeUndefined();
		expect( body.include.sub_campaigns ).toBe( false );
		expect( body.dates ).toBe( 'none' );
	} );

	it( 'checks the name', () => {
		expect( nameError( '  ' ) ).toBe( 'Name the template.' );
		expect( nameError( 'x'.repeat( NAME_MAX + 1 ) ) ).toMatch( /191/ );
		expect( nameError( 'Fine' ) ).toBe( '' );
	} );
} );

describe( 'Settings › Templates (SCR-PLAN-14)', () => {
	it( 'words Creates and Steps', () => {
		expect( createsText( template() ) ).toBe(
			'Campaign · 5 tasks · brief'
		);
		expect(
			createsText(
				template( {
					summary: { campaigns: 3, tasks: 1, brief: false },
				} )
			)
		).toBe( 'Campaign · 2 sub-campaigns · 1 task' );
		expect( createsText( template( { type: 'task', summary: {} } ) ) ).toBe(
			'Task'
		);
		expect( stepsText( template() ) ).toBe( 'Default steps' );
		expect(
			stepsText(
				template( {
					summary: {
						workflows: [
							{ id: 1, name: 'Review and approve' },
							{ id: 2, name: null },
						],
					},
				} )
			)
		).toBe( 'Review and approve' );
	} );

	it( 'filters by type, search and owner, by name', () => {
		const list = [
			template( { id: 1, name: 'Webinar' } ),
			template( {
				id: 2,
				name: 'Launch',
				description: 'Seven days',
				created_by: 3,
				created_by_name: 'Ann',
			} ),
			template( { id: 3, name: 'Blog post', type: 'task' } ),
		];
		expect(
			filterTemplates( list, { type: 'campaign' } ).map( ( t ) => t.id )
		).toEqual( [ 2, 1 ] );
		expect(
			filterTemplates( list, { type: 'campaign', q: 'seven' } ).map(
				( t ) => t.id
			)
		).toEqual( [ 2 ] );
		expect(
			filterTemplates( list, { type: 'campaign', owner: '1' } ).map(
				( t ) => t.id
			)
		).toEqual( [ 1 ] );
		expect( ownerOptions( list ) ).toEqual( [
			{ value: '', label: 'Any owner' },
			{ value: '1', label: 'admin' },
			{ value: '3', label: 'Ann' },
		] );
	} );

	it( 'keeps the type in the URL', () => {
		expect( typeFromSearch( '?page=eorb-settings&type=task' ) ).toBe(
			'task'
		);
		expect( typeFromSearch( '?type=nope' ) ).toBe( 'campaign' );
		expect(
			typeUrl(
				'https://site/wp-admin/admin.php?page=eorb-settings&tab=templates',
				'task'
			)
		).toBe(
			'https://site/wp-admin/admin.php?page=eorb-settings&tab=templates&type=task'
		);
	} );
} );

describe( 'Edit and New template', () => {
	it( 'reads the form from the payload', () => {
		const values = editValues( full() );
		expect( values ).toMatchObject( {
			type: 'campaign',
			name: 'Launch week',
			title: 'Launch week',
			duration: '41',
			dates: 'relative',
			subCampaigns: 1,
		} );
		expect( values.tasks ).toEqual( [
			{ key: 't0', index: 0, title: 'FAQ', due: '14' },
			{ key: 't1', index: 1, title: 'Teaser', due: '2' },
		] );
	} );

	it( 'keeps labels, briefs, steps and sub-campaigns when changing titles and days', () => {
		const before = full();
		const values = editValues( before );
		values.tasks = [
			{ ...values.tasks[ 1 ], title: 'Teaser post', due: '3' },
			{ key: 'n1', index: null, title: 'Recap', due: '' },
		];
		values.duration = '';
		const payload = editPayload( before, values );
		expect( payload.campaign.duration ).toBeNull();
		expect( payload.campaign.children ).toEqual(
			before.payload.campaign.children
		);
		expect( payload.campaign.tasks[ 0 ] ).toEqual(
			skeleton( { title: 'Teaser post', due_offset: 3 } )
		);
		expect( payload.campaign.tasks[ 1 ] ).toMatchObject( {
			title: 'Recap',
			due_offset: null,
			post_type: 'post',
			create_post: true,
		} );
		expect( payload.include ).toEqual( { tasks: true, brief: true } );
	} );

	it( 'builds a new task template', () => {
		const values = {
			...editValues( null, 'task' ),
			name: 'Blog post',
			title: 'Blog post: {month}',
			due: '5',
		};
		expect( editErrors( values ) ).toEqual( {} );
		const payload = editPayload( null, values );
		expect( payload.task ).toMatchObject( {
			title: 'Blog post: {month}',
			due_offset: 5,
		} );
		expect( payload.dates ).toBe( 'relative' );
	} );

	it( 'drops days when the template has no dates', () => {
		const values = { ...editValues( full() ), dates: 'none' };
		const payload = editPayload( full(), values );
		expect( payload.dates ).toBe( 'none' );
		expect( payload.campaign.tasks[ 0 ].due_offset ).toBeNull();
	} );

	it( 'says what is wrong', () => {
		const values = {
			...editValues( full() ),
			name: '',
			title: ' ',
			duration: '2.5',
		};
		values.tasks[ 0 ].title = '';
		const errors = editErrors( values );
		expect( Object.keys( errors ).sort() ).toEqual(
			[ 'duration', 'name', 'task.t0.title', 'title' ].sort()
		);
	} );

	it( 'puts server errors on the fields', () => {
		const values = editValues( full() );
		expect(
			editServerErrors(
				{
					name: 'Taken',
					'payload.campaign.title': 'Title',
					'payload.campaign.tasks.1.due_offset': 'Days',
					payload: 'Too many',
				},
				values
			)
		).toEqual( {
			name: 'Taken',
			title: 'Title',
			'task.t1.due': 'Days',
			form: 'Too many',
		} );
	} );
} );

describe( 'Start from template', () => {
	it( 'lists what the person can use, campaigns first', () => {
		const list = [
			template( { id: 1, type: 'task', name: 'A' } ),
			template( { id: 2, name: 'B' } ),
			template( { id: 3, name: 'C', can: { use: false } } ),
		];
		expect(
			usableTemplates( list, {
				manage_campaigns: true,
				create_tasks: true,
			} ).map( ( t ) => t.id )
		).toEqual( [ 2, 1 ] );
		expect(
			usableTemplates( list, {
				manage_campaigns: false,
				create_tasks: true,
			} ).map( ( t ) => t.id )
		).toEqual( [ 1 ] );
	} );

	it( 'pre-fills the title from the template', () => {
		expect( payloadTitle( full() ) ).toBe( 'Launch week' );
		expect(
			payloadTitle( {
				type: 'task',
				payload: { task: { title: 'Post' } },
			} )
		).toBe( 'Post' );
		expect( hasPlaceholders( '{month} newsletter' ) ).toBe( true );
		expect( hasPlaceholders( 'Launch week' ) ).toBe( false );
	} );

	it( 'sends template_id and start_date, and the title only when changed', () => {
		expect(
			startRequest( template(), {
				title: 'Launch week',
				titleEdited: false,
				start_date: '2027-02-01',
			} )
		).toEqual( {
			path: '/campaigns',
			data: { template_id: 1, start_date: '2027-02-01' },
		} );
		expect(
			startRequest( template( { type: 'task', dates: 'none' } ), {
				title: ' Spring post ',
				titleEdited: true,
				start_date: '2027-02-01',
			} )
		).toEqual( {
			path: '/tasks',
			data: { template_id: 1, title: 'Spring post' },
		} );
	} );

	it( 'needs a template and, with relative dates, a start date', () => {
		expect( startErrors( null, {} ) ).toEqual( {
			template: 'Choose a template.',
		} );
		expect(
			startErrors( template(), { start_date: '', title: '' } )
		).toEqual( { start_date: 'Pick a start date.' } );
		expect(
			startErrors( template( { dates: 'none' } ), { start_date: '' } )
		).toEqual( {} );
	} );

	it( 'words the result', () => {
		expect(
			campaignCreatedText( { template: { tasks: 8, skipped: [] } } )
		).toBe( 'Campaign created with 8 tasks' );
		expect( campaignCreatedText( {} ) ).toBe( 'Campaign created' );
		expect( skippedCount( { template: { skipped: [ 1, 2 ] } } ) ).toBe( 2 );
		expect( skippedCount( { template: { skipped: 3 } } ) ).toBe( 3 );
		expect( todayDay( '2026-12-04' ) ).toBe( '2026-12-04' );
		expect( todayDay( '' ) ).toMatch( /^\d{4}-\d{2}-\d{2}$/ );
	} );
} );

describe( 'Dialog host', () => {
	it( 'opens one dialog at a time and tells listeners', () => {
		const host = createHost();
		const listener = jest.fn();
		const watcher = jest.fn();
		host.subscribe( listener );
		const stop = host.onEvent( watcher );
		host.open( 'save', { type: 'task', id: 4 } );
		expect( host.get() ).toMatchObject( {
			kind: 'save',
			props: { type: 'task', id: 4 },
		} );
		host.emit( 'saved', { id: 7 } );
		expect( watcher ).toHaveBeenCalledWith( {
			type: 'saved',
			payload: { id: 7 },
		} );
		stop();
		host.emit( 'saved', {} );
		expect( watcher ).toHaveBeenCalledTimes( 1 );
		host.close();
		expect( host.get() ).toBeNull();
		expect( listener ).toHaveBeenCalledTimes( 2 );
	} );
} );

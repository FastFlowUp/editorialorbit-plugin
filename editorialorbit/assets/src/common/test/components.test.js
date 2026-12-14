/*
 * Domain component logic (M1-T11, M1-T25, M1-T64): quick create, "+ New", ColumnPicker,
 * HealthChip and TaskCard helpers.
 *
 * @covers TC-PLAN-008c (unit part) quick create refuses an empty or over-long title before it asks the server.
 * @covers TC-PLAN-008j (unit part) "Require a campaign" shows "Choose a campaign" on the field.
 * @covers TC-PLAN-030 (unit part) with "Require a campaign" on, quick create refuses an empty campaign before it asks the server.
 * @covers TC-CORE-006g (unit part) "+ New" offers Task, and Campaign and Start from template.
 * @covers TC-CORE-006i (unit part) `N` opens "+ New" outside text fields only.
 */
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
jest.mock(
	'@editorialorbit/ui',
	() => ( { IconPlus: 'plus', IconCalendar: 'calendar', IconCopy: 'copy' } ),
	{ virtual: true }
);
jest.mock( '@editorialorbit/ui/date', () => ( {} ), { virtual: true } );

import {
	toRequest,
	validate,
	serverFieldErrors,
	initialValues,
	campaignRequired,
	campaignOptions,
} from '../components/QuickCreate';
import {
	isNewShortcut,
	newMenuItems,
	createNewItemRegistry,
} from '../components/NewButton';
import {
	columnOrder,
	moveColumn,
	toggleColumn,
} from '../components/ColumnPicker';
import { healthSlug } from '../components/HealthChip';
import { taskStatusSlug, taskStep, cardDate } from '../components/TaskCard';

describe( 'quick create', () => {
	it( 'needs a title of up to 200 characters', () => {
		expect( validate( initialValues() ) ).toHaveProperty( 'title' );
		expect(
			validate( { ...initialValues(), title: 'x'.repeat( 201 ) } )
		).toHaveProperty( 'title' );
		expect(
			validate( { ...initialValues(), title: 'Launch FAQ' } )
		).toEqual( {} );
	} );

	it( 'requires a campaign when the server says so (EO-PLAN-030)', () => {
		const meta = {
			require_campaign: true,
			campaigns: [ { id: 3, title: 'Launch week' } ],
		};
		expect( campaignRequired( meta ) ).toBe( true );
		expect( campaignRequired( { require_campaign: true } ) ).toBe( false );
		expect( campaignRequired( { campaigns: [] } ) ).toBe( false );
		const values = { ...initialValues(), title: 'Launch FAQ' };
		expect( validate( values, { requireCampaign: true } ) ).toEqual( {
			campaign: 'Choose a campaign',
		} );
		expect(
			validate( { ...values, campaign: '3' }, { requireCampaign: true } )
		).toEqual( {} );
		expect( campaignOptions( meta.campaigns, true ) ).toEqual( [
			{ value: '3', label: 'Launch week' },
		] );
		expect( campaignOptions( meta.campaigns, false )[ 0 ] ).toEqual( {
			value: '',
			label: 'No campaign',
		} );
	} );

	it( 'builds the POST /tasks body', () => {
		expect(
			toRequest( {
				...initialValues( { day: '2026-12-10', status: 'draft' } ),
				title: '  Launch FAQ ',
				assignee: '4',
				campaign: '3',
			} )
		).toEqual( {
			title: 'Launch FAQ',
			create_post: true,
			planned_at: '2026-12-10T12:00:00Z',
			planned_all_day: true,
			assignee_id: 4,
			campaign_id: 3,
		} );
		expect(
			toRequest( {
				...initialValues( { create_post: false } ),
				title: 'A',
			} )
		).toEqual( {
			title: 'A',
			create_post: false,
		} );
	} );

	it( 'puts server errors on the fields', () => {
		expect(
			serverFieldErrors( { code: 'eorb_campaign_required' } )
		).toEqual( {
			campaign: 'Choose a campaign',
		} );
		expect(
			serverFieldErrors( {
				code: 'rest_invalid_param',
				data: { params: { assignee_id: 'Nope' } },
			} )
		).toEqual( { assignee: 'Nope' } );
		expect( serverFieldErrors( { code: 'rest_forbidden' } ) ).toBeNull();
	} );
} );

describe( '+ New', () => {
	const openTask = () => {};

	it( 'offers what the user may create', () => {
		const author = newMenuItems( {
			can: { create_tasks: true },
			openTask,
		} );
		expect( author.map( ( item ) => item.id ) ).toEqual( [ 'task' ] );

		const editor = newMenuItems( {
			can: { create_tasks: true, manage_campaigns: true },
			urls: { campaign: '/c', template: '/t' },
			openTask,
		} );
		expect( editor.map( ( item ) => item.id || item ) ).toEqual( [
			'task',
			'campaign',
			'separator',
			'template',
		] );
		expect( newMenuItems( { can: {}, openTask } ) ).toEqual( [] );
	} );

	it( 'takes registered items and lets them replace the template link', () => {
		const registry = createNewItemRegistry();
		registry.registerItem( {
			id: 'template',
			label: 'Start from template…',
			onSelect: () => {},
		} );
		const items = newMenuItems( {
			can: { create_tasks: true, manage_campaigns: true },
			urls: { template: '/t' },
			openTask,
			extra: registry.getItems(),
		} );
		expect(
			items.filter( ( item ) => item.id === 'template' )
		).toHaveLength( 1 );
		expect(
			items.find( ( item ) => item.id === 'template' ).onSelect
		).toBeDefined();
	} );

	it( 'opens with N outside text fields only', () => {
		const press = ( target, extra = {} ) => ( {
			key: 'n',
			target,
			...extra,
		} );
		const field = document.createElement( 'input' );
		document.body.append( field );
		expect( isNewShortcut( press( document.body ) ) ).toBe( true );
		expect( isNewShortcut( press( field ) ) ).toBe( false );
		expect(
			isNewShortcut( press( document.body, { ctrlKey: true } ) )
		).toBe( false );
		expect( isNewShortcut( { key: 'm', target: document.body } ) ).toBe(
			false
		);
		field.remove();
	} );
} );

describe( 'ColumnPicker', () => {
	const columns = [
		{ id: 'title', label: 'Title', locked: true },
		{ id: 'status', label: 'Status' },
		{ id: 'step', label: 'Step' },
		{ id: 'due', label: 'Due' },
	];

	it( 'shows, hides and reorders columns, never the locked one', () => {
		expect(
			toggleColumn( columns, [ 'title', 'status' ], 'due', true )
		).toEqual( [ 'title', 'status', 'due' ] );
		expect(
			toggleColumn( columns, [ 'title', 'status' ], 'status', false )
		).toEqual( [ 'title' ] );
		expect( toggleColumn( columns, [ 'title' ], 'title', false ) ).toEqual(
			[ 'title' ]
		);
		expect( moveColumn( [ 'title', 'status', 'due' ], 'due', -1 ) ).toEqual(
			[ 'title', 'due', 'status' ]
		);
		expect( columnOrder( columns, [ 'title', 'due' ] ) ).toEqual( [
			'title',
			'due',
			'status',
			'step',
		] );
	} );
} );

describe( 'task helpers', () => {
	it( 'shows Needs changes as a status and names the step and person', () => {
		expect(
			taskStatusSlug( { status: 'draft', is_sent_back: true } )
		).toBe( 'needs-changes' );
		expect( taskStatusSlug( { status: 'in-review' } ) ).toBe( 'in-review' );
		expect(
			taskStep( {
				assignee: { id: 4, name: 'Daniel' },
				run: {
					current_step: {
						name: 'Approval',
						assignees: [ { type: 'user', name: 'Priya' } ],
					},
				},
			} )
		).toEqual( {
			step: 'Approval',
			person: { type: 'user', name: 'Priya' },
		} );
		expect(
			cardDate( { due_at: null, planned_at: '2026-12-10T12:00:00Z' } )
		).toBe( '2026-12-10T12:00:00Z' );
		expect( healthSlug( 'at_risk' ) ).toBe( 'at-risk' );
		expect( healthSlug( 'unknown' ) ).toBe( '' );
		expect(
			cardDate( {
				due_at: null,
				planned_at: '2026-12-10T12:00:00Z',
				run: { current_step: { due_at: '2026-12-02T23:59:59Z' } },
			} )
		).toBe( '2026-12-02T23:59:59Z' );
	} );
} );

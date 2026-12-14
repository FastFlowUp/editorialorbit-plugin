/*
 * The Details tab (M1-T71) with stand-ins for Orbit UI.
 *
 * @covers TC-PLAN-034 (unit part) required label type has an asterisk; the field the step
 *         requires is marked "Required at this step".
 * @covers TC-PLAN-034b (unit part) 70 characters typed into a 60 limit: input stops, counter
 *         60 / 60, the saved value has 60.
 * @covers TC-PLAN-034c (unit part) "Add field" lists the hidden optional field and adds it.
 * @covers TC-PLAN-034d (unit part) a settings manager's move saves the shared order
 *         (`PUT /field-order`); a writer's move saves their own (`/me/preferences`).
 * @covers TC-SET-007 (unit part) custom fields show on the Details tab from `GET /fields`
 *         and the task's `fields`.
 * @covers TC-SET-007c (unit part) the counter stops at the limit.
 * @covers TC-WF-020b (unit part) see TC-PLAN-034.
 * R257: a field set to "Show by default" shows while empty and isn't offered under "Add field".
 */
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );
// The featured image (M1-T133) has its own tests in task/featured.
jest.mock( '../../featured/FeaturedImageSection', () => ( {
	FeaturedImageSection: () => null,
} ) );

jest.mock(
	'@editorialorbit/ui',
	() => {
		// eslint-disable-next-line import/no-extraneous-dependencies -- the test renderer's React.
		const { cloneElement } = require( 'react' );
		const toast = { show: jest.fn() };
		return {
			__toast: toast,
			useToast: () => toast,
			useDateAdapter: () => ( {
				timeZone: 'UTC',
				today: () => '2026-12-04',
				toLocalDate: ( iso ) => String( iso ).slice( 0, 10 ),
			} ),
			Badge: ( { children } ) => <em>{ children }</em>,
			Banner: ( { children } ) => <div role="alert">{ children }</div>,
			Button: ( { children, onClick } ) => (
				<button type="button" onClick={ onClick }>
					{ children }
				</button>
			),
			EmptyState: ( { message, action } ) => (
				<div>
					{ message }
					{ action }
				</div>
			),
			Fold: ( { title, summary, children } ) => (
				<section aria-label={ title }>
					<h3>{ title }</h3>
					<p data-testid={ `summary-${ title }` }>{ summary }</p>
					{ children }
				</section>
			),
			FormField: ( { label, error, counter, children } ) => (
				<div>
					<span className="label">{ label }</span>
					{ counter && (
						<span data-testid="counter">
							{ counter.value } / { counter.max }
						</span>
					) }
					{ error && <span role="alert">{ error }</span> }
					{ cloneElement( children, {
						'aria-label':
							typeof label === 'string' ? label : undefined,
					} ) }
				</div>
			),
			Menu: ( { trigger, items } ) => (
				<div>
					{ trigger }
					{ items.map( ( item ) => (
						<button
							type="button"
							key={ item.id }
							onClick={ item.onSelect }
						>
							{ `menu:${ item.label }` }
						</button>
					) ) }
				</div>
			),
			MenuButton: ( { children } ) => (
				<button type="button">{ children }</button>
			),
			Select: ( { value, options, onChange, ...rest } ) => (
				<select
					aria-label={ rest[ 'aria-label' ] }
					value={ value }
					onChange={ ( event ) => onChange( event.target.value ) }
				>
					{ options.map( ( option ) => (
						<option key={ option.value } value={ option.value }>
							{ option.label }
						</option>
					) ) }
				</select>
			),
			Skeleton: () => <span>…</span>,
			Combobox: ( { value } ) => (
				<span>
					{ `combo:${
						Array.isArray( value ) ? value.join( ',' ) : value
					}` }
				</span>
			),
			Checkbox: () => <input type="checkbox" />,
			Textarea: () => <textarea />,
			Input: ( {
				value,
				onChange,
				maxLength,
				onBlur,
				onFocus,
				...rest
			} ) => (
				<input
					aria-label={ rest[ 'aria-label' ] }
					value={ value }
					maxLength={ maxLength }
					onFocus={ onFocus }
					onBlur={ onBlur }
					onChange={ ( event ) => onChange( event.target.value ) }
				/>
			),
		};
	},
	{ virtual: true }
);

jest.mock(
	'@editorialorbit/ui/date',
	() => ( {
		DatePicker: ( { value } ) => <span>{ `date:${ value }` }</span>,
	} ),
	{ virtual: true }
);

// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render, screen } from '@testing-library/react';
import { DetailsTab } from '../DetailsTab';

const labelTypes = [
	{
		slug: 'audience',
		name: 'Audience',
		required: true,
		object_types: [ 'post' ],
	},
];
const filters = {
	label_types: [
		{ slug: 'audience', terms: [ { slug: 'smb', name: 'SMB' } ] },
	],
	campaigns: [ { id: 1, title: 'Launch week', parent_id: null } ],
};
const fields = [
	{
		key: 'target_market',
		label: 'Target market',
		type: 'dropdown',
		choices: [ 'EMEA', 'APAC' ],
		targets: { post_types: [ 'post' ] },
		is_active: true,
		position: 1,
	},
	{
		key: 'tagline',
		label: 'Tagline',
		type: 'text',
		char_limit: 60,
		choices: [],
		targets: { post_types: [ 'post' ] },
		is_active: true,
		position: 2,
	},
	{
		key: 'legal_notes',
		label: 'Legal notes',
		type: 'textarea',
		choices: [],
		targets: { post_types: [ 'post' ] },
		is_active: true,
		position: 3,
	},
];

const task = ( overrides = {} ) => ( {
	id: 21,
	post_type: 'post',
	assignee: { id: 4, name: 'Daniel Okafor' },
	due_at: '2026-12-02T17:00:00+00:00',
	labels: {},
	campaign: null,
	fields: { target_market: null, tagline: 'Ship it', legal_notes: null },
	can: { edit: true },
	run: {
		current_step_id: 9,
		steps: [
			{
				id: 9,
				name: 'Draft',
				is_approval: false,
				required_fields: { labels: [], fields: [ 'target_market' ] },
			},
		],
	},
	...overrides,
} );

function makeApi() {
	return jest.fn( async ( path, options = {} ) => {
		if ( path === '/label-types' ) {
			return labelTypes;
		}
		if ( path === '/tasks/filters' ) {
			return filters;
		}
		if ( path === '/fields' ) {
			return fields;
		}
		if ( path === '/field-order' ) {
			return { order: options.data?.order || [] };
		}
		if ( path === '/tasks/21' ) {
			return {
				...task(),
				fields: { ...task().fields, ...( options.data?.fields || {} ) },
			};
		}
		return {};
	} );
}

const boot = ( extra = {} ) => ( {
	adminUrl: 'http://lumen.test/wp-admin/',
	can: { manage_settings: false },
	task: { prefs: { field_order: [] } },
	...extra,
} );

async function renderTab( props = {} ) {
	const api = props.api || makeApi();
	await act( async () => {
		render(
			<DetailsTab
				task={ props.task || task() }
				boot={ props.boot || boot() }
				api={ api }
			/>
		);
	} );
	return api;
}

const calledWith = ( api, path ) =>
	api.mock.calls.filter( ( [ called ] ) => called === path );

describe( 'DetailsTab', () => {
	beforeEach( () => {
		jest.useFakeTimers();
	} );
	afterEach( () => {
		jest.useRealTimers();
	} );

	it( 'marks required labels and what the step needs', async () => {
		const api = await renderTab();
		expect( calledWith( api, '/fields' ) ).toHaveLength( 1 );
		expect( screen.getByText( 'Labels and custom fields' ) ).toBeTruthy();
		expect(
			screen.getByText( 'Needed at this step · Draft' )
		).toBeTruthy();
		expect( screen.getByText( 'Required at this step' ) ).toBeTruthy();
		expect(
			screen.getByText( 'Required to complete this step' )
		).toBeTruthy();
		// The required label type carries an asterisk.
		expect(
			screen.getByText( 'Audience' ).parentElement.textContent
		).toContain( 'Audience *' );
		expect( screen.getByText( '1 needed at this step' ) ).toBeTruthy();
	} );

	it( 'stops text at its limit and saves it', async () => {
		const api = await renderTab();
		const input = document.querySelector(
			'[data-row="field:tagline"] input'
		);
		fireEvent.focus( input );
		fireEvent.change( input, { target: { value: 'x'.repeat( 70 ) } } );
		expect( input.value ).toHaveLength( 60 );
		expect( screen.getByTestId( 'counter' ).textContent ).toBe( '60 / 60' );
		await act( async () => {
			jest.advanceTimersByTime( 900 );
		} );
		const patch = calledWith( api, '/tasks/21' ).pop();
		expect( patch[ 1 ] ).toEqual( {
			method: 'PATCH',
			data: { fields: { tagline: 'x'.repeat( 60 ) } },
		} );
	} );

	it( 'adds a hidden optional field from "Add field"', async () => {
		await renderTab();
		expect( screen.queryByText( 'Legal notes' ) ).toBeNull();
		await act( async () => {
			fireEvent.click( screen.getByText( 'menu:Legal notes' ) );
		} );
		expect( screen.getByText( 'Legal notes' ) ).toBeTruthy();
		expect( screen.queryByText( 'menu:Legal notes' ) ).toBeNull();
	} );

	it( 'always shows a field set to "Show by default" (R257)', async () => {
		const api = makeApi();
		const base = api.getMockImplementation();
		api.mockImplementation( async ( path, options ) =>
			path === '/fields'
				? fields.map( ( field ) =>
						field.key === 'legal_notes'
							? { ...field, show_by_default: true }
							: field
				  )
				: base( path, options )
		);
		await renderTab( { api } );
		expect(
			document.querySelector( '[data-row="field:legal_notes"]' )
		).toBeTruthy();
		expect( screen.queryByText( 'menu:Legal notes' ) ).toBeNull();
	} );

	it( 'saves the order for everyone when the person manages settings', async () => {
		const api = await renderTab( {
			boot: boot( { can: { manage_settings: true } } ),
		} );
		const handle = screen.getByLabelText(
			'Move Audience, position 1 of 2'
		);
		await act( async () => {
			fireEvent.keyDown( handle, { key: 'ArrowDown' } );
		} );
		const put = calledWith( api, '/field-order' ).find(
			( [ , options ] ) => options?.method === 'PUT'
		);
		expect( put[ 1 ].data ).toEqual( {
			post_type: 'post',
			// The step's row and the hidden one keep their slots.
			order: [
				'field:tagline',
				'field:target_market',
				'label:audience',
				'field:legal_notes',
			],
		} );
		expect(
			screen.getByText( 'Audience moved to position 2 of 2.' )
		).toBeTruthy();
	} );

	it( 'saves a writer’s order for them only', async () => {
		const api = await renderTab();
		const handle = screen.getByLabelText( 'Move Tagline, position 2 of 2' );
		await act( async () => {
			fireEvent.keyDown( handle, { key: 'ArrowUp' } );
		} );
		const mine = calledWith( api, '/me/preferences' ).pop();
		expect( mine[ 1 ].data ).toEqual( {
			task_page: {
				field_order: {
					post: [
						'field:tagline',
						'field:target_market',
						'label:audience',
						'field:legal_notes',
					],
				},
			},
		} );
		expect(
			calledWith( api, '/field-order' ).some(
				( [ , options ] ) => options?.method === 'PUT'
			)
		).toBe( false );
	} );
} );

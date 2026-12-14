/*
 * More › Related tasks (M1-T74, EO-PLAN-037) with stand-ins for Orbit UI.
 *
 * @covers TC-PLAN-037 (unit part) Link task picks the type, then a task; the link is sent as
 *         `{linked_task_id, type}` and the groups show Depends on, Blocks and Related.
 * @covers TC-PLAN-037b (unit part) an open dependency shows "Waiting on TSK-n" as a reminder
 *         (nothing is blocked); the badge reads the same on the board card and the header.
 * @covers TC-PLAN-037c (unit part) a cycle refusal shows beside the picker with the server's
 *         words.
 * @covers TC-PLAN-037d (unit part) an archived linked task shows greyed with "Archived".
 */
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

jest.mock(
	'@editorialorbit/ui',
	() => {
		const toast = { show: jest.fn() };
		return {
			__toast: toast,
			useToast: () => toast,
			statusSlugs: [ 'draft', 'in-review', 'approved', 'published' ],
			Badge: ( { children } ) => <span data-badge="">{ children }</span>,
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
			IconButton: ( { label } ) => (
				<button type="button">{ label }</button>
			),
			IconMore: () => null,
			MenuButton: ( { children } ) => <span>{ children }</span>,
			Menu: ( { trigger, items } ) => (
				<div>
					{ trigger }
					{ items.map( ( item ) => (
						<button
							type="button"
							key={ item.id }
							onClick={ item.onSelect }
						>
							{ item.label }
						</button>
					) ) }
				</div>
			),
			Combobox: ( { onChange } ) => (
				<button type="button" onClick={ () => onChange( '40' ) }>
					choose TSK-40
				</button>
			),
			FormField: ( { label, error, children } ) => (
				<div>
					<span>{ label }</span>
					{ children }
					{ error && <p role="alert">{ error }</p> }
				</div>
			),
			EmptyState: ( { message, action } ) => (
				<div>
					{ message }
					{ action }
				</div>
			),
			List: ( { children } ) => <ul>{ children }</ul>,
			ListGroup: ( { label, children } ) => (
				<li>
					<h3>{ label }</h3>
					<ul>{ children }</ul>
				</li>
			),
			ListItem: ( { title, meta, className, leading } ) => (
				<li className={ className }>
					{ leading }
					{ title }
					{ meta }
				</li>
			),
			Skeleton: () => null,
			StatusPill: ( { status, label } ) => (
				<span>{ label || status }</span>
			),
		};
	},
	{ virtual: true }
);

// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render, screen } from '@testing-library/react';
import { waitingOnText } from '../../../common/components/WaitingOnBadge';
import { RelatedView } from '../RelatedView';
import {
	isInlineLinkError,
	linkedIds,
	normaliseLinks,
	openDependencies,
	pickerQuery,
	taskOptions,
	waitingNotice,
} from '../model';

const item = ( overrides = {} ) => ( {
	link_id: 1,
	type: 'depends_on',
	id: 40,
	ref: 'TSK-40',
	title: 'Launch FAQ',
	status: 'draft',
	status_label: 'Draft',
	page_url: 'admin.php?page=eorb-task&id=40',
	done: false,
	archived: false,
	...overrides,
} );

describe( 'Related model', () => {
	it( 'fills missing groups', () => {
		expect( normaliseLinks( { related: [ item() ] } ) ).toEqual( {
			depends_on: [],
			blocks: [],
			related: [ item() ],
		} );
	} );

	it( 'counts only open, unarchived dependencies as waiting', () => {
		const links = normaliseLinks( {
			depends_on: [
				item(),
				item( { link_id: 2, id: 41, ref: 'TSK-41', done: true } ),
				item( { link_id: 3, id: 42, ref: 'TSK-42', archived: true } ),
			],
		} );
		expect( openDependencies( links ).map( ( row ) => row.ref ) ).toEqual( [
			'TSK-40',
		] );
		expect( waitingNotice( openDependencies( links ) ) ).toContain(
			'nothing is blocked'
		);
		expect( waitingNotice( [] ) ).toBe( '' );
	} );

	it( 'leaves the task itself and linked tasks out of the picker', () => {
		const exclude = linkedIds(
			41,
			normaliseLinks( { related: [ item() ] } )
		);
		const options = taskOptions(
			[
				{ id: 40, ref: 'TSK-40', title: 'A' },
				{ id: 41, ref: 'TSK-41', title: 'B' },
				{ id: 39, ref: 'TSK-39', title: 'C', status_label: 'Draft' },
			],
			exclude
		);
		expect( options ).toEqual( [
			{ value: '39', label: 'TSK-39 · C', hint: 'Draft' },
		] );
	} );

	it( 'searches from two characters, else lists recent tasks', () => {
		expect( pickerQuery( 'T' ) ).not.toHaveProperty( 'search' );
		expect( pickerQuery( ' TSK-40 ' ).search ).toBe( 'TSK-40' );
	} );

	it( 'keeps cycle and duplicate refusals beside the picker', () => {
		expect( isInlineLinkError( { code: 'eorb_link_cycle' } ) ).toBe( true );
		expect( isInlineLinkError( { code: 'eorb_link_exists' } ) ).toBe(
			true
		);
		expect( isInlineLinkError( { code: 'rest_forbidden' } ) ).toBe( false );
	} );

	it( 'words the Waiting on badge like the List column', () => {
		expect( waitingOnText( [ { ref: 'TSK-40' } ] ) ).toBe(
			'Waiting on TSK-40'
		);
		expect(
			waitingOnText( [ { ref: 'TSK-40' }, { ref: 'TSK-41' } ] )
		).toBe( 'Waiting on TSK-40 +1' );
		expect( waitingOnText( [] ) ).toBe( '' );
	} );
} );

describe( 'RelatedView', () => {
	const flush = () => act( () => Promise.resolve() );

	const setup = ( links, extra = {} ) => {
		const api = jest.fn( ( path, options = {} ) => {
			if ( path === '/tasks/41/links' && ! options.method ) {
				return Promise.resolve( links );
			}
			if ( extra[ options.method ] ) {
				return extra[ options.method ]( path, options );
			}
			return Promise.resolve( {} );
		} );
		const onChanged = jest.fn();
		render(
			<RelatedView
				taskId={ 41 }
				task={ { id: 41, can: { edit: true } } }
				api={ api }
				onBack={ jest.fn() }
				onChanged={ onChanged }
			/>
		);
		return { api, onChanged };
	};

	it( 'groups links by type with the archived one greyed', async () => {
		setup( {
			depends_on: [ item() ],
			blocks: [
				item( { link_id: 2, id: 42, ref: 'TSK-42', type: 'blocks' } ),
			],
			related: [
				item( {
					link_id: 3,
					id: 43,
					ref: 'TSK-43',
					type: 'related',
					archived: true,
				} ),
			],
		} );
		await flush();
		expect(
			screen.getByText( 'Depends on · this task waits for these' )
		).toBeTruthy();
		expect(
			screen.getByText( 'Blocks · these wait for this task' )
		).toBeTruthy();
		expect(
			screen.getByRole( 'heading', { name: 'Related' } )
		).toBeTruthy();
		expect( screen.getByText( 'Archived' ) ).toBeTruthy();
		expect(
			document.querySelector( '.is-archived' ).textContent
		).toContain( 'TSK-43' );
		expect( screen.getByRole( 'status' ).textContent ).toContain(
			'Waiting on TSK-40'
		);
	} );

	it( 'adds a Depends on link and refreshes the task', async () => {
		const { api, onChanged } = setup(
			{},
			{
				POST: () => Promise.resolve( item() ),
			}
		);
		await flush();
		expect( screen.getByText( 'No linked tasks.' ) ).toBeTruthy();
		fireEvent.click( screen.getByText( 'Depends on' ) );
		fireEvent.click( screen.getByText( 'choose TSK-40' ) );
		await act( async () => {
			fireEvent.click( screen.getByText( 'Link' ) );
		} );
		expect( api ).toHaveBeenCalledWith( '/tasks/41/links', {
			method: 'POST',
			data: { linked_task_id: 40, type: 'depends_on' },
		} );
		expect( onChanged ).toHaveBeenCalled();
	} );

	it( 'shows a cycle refusal beside the picker', async () => {
		setup(
			{},
			{
				POST: () =>
					Promise.reject( {
						code: 'eorb_link_cycle',
						message:
							'That would make the tasks depend on each other.',
						data: { status: 400 },
					} ),
			}
		);
		await flush();
		fireEvent.click( screen.getByText( 'Depends on' ) );
		fireEvent.click( screen.getByText( 'choose TSK-40' ) );
		await act( async () => {
			fireEvent.click( screen.getByText( 'Link' ) );
		} );
		expect( screen.getByRole( 'alert' ).textContent ).toBe(
			'That would make the tasks depend on each other.'
		);
	} );
} );

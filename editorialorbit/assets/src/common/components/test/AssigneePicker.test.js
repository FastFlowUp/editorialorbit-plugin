/*
 * AssigneePicker (M1-T61): person, team or "Task author" on Orbit UI's Combobox.
 *
 * @covers TC-SET-016d (unit part) the picker offers people, teams and "Task author" and
 *         hands back `{type, value}` assignees as `eorb_steps.assignees` stores them.
 * @covers TC-SET-016 (unit part) team members are chosen from `GET /users?search=`.
 */
// Bundled as the `wp-api-fetch` script handle; not installed for Jest.
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

// A stand-in Combobox that exposes what the picker passes to it.
jest.mock(
	'@editorialorbit/ui',
	() => {
		const combobox = { props: null };
		return {
			__combobox: combobox,
			Combobox: ( props ) => {
				combobox.props = props;
				return (
					<input
						aria-label="picker"
						onInput={ props.onInput }
						data-value={ JSON.stringify( props.value ) }
					/>
				);
			},
		};
	},
	{ virtual: true }
);

// A dev dependency of the workspace root, shared by every package's tests.
// eslint-disable-next-line import/no-extraneous-dependencies
import { act, fireEvent, render } from '@testing-library/react';
import { __combobox as combobox } from '@editorialorbit/ui';
import {
	AssigneePicker,
	assigneeKey,
	knownOption,
	mergeOptions,
	parseAssigneeKey,
	personOption,
	teamOption,
	usersPath,
} from '../AssigneePicker';

const flush = () => act( () => Promise.resolve() );

describe( 'assignee keys', () => {
	it( 'round-trips people, teams and the task author', () => {
		expect( assigneeKey( { type: 'user', value: 12 } ) ).toBe( 'user:12' );
		expect( assigneeKey( { type: 'team', value: '3' } ) ).toBe( 'team:3' );
		expect( assigneeKey( { type: 'author' } ) ).toBe( 'author' );
		expect( assigneeKey( { type: 'role', value: 'editor' } ) ).toBe( '' );
		expect( assigneeKey( { type: 'user', value: 0 } ) ).toBe( '' );
		expect( assigneeKey( null ) ).toBe( '' );

		expect( parseAssigneeKey( 'user:12' ) ).toEqual( {
			type: 'user',
			value: 12,
		} );
		expect( parseAssigneeKey( 'team:3' ) ).toEqual( {
			type: 'team',
			value: 3,
		} );
		expect( parseAssigneeKey( 'author' ) ).toEqual( { type: 'author' } );
		expect( parseAssigneeKey( 'nope' ) ).toBeNull();
	} );

	it( 'ignores known entries without a name', () => {
		expect( knownOption( { type: 'user', value: 5 } ) ).toBeNull();
		expect(
			knownOption( { type: 'user', value: 5, label: 'Priya' } )
		).toMatchObject( {
			value: 'user:5',
			label: 'Priya',
		} );
		expect( knownOption( { type: 'author' } ) ).toMatchObject( {
			value: 'author',
		} );
	} );

	it( 'builds the users search path with its filters', () => {
		expect( usersPath( 'pri', undefined, null ) ).toBe(
			'/users?search=pri&per_page=20'
		);
		expect( usersPath( 'pri', 'approve', 41 ) ).toBe(
			'/users?search=pri&per_page=20&can=approve&task_id=41'
		);
	} );
} );

describe( 'mergeOptions', () => {
	const teams = [ teamOption( { id: 3, name: 'Legal', member_count: 2 } ) ];
	const people = [ personOption( { id: 5, name: 'Priya' } ) ];

	it( 'lists Task author, teams, then people, once each', () => {
		const options = mergeOptions( {
			kinds: [ 'user', 'team', 'author' ],
			teams,
			people: [ ...people, ...people ],
			known: [ personOption( { id: 5, name: 'Priya' } ) ],
		} );
		expect( options.map( ( option ) => option.value ) ).toEqual( [
			'author',
			'team:3',
			'user:5',
		] );
		expect( options[ 1 ] ).toMatchObject( {
			kind: 'team',
			group: 'Teams',
			hint: '2 people',
		} );
		expect( options[ 2 ] ).toMatchObject( {
			kind: 'person',
			group: 'People',
		} );
	} );

	it( 'keeps only the allowed kinds and drops excluded keys', () => {
		expect(
			mergeOptions( {
				kinds: [ 'user', 'team' ],
				teams,
				people,
				known: [],
				exclude: [ 'team:3' ],
			} ).map( ( option ) => option.value )
		).toEqual( [ 'user:5' ] );
		expect(
			mergeOptions( {
				kinds: [ 'user' ],
				teams,
				people,
				known: [],
			} ).map( ( option ) => option.value )
		).toEqual( [ 'user:5' ] );
	} );
} );

describe( 'AssigneePicker', () => {
	it( 'offers teams and Task author and hands back an assignee', async () => {
		const fetcher = jest.fn( ( path ) =>
			Promise.resolve(
				path.startsWith( '/teams' )
					? [ { id: 3, name: 'Legal', member_count: 2 } ]
					: []
			)
		);
		const onChange = jest.fn();
		render(
			<AssigneePicker
				value={ { type: 'team', value: 3 } }
				onChange={ onChange }
				fetcher={ fetcher }
			/>
		);
		await flush();

		expect( fetcher ).toHaveBeenCalledWith( '/teams?per_page=100' );
		expect( combobox.props.variant ).toBe( 'people' );
		expect( combobox.props.value ).toBe( 'team:3' );
		expect(
			combobox.props.options.map( ( option ) => option.label )
		).toEqual( [ 'Task author', 'Legal' ] );

		act( () => combobox.props.onChange( 'author' ) );
		expect( onChange ).toHaveBeenLastCalledWith( { type: 'author' } );
	} );

	it( 'searches people once someone types, keeping chosen names', async () => {
		const fetcher = jest.fn( () =>
			Promise.resolve( [ { id: 5, name: 'Priya Shah' } ] )
		);
		const onChange = jest.fn();
		const { getByLabelText } = render(
			<AssigneePicker
				multiple
				kinds={ [ 'user' ] }
				value={ [ { type: 'user', value: 9 } ] }
				known={ [ { type: 'user', value: 9, label: 'Sam' } ] }
				onChange={ onChange }
				fetcher={ fetcher }
				can="approve"
			/>
		);
		// Before typing: a plain list, so chosen people show their names.
		expect( fetcher ).not.toHaveBeenCalled();
		expect( combobox.props.value ).toEqual( [ 'user:9' ] );
		expect( combobox.props.options ).toEqual( [
			expect.objectContaining( { value: 'user:9', label: 'Sam' } ),
		] );

		fireEvent.input( getByLabelText( 'picker' ), {
			target: { value: 'p' },
		} );
		const load = combobox.props.options;
		expect( typeof load ).toBe( 'function' );

		// One character: no request, the plain list filtered by name.
		expect( await load( 's' ) ).toEqual( [
			expect.objectContaining( { value: 'user:9' } ),
		] );
		expect( await load( 'x' ) ).toEqual( [] );
		expect( fetcher ).not.toHaveBeenCalled();

		// Two or more: the server's matches as they are (it also matches login names).
		let found;
		await act( async () => {
			found = await load( 'approver' );
		} );
		expect( fetcher ).toHaveBeenCalledWith(
			'/users?search=approver&per_page=20&can=approve'
		);
		expect( found.map( ( option ) => option.value ) ).toEqual( [
			'user:5',
		] );

		act( () => combobox.props.onChange( [ 'user:9', 'user:5' ] ) );
		expect( onChange ).toHaveBeenLastCalledWith( [
			{ type: 'user', value: 9 },
			{ type: 'user', value: 5 },
		] );
	} );
} );

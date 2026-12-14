/*
 * Task page More menu seam (M1-T110): add-ons add items such as the "Save as template…"
 * (SCR-PLAN-15), before or after the page mounts.
 *
 * @covers TC-PLAN-029 (unit part) the task page More menu can hold Save as template.
 */
import {
	createMoreItemRegistry,
	moreItemRegistry,
	moreItemsFor,
} from '../more-items';

afterEach( () => {
	delete window.editorialOrbit;
} );

it( 'registers, replaces and removes items', () => {
	const registry = createMoreItemRegistry();
	const listener = jest.fn();
	registry.subscribe( listener );
	expect( registry.registerMoreItem( { id: 'x' } ) ).toBe( false );
	registry.registerMoreItem( { id: 'a', label: 'A', onSelect: jest.fn() } );
	registry.registerMoreItem( { id: 'a', label: 'B', onSelect: jest.fn() } );
	expect( registry.getItems().map( ( item ) => item.label ) ).toEqual( [
		'B',
	] );
	registry.unregisterMoreItem( 'a' );
	expect( registry.getItems() ).toEqual( [] );
	expect( listener ).toHaveBeenCalledTimes( 3 );
} );

it( 'picks up items queued before the page script ran', () => {
	const onSelect = jest.fn();
	window.editorialOrbit = {
		taskPage: {
			queue: [ { id: 'save-template', label: 'Save', onSelect } ],
		},
	};
	const registry = moreItemRegistry();
	expect( registry.getItems() ).toHaveLength( 1 );
	expect( window.editorialOrbit.taskPage.queue ).toBeUndefined();
	expect( moreItemRegistry() ).toBe( registry );
} );

it( 'gives Menu entries for the task, leaving out items that do not apply', () => {
	const onSelect = jest.fn();
	const items = [
		{ id: 'a', label: 'A', onSelect },
		{ id: 'b', label: 'B', onSelect, available: () => false },
		{
			id: 'c',
			label: 'C',
			onSelect,
			available: () => {
				throw new Error( 'broken' );
			},
		},
	];
	expect( moreItemsFor( items, null ) ).toEqual( [] );
	const entries = moreItemsFor( items, { id: 5 } );
	expect( entries.map( ( entry ) => entry.id ) ).toEqual( [ 'a' ] );
	entries[ 0 ].onSelect();
	expect( onSelect ).toHaveBeenCalledWith( { id: 5 } );
} );

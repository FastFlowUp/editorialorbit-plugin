/*
 * Settings shell and Modules section logic (M1-T16, M1-T22).
 *
 * @covers TC-SET-001 (unit part) only changed keys are sent, locked keys never; `&tab=` is
 *         read with the old keys redirected and section URLs keep only `page` and `tab`.
 * @covers TC-SET-008 (unit part) modules sort into the SCR-SET-04 groups; turning a module off
 *         lists the dependants that are on; Undo reverses `added` and `removed`.
 * @covers TC-CORE-003 (unit part) the confirm list comes from the dependants that turn off.
 */
// Bundled as the `wp-api-fetch` script handle; not installed for Jest.
jest.mock( '@wordpress/api-fetch', () => jest.fn(), { virtual: true } );

import {
	changedKeys,
	isEqual,
	pick,
	tabFromSearch,
	urlForTab,
} from '../form-utils';
import {
	dependantsTurningOff,
	groupModules,
	namesOf,
	reverseChange,
} from '../sections/modules-utils';
import {
	notificationRows,
	switchNotification,
} from '../sections/notification-labels';
import { createTabRegistry } from '../registry';
import { fieldErrors } from '../api';

const module = ( key, extra = {} ) => ( {
	key,
	name: key.toUpperCase(),
	tier: 'free',
	enabled: true,
	effective: true,
	depends: [],
	dependants: [],
	requires: null,
	locked_reason: null,
	...extra,
} );

describe( 'form-utils', () => {
	it( 'compares JSON values deeply', () => {
		expect(
			isEqual( { a: [ 1, { b: 2 } ] }, { a: [ 1, { b: 2 } ] } )
		).toBe( true );
		expect( isEqual( { a: [ 1 ] }, { a: [ 2 ] } ) ).toBe( false );
		expect( isEqual( [], {} ) ).toBe( false );
	} );

	it( 'sends only changed keys and never locked ones', () => {
		const saved = { a: 1, b: { x: true }, c: false };
		const values = { a: 2, b: { x: true }, c: true };
		const keys = changedKeys( values, saved, {
			c: 'EORB_DELETE_DATA_ON_UNINSTALL',
		} );
		expect( keys ).toEqual( [ 'a' ] );
		expect( pick( values, keys ) ).toEqual( { a: 2 } );
	} );

	it( 'reads the tab and redirects old keys', () => {
		const redirects = { workflows: 'steps', metadata: 'fields' };
		expect(
			tabFromSearch( '?page=eorb-settings&tab=workflows', redirects )
		).toBe( 'steps' );
		expect( tabFromSearch( '?page=eorb-settings', redirects ) ).toBe( '' );
	} );

	it( 'builds section URLs with page and tab only', () => {
		expect(
			urlForTab(
				'http://x.test/wp-admin/admin.php?page=eorb-settings&tab=steps&workflow=3',
				'modules'
			)
		).toBe(
			'http://x.test/wp-admin/admin.php?page=eorb-settings&tab=modules'
		);
	} );
} );

describe( 'fieldErrors()', () => {
	it( 'reads data.params of a 400', () => {
		expect(
			fieldErrors( {
				code: 'rest_invalid_param',
				data: { status: 400, params: { email_reply_to: 'Bad' } },
			} )
		).toEqual( { email_reply_to: 'Bad' } );
		expect( fieldErrors( { code: 'x', data: {} } ) ).toBeNull();
	} );
} );

describe( 'modules-utils', () => {
	const modules = [
		module( 'plan', { dependants: [ 'workflows', 'briefs', 'plan_pro' ] } ),
		module( 'workflows', {
			depends: [ 'plan' ],
			dependants: [ 'briefs' ],
		} ),
		module( 'briefs', {
			depends: [ 'plan', 'workflows' ],
			enabled: false,
		} ),
		module( 'plan_pro', { enabled: false } ),
		module( 'library' ),
		module( 'custom_addon' ),
	];

	it( 'groups modules as SCR-SET-04 does, unknown ones last', () => {
		const groups = groupModules( modules );
		expect( groups.map( ( group ) => group.key ) ).toEqual( [
			'plan',
			'content',
			'more',
		] );
		expect( groups[ 0 ].items.map( ( item ) => item.key ) ).toEqual( [
			'plan',
			'workflows',
			'briefs',
			'plan_pro',
		] );
		expect( groups[ 2 ].items[ 0 ].key ).toBe( 'custom_addon' );
	} );

	it( 'lists the dependants that are on', () => {
		expect( dependantsTurningOff( modules[ 0 ], modules ) ).toEqual( [
			'workflows',
		] );
		expect( dependantsTurningOff( modules[ 4 ], modules ) ).toEqual( [] );
	} );

	it( 'reverses a change for Undo', () => {
		expect(
			reverseChange( {
				added: [ 'plan', 'briefs' ],
				removed: [ 'feeds' ],
			} )
		).toEqual( { plan: false, briefs: false, feeds: true } );
	} );

	it( 'names modules', () => {
		expect( namesOf( [ 'plan', 'nope' ], modules ) ).toBe( 'PLAN, nope' );
	} );
} );

describe( 'notification rows', () => {
	const value = {
		assigned: { in_app: true, email: true },
		changes_requested: { in_app: true, email: true },
		sent_back: { in_app: true, email: true },
		gate_overridden: { in_app: true, email: true },
	};

	it( 'folds sent_back into the changes row and locks the gate email', () => {
		const rows = notificationRows( value );
		expect( rows.map( ( row ) => row.key ) ).toEqual( [
			'assigned',
			'changes_requested',
			'gate_overridden',
		] );
		expect( rows[ 1 ].keys ).toEqual( [
			'changes_requested',
			'sent_back',
		] );
		expect( rows[ 2 ].emailLocked ).toBe( true );
	} );

	it( 'switches every event of a row', () => {
		const next = switchNotification(
			value,
			[ 'changes_requested', 'sent_back' ],
			'email',
			false
		);
		expect( next.changes_requested ).toEqual( {
			in_app: true,
			email: false,
		} );
		expect( next.sent_back.email ).toBe( false );
		expect( value.sent_back.email ).toBe( true );
	} );
} );

describe( 'registerTab()', () => {
	it( 'registers valid sections and notifies', () => {
		const registry = createTabRegistry();
		const listener = jest.fn();
		registry.subscribe( listener );
		const Section = () => null;
		expect(
			registry.registerTab( {
				name: 'license',
				title: 'License',
				component: Section,
			} )
		).toBe( true );
		expect( registry.getTab( 'license' ).component ).toBe( Section );
		expect( listener ).toHaveBeenCalledTimes( 1 );
		expect( registry.getVersion() ).toBe( 1 );
	} );

	it( 'refuses a section without a valid name or component', () => {
		const registry = createTabRegistry();
		const warn = jest
			.spyOn( console, 'warn' )
			.mockImplementation( () => {} );
		expect(
			registry.registerTab( { name: 'Bad Name', component: () => null } )
		).toBe( false );
		expect( registry.registerTab( { name: 'ok' } ) ).toBe( false );
		expect( warn ).toHaveBeenCalled();
		warn.mockRestore();
	} );
} );

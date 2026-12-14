/*
 * The task page URL (M1-T70, R44, R48).
 *
 * @covers TC-PLAN-033b (unit part) `tab` and `rail` round-trip through the URL.
 */
import {
	briefLink,
	normalizeRail,
	normalizeTab,
	readTaskUrl,
	taskUrl,
	withoutBriefEdit,
} from '../url';

describe( 'task page URL', () => {
	it( 'reads id, tab and rail', () => {
		expect(
			readTaskUrl( '?page=eorb-task&id=41&tab=publish&rail=files' )
		).toEqual( { id: 41, tab: 'publish', rail: 'files' } );
	} );

	it( 'defaults to Write and Steps, and id 0 when missing', () => {
		expect( readTaskUrl( '?page=eorb-task' ) ).toEqual( {
			id: 0,
			tab: 'write',
			rail: 'steps',
		} );
		expect( readTaskUrl( '?id=abc&tab=nope&rail=nope' ) ).toEqual( {
			id: 0,
			tab: 'write',
			rail: 'steps',
		} );
	} );

	it( 'reads the names older links use', () => {
		expect( normalizeTab( 'content' ) ).toBe( 'write' );
		expect( normalizeTab( 'fields' ) ).toBe( 'details' );
		expect( normalizeTab( 'publishing' ) ).toBe( 'publish' );
		expect( normalizeRail( 'workflow' ) ).toBe( 'steps' );
		expect( normalizeRail( 'attachments' ) ).toBe( 'files' );
		expect( readTaskUrl( '?id=3&view=history' ).tab ).toBe( 'history' );
	} );

	it( 'opens Version history from SCR-WF-06 links and drops its value elsewhere', () => {
		expect( readTaskUrl( '?id=3&view=history&versions=13..14' ).tab ).toBe(
			'versions'
		);
		expect( readTaskUrl( '?id=3&tab=versions' ).tab ).toBe( 'versions' );
		expect( readTaskUrl( '?id=3&tab=write&versions=1..2' ).tab ).toBe(
			'write'
		);
		const next = taskUrl(
			'http://x.test/wp-admin/admin.php?page=eorb-task&id=9&tab=versions&versions=1..2',
			{ tab: 'write', rail: 'steps' }
		);
		expect( new URL( next ).searchParams.has( 'versions' ) ).toBe( false );
	} );

	it( 'accepts add-on tab keys the page was given', () => {
		expect( normalizeTab( 'sites', [ 'write', 'sites' ] ) ).toBe( 'sites' );
	} );

	it( 'writes tab and rail and drops the retired view', () => {
		const next = taskUrl(
			'http://x.test/wp-admin/admin.php?page=eorb-task&id=9&view=history',
			{ tab: 'history', rail: 'comments' }
		);
		const params = new URL( next ).searchParams;
		expect( params.get( 'id' ) ).toBe( '9' );
		expect( params.get( 'tab' ) ).toBe( 'history' );
		expect( params.get( 'rail' ) ).toBe( 'comments' );
		expect( params.has( 'view' ) ).toBe( false );
	} );
} );

describe( 'Brief links (SCR-BRF-01, SCR-BRF-02)', () => {
	it( 'reads rail=brief and brief=edit', () => {
		expect(
			briefLink( '?page=eorb-task&id=9&tab=write&rail=brief' )
		).toEqual( {
			open: true,
			edit: false,
		} );
		expect( briefLink( '?id=9&brief=edit' ) ).toEqual( {
			open: true,
			edit: true,
		} );
		expect( briefLink( '?id=9&rail=comments' ) ).toEqual( {
			open: false,
			edit: false,
		} );
		// The right panel stays on its default.
		expect( readTaskUrl( '?id=9&rail=brief' ).rail ).toBe( 'steps' );
	} );

	it( 'drops the one-time brief=edit', () => {
		expect(
			withoutBriefEdit(
				'https://example.com/wp-admin/admin.php?page=eorb-task&id=9&rail=brief&brief=edit'
			)
		).toBe(
			'https://example.com/wp-admin/admin.php?page=eorb-task&id=9&rail=brief'
		);
	} );
} );

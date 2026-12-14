/*
 * Settings › Single sign-on helpers (SCR-SSO-01, SCR-SSO-02).
 *
 * @covers TC-SSO-004  (unit part) values to copy use the preset's words (Okta: "Audience URI
 *         (SP Entity ID)", "Single sign-on URL").
 * @covers TC-SSO-001f (unit part) a connection that never passed a test can't be switched on:
 *         "Test sign-in first".
 * @covers TC-SSO-006d (unit part) a rule newly mapped to Administrator needs the confirmation.
 * @covers TC-SSO-007  (unit part) the Require single sign-on confirmation lists what changes;
 *         the switch waits for an emergency admin and a provider that's on.
 */
import {
	ago,
	attributeRows,
	cleanRules,
	copyRows,
	expiringCertificate,
	fingerprintText,
	maskedKey,
	moveItem,
	newAdminGroups,
	normalizeConnection,
	parseDomains,
	parseTarget,
	protocolsFor,
	readContext,
	readView,
	requireBlocked,
	requireConfirmLines,
	statusChip,
	targetValue,
	testChecklist,
	testReport,
	turnOnBlocked,
	viewUrl,
	wouldSentence,
	refusedStreak,
} from '../sso-utils';

const okta = {
	key: 'okta',
	name: 'Okta',
	protocols: [ 'saml', 'oidc' ],
	labels: {
		entity_id: 'Audience URI (SP Entity ID)',
		acs_url: 'Single sign-on URL',
		slo_url: 'Single Logout URL',
		redirect_uri: 'Sign-in redirect URIs',
		logout_uri: 'Sign-out redirect URIs',
	},
};

describe( 'readContext', () => {
	it( 'has safe defaults', () => {
		const context = readContext( undefined );
		expect( context.disabledByConstant ).toBe( false );
		expect( context.presets ).toEqual( [] );
		expect( context.network.allowSiteOverride ).toBe( true );
	} );

	it( 'reads the wp-config lock (TC-SSO-008e)', () => {
		expect(
			readContext( { disabledByConstant: true } ).disabledByConstant
		).toBe( true );
	} );
} );

describe( 'readView and viewUrl', () => {
	it( 'routes the four views', () => {
		expect( readView( '?page=eorb-settings&tab=sso' ).name ).toBe( 'list' );
		expect( readView( '?action=setup&step=3&connection=4' ) ).toEqual( {
			name: 'setup',
			step: 3,
			connection: 4,
			section: '',
		} );
		expect( readView( '?action=setup&step=9' ).step ).toBe( 5 );
		expect( readView( '?connection=7' ).name ).toBe( 'connection' );
		expect(
			readView( '?view=provisioning&connection=7&section=log' )
		).toEqual( {
			name: 'provisioning',
			step: 0,
			connection: 7,
			section: 'log',
		} );
		expect(
			readView( '?view=provisioning&connection=7&section=nope' ).section
		).toBe( 'people' );
	} );

	it( 'keeps page and tab only', () => {
		expect(
			viewUrl(
				{ action: 'setup', step: 2, connection: 5 },
				'http://x/wp-admin/admin.php?page=eorb-settings&tab=sso&connection=9'
			)
		).toBe(
			'/wp-admin/admin.php?page=eorb-settings&tab=sso&action=setup&step=2&connection=5'
		);
	} );
} );

describe( 'copyRows', () => {
	const sp = {
		entity_id: 'https://lumen.com/eorb-sso/okta',
		acs_url: 'https://lumen.com/wp-login.php?action=eorb_saml_acs',
		slo_url: 'https://lumen.com/wp-login.php?action=eorb_saml_sls',
	};

	it( 'uses Okta’s names for SAML', () => {
		const rows = copyRows( okta, 'saml', sp );
		expect( rows.map( ( r ) => r.label ) ).toEqual( [
			'Audience URI (SP Entity ID)',
			'Single sign-on URL',
			'Single Logout URL',
		] );
		expect( rows[ 1 ].hint ).toBe(
			'In Okta this is called Single sign-on URL.'
		);
		expect( rows[ 0 ].value ).toBe( sp.entity_id );
	} );

	it( 'shows our words for a generic provider and OIDC addresses', () => {
		const rows = copyRows( null, 'oidc', {
			redirect_uri: 'r',
			post_logout_redirect_uri: 'l',
		} );
		expect( rows.map( ( r ) => r.label ) ).toEqual( [
			'Redirect address',
			'Sign-out redirect address',
		] );
		expect( rows.every( ( r ) => r.hint === '' ) ).toBe( true );
	} );
} );

describe( 'protocolsFor', () => {
	it( 'locks Google Workspace to SAML (TC-SSO-004b)', () => {
		expect(
			protocolsFor( { key: 'google', protocols: [ 'saml' ] } )
		).toEqual( [ 'saml' ] );
	} );
} );

describe( 'switching on', () => {
	it( 'needs a passing test (TC-SSO-001f)', () => {
		expect( turnOnBlocked( { status: 'draft' } ) ).toBe(
			'Test sign-in first'
		);
		expect( turnOnBlocked( { status: 'tested' } ) ).toBe( '' );
		expect( statusChip( 'draft' ).label ).toBe( 'Not tested yet' );
		expect( statusChip( 'active' ).label ).toBe( 'On' );
	} );

	it( 'Require single sign-on waits for an emergency admin and an active provider', () => {
		const context = readContext( {} );
		expect( requireBlocked( {}, {}, [], context ) ).toBe(
			'Choose an emergency admin first'
		);
		expect(
			requireBlocked(
				{ emergency_admin_id: 3 },
				{ emergency_admin_id: 0 },
				[ { status: 'active' } ],
				context
			)
		).toMatch( /Save the emergency admin first/ );
		expect(
			requireBlocked(
				{ emergency_admin_id: 3 },
				{ emergency_admin_id: 3 },
				[ { status: 'tested' } ],
				context
			)
		).toBe( 'Test sign-in first' );
		expect(
			requireBlocked(
				{ emergency_admin_id: 3 },
				{ emergency_admin_id: 3 },
				[ { status: 'active' } ],
				context
			)
		).toBe( '' );
		expect(
			requireBlocked(
				{ emergency_admin_id: 3 },
				{ emergency_admin_id: 3 },
				[ { status: 'active' } ],
				readContext( { disabledByConstant: true } )
			)
		).toMatch( /wp-config/ );
	} );

	it( 'lists what changes (TC-SSO-007)', () => {
		const lines = requireConfirmLines( {
			providerLabel: 'Lumen Okta',
			adminName: 'Sam Rivera',
		} );
		expect( lines ).toEqual( [
			'Everyone signs in with Lumen Okta from now on.',
			'People can’t sign in with a password, reset a password or use app passwords.',
			'Everyone who is signed in with a password now is signed out.',
			'Sam Rivera can still use a password at the emergency sign-in.',
		] );
	} );
} );

describe( 'group rules', () => {
	it( 'asks only for groups newly mapped to Administrator (TC-SSO-006d)', () => {
		const saved = [ { group: 'it-admins', role: 'administrator' } ];
		expect(
			newAdminGroups(
				[
					{ group: 'IT-Admins', role: 'administrator' },
					{ group: 'x', role: 'administrator' },
					{ group: 'y', role: 'editor' },
					{ group: '', role: 'administrator' },
				],
				saved
			)
		).toEqual( [ 'x' ] );
	} );

	it( 'moves rows and cleans them', () => {
		expect( moveItem( [ 'a', 'b', 'c' ], 0, 2 ) ).toEqual( [
			'b',
			'c',
			'a',
		] );
		expect( moveItem( [ 'a', 'b' ], 0, 5 ) ).toEqual( [ 'a', 'b' ] );
		expect(
			cleanRules( [
				{ group: ' g ', role: 'editor', team_ids: [ '2', 0 ] },
				{ group: '', role: 'editor' },
			] )
		).toEqual( [ { group: 'g', role: 'editor', team_ids: [ 2 ] } ] );
	} );

	it( 'parses domains', () => {
		expect(
			parseDomains( 'Lumen.com, @lumen.co.uk ; bad lumen.com' )
		).toEqual( [ 'lumen.com', 'lumen.co.uk' ] );
	} );
} );

describe( 'normalizeConnection', () => {
	it( 'reads nested and flat shapes; secrets only as set/last4', () => {
		const c = normalizeConnection( {
			id: '4',
			protocol: 'oidc',
			oidc: {
				issuer: 'https://idp',
				client_id: 'abc',
				client_secret: { set: true, last4: 'x9z1' },
			},
			sp: undefined,
			rp: { redirect_uri: 'r' },
		} );
		expect( c.id ).toBe( 4 );
		expect( c.oidc.client_secret ).toEqual( { set: true, last4: 'x9z1' } );
		expect( c.endpoints.redirect_uri ).toBe( 'r' );
		expect( c.default_role ).toBe( 'contributor' );

		const flat = normalizeConnection( {
			idp_entity_id: 'e',
			idp_sso_url: 's',
			default_role: '',
		} );
		expect( flat.idp.entity_id ).toBe( 'e' );
		expect( flat.default_role ).toBe( '' );
	} );
} );

describe( 'certificates', () => {
	it( 'finds one expiring within 30 days', () => {
		const now = Date.parse( '2026-12-01T00:00:00Z' );
		expect(
			expiringCertificate(
				[
					{ status: 'in_use', not_after: '2027-06-01T00:00:00Z' },
					{ status: 'next', not_after: '2026-12-20T00:00:00Z' },
				],
				now
			).not_after
		).toBe( '2026-12-20T00:00:00Z' );
		expect(
			expiringCertificate(
				[ { status: 'in_use', not_after: '2028-01-01' } ],
				now
			)
		).toBeNull();
	} );

	it( 'shortens fingerprints', () => {
		expect( fingerprintText( 'ab'.repeat( 32 ) ) ).toBe(
			'AB:AB:AB:AB…AB:AB:AB:AB'
		);
		expect( fingerprintText( 'abcd', true ) ).toBe( 'AB:CD' );
	} );
} );

describe( 'test sign-in result', () => {
	const result = {
		passed: false,
		checks: [
			{
				key: 'answered',
				ok: true,
				label: 'Provider answered',
				detail: '',
			},
			{
				key: 'groups',
				ok: false,
				label: 'Groups received',
				detail: '',
				fix: 'In Okta, add a Group Attribute Statement named groups.',
			},
		],
		attributes: { email: [ 'priya@lumen.com' ] },
		would: {
			action: 'create',
			name: 'Priya Shah',
			role_name: 'Approver',
			teams: [ 'Approvers' ],
		},
	};

	it( 'turns checks into checklist rows with the fix', () => {
		const rows = testChecklist( result );
		expect( rows[ 0 ].status ).toBe( 'done' );
		expect( rows[ 1 ].status ).toBe( 'blocking' );
		expect( rows[ 1 ].description ).toContain(
			'Group Attribute Statement'
		);
	} );

	it( 'says what would happen', () => {
		expect( wouldSentence( result.would ) ).toBe(
			'Priya Shah would get an account as Approver in Approvers.'
		);
		expect(
			wouldSentence( {
				action: 'link',
				name: 'Maya Chen',
				user_login: 'maya',
			} )
		).toBe( 'Maya Chen would be linked to the existing user maya.' );
	} );

	it( 'copies a report without anything but the result (TC-SSO-015d)', () => {
		const report = testReport( result, {
			name: 'Lumen Okta',
			protocol: 'saml',
		} );
		expect( report ).toContain( '✕ Groups received' );
		expect( report ).toContain( 'What would happen' );
		expect( report ).not.toMatch( /BEGIN|eyJ|<saml/ );
		expect( attributeRows( result.attributes ) ).toEqual( [
			{ name: 'email', values: [ 'priya@lumen.com' ] },
		] );
	} );
} );

describe( 'provisioning', () => {
	it( 'shows keys masked (TC-SSO-016)', () => {
		expect( maskedKey( 'a91c' ) ).toBe( 'eorb_scim_••••a91c' );
	} );

	it( 'round-trips where work goes', () => {
		expect( targetValue( { type: 'team', id: 4 } ) ).toBe( 'team:4' );
		expect( parseTarget( 'user:12' ) ).toEqual( { type: 'user', id: 12 } );
		expect( parseTarget( '' ) ).toBeNull();
	} );

	it( 'says how long ago', () => {
		const now = Date.parse( '2026-12-06T10:00:00Z' );
		expect( ago( '2026-12-06T09:48:00Z', now ) ).toBe( '12 min ago' );
		expect( ago( '2026-12-04T10:00:00Z', now ) ).toBe( '2 days ago' );
		expect( ago( null, now ) ).toBe( '' );
	} );

	it( 'warns only when the last 20 changes were all refused', () => {
		const refused = Array.from( { length: 20 }, () => ( {
			result: 'refused',
		} ) );
		expect( refusedStreak( refused ) ).toBe( true );
		expect(
			refusedStreak( [ ...refused.slice( 0, 19 ), { result: 'failed' } ] )
		).toBe( true );
		expect( refusedStreak( refused.slice( 0, 19 ) ) ).toBe( false );
		expect(
			refusedStreak( [ { result: 'done' }, ...refused.slice( 1 ) ] )
		).toBe( false );
		expect( refusedStreak( null ) ).toBe( false );
	} );
} );

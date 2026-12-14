/**
 * Pure helpers for Settings › Single sign-on (SCR-SSO-01, SCR-SSO-02).
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * The context the server printed (`window.eorbSsoSettings`), with defaults.
 *
 * @param {Object} [raw] What the server printed.
 * @return {Object} Context.
 */
export function readContext( raw ) {
	const source = raw && typeof raw === 'object' ? raw : {};
	const network =
		source.network && typeof source.network === 'object'
			? source.network
			: {};
	const list = ( value ) => ( Array.isArray( value ) ? value : [] );

	return {
		presets: list( source.presets ),
		disabledByConstant: source.disabledByConstant === true,
		networkAdmin: source.networkAdmin === true,
		network: {
			multisite: network.multisite === true,
			usesNetwork: network.usesNetwork === true,
			networkConnection: network.networkConnection || null,
			allowSiteOverride: network.allowSiteOverride !== false,
		},
		roles: list( source.roles ),
		teams: list( source.teams ),
		administrators: list( source.administrators ),
		workOwners: list( source.workOwners ),
		currentUserId: Number( source.currentUserId ) || 0,
		scimBaseUrl: String( source.scimBaseUrl || '' ),
		siteName: String( source.siteName || '' ),
	};
}

/**
 * The view the URL asks for.
 *
 * @param {string} search `location.search`.
 * @return {{name: string, step: number, connection: number, section: string}} View.
 */
export function readView( search ) {
	const params = new URLSearchParams( search || '' );
	const connection = parseInt( params.get( 'connection' ) || '', 10 ) || 0;
	if ( params.get( 'action' ) === 'setup' ) {
		const step = parseInt( params.get( 'step' ) || '1', 10 );
		return {
			name: 'setup',
			step: Math.min( 5, Math.max( 1, step || 1 ) ),
			connection,
			section: '',
		};
	}
	if ( params.get( 'view' ) === 'provisioning' && connection ) {
		const section = params.get( 'section' );
		return {
			name: 'provisioning',
			step: 0,
			connection,
			section: [ 'people', 'groups', 'log' ].includes( section )
				? section
				: 'people',
		};
	}
	if ( connection ) {
		return { name: 'connection', step: 0, connection, section: '' };
	}
	return { name: 'list', step: 0, connection: 0, section: '' };
}

/**
 * A URL on this tab with view parameters (keeps `page` and `tab`).
 *
 * @param {Object} view   `{action?, step?, connection?, view?, section?}`.
 * @param {string} [base] Current URL.
 * @return {string} The URL.
 */
export function viewUrl( view, base ) {
	const url = new URL(
		base || ( typeof window !== 'undefined' ? window.location.href : '' ),
		'http://localhost'
	);
	const keep = new URLSearchParams();
	keep.set( 'page', url.searchParams.get( 'page' ) || 'eorb-settings' );
	keep.set( 'tab', 'sso' );
	for ( const [ key, value ] of Object.entries( view || {} ) ) {
		if ( value !== undefined && value !== null && value !== '' ) {
			keep.set( key, String( value ) );
		}
	}
	return `${ url.pathname }?${ keep.toString() }`;
}

/**
 * A preset by key.
 *
 * @param {Array}  presets Presets.
 * @param {string} key     Key.
 * @return {Object|null} Preset.
 */
export function findPreset( presets, key ) {
	return ( presets || [] ).find( ( preset ) => preset.key === key ) || null;
}

/**
 * Protocols a preset offers.
 *
 * @param {Object|null} preset Preset.
 * @return {string[]} `saml`, `oidc`.
 */
export function protocolsFor( preset ) {
	const list = Array.isArray( preset?.protocols ) ? preset.protocols : [];
	return list.length ? list : [ 'saml', 'oidc' ];
}

/**
 * Short provider name for sentences ("Okta", "your provider").
 *
 * @param {Object|null} preset Preset.
 * @return {string} Name.
 */
export function providerName( preset ) {
	if ( ! preset || /^generic_/.test( preset.key ) ) {
		return __( 'your provider', 'editorialorbit' );
	}
	return preset.name;
}

/**
 * The values to copy into the provider (step 2), with the preset's own names.
 *
 * @param {Object|null} preset    Preset.
 * @param {string}      protocol  `saml` or `oidc`.
 * @param {Object}      endpoints `sp` or `rp` block from the connection.
 * @return {Array<{key: string, label: string, value: string, hint: string}>} Rows.
 */
export function copyRows( preset, protocol, endpoints ) {
	const labels = preset?.labels || {};
	const name = providerName( preset );
	const ours = {
		entity_id: __( 'Entity ID', 'editorialorbit' ),
		acs_url: __( 'Sign-in address', 'editorialorbit' ),
		slo_url: __( 'Sign-out address', 'editorialorbit' ),
		redirect_uri: __( 'Redirect address', 'editorialorbit' ),
		logout_uri: __( 'Sign-out redirect address', 'editorialorbit' ),
	};
	const source = endpoints || {};
	const keys =
		protocol === 'oidc'
			? [
					[ 'redirect_uri', source.redirect_uri ],
					[ 'logout_uri', source.post_logout_redirect_uri ],
			  ]
			: [
					[ 'entity_id', source.entity_id ],
					[ 'acs_url', source.acs_url ],
					[ 'slo_url', source.slo_url ],
			  ];

	return keys.map( ( [ key, value ] ) => {
		const theirs = labels[ key ];
		const hint =
			theirs &&
			theirs !== ours[ key ] &&
			preset &&
			! /^generic_/.test( preset.key )
				? sprintf(
						/* translators: 1: provider name, e.g. "Okta"; 2: the provider's own name for the value. */
						__( 'In %1$s this is called %2$s.', 'editorialorbit' ),
						name,
						theirs
				  )
				: '';
		return {
			key,
			label: theirs || ours[ key ],
			value: String( value || '' ),
			hint,
		};
	} );
}

/**
 * Status chip words and colour for a connection.
 *
 * @param {string} status `draft`, `tested`, `active`, `off`.
 * @return {{label: string, color: string}} Chip.
 */
export function statusChip( status ) {
	switch ( status ) {
		case 'active':
			return { label: __( 'On', 'editorialorbit' ), color: '#1F7A4D' };
		case 'tested':
			return {
				label: __( 'Tested', 'editorialorbit' ),
				color: '#2F5BD3',
			};
		case 'off':
			return { label: __( 'Off', 'editorialorbit' ), color: '#6B7280' };
		default:
			return {
				label: __( 'Not tested yet', 'editorialorbit' ),
				color: '#B45309',
			};
	}
}

/**
 * Why a connection can't be switched on, or ''.
 *
 * @param {Object} connection Connection.
 * @return {string} Reason.
 */
export function turnOnBlocked( connection ) {
	if ( ! connection ) {
		return __( 'Save the provider first.', 'editorialorbit' );
	}
	if ( [ 'tested', 'active', 'off' ].includes( connection.status ) ) {
		return '';
	}
	return __( 'Test sign-in first', 'editorialorbit' );
}

/**
 * Why Require single sign-on can't be switched on, or ''.
 *
 * @param {Object} values      Form values.
 * @param {Object} saved       Saved values.
 * @param {Array}  connections Connections.
 * @param {Object} context     Context.
 * @return {string} Reason.
 */
export function requireBlocked( values, saved, connections, context ) {
	if ( context?.disabledByConstant ) {
		return __(
			'Single sign-on is turned off in wp-config.php.',
			'editorialorbit'
		);
	}
	if ( ! Number( values?.emergency_admin_id ) ) {
		return __( 'Choose an emergency admin first', 'editorialorbit' );
	}
	if (
		Number( values?.emergency_admin_id ) !==
		Number( saved?.emergency_admin_id )
	) {
		return __(
			'Save the emergency admin first, then switch this on.',
			'editorialorbit'
		);
	}
	const usable =
		( connections || [] ).some( ( c ) => c.status === 'active' ) ||
		Boolean( context?.network?.usesNetwork );
	if ( ! usable ) {
		return __( 'Test sign-in first', 'editorialorbit' );
	}
	return '';
}

/**
 * The confirmation text for Require single sign-on (EO-SSO-007).
 *
 * @param {Object} options
 * @param {string} options.providerLabel Connection name ("Lumen Okta").
 * @param {string} options.adminName     Emergency admin's name.
 * @return {string[]} Sentences.
 */
export function requireConfirmLines( { providerLabel, adminName } ) {
	return [
		sprintf(
			/* translators: %s: sign-in provider name. */
			__( 'Everyone signs in with %s from now on.', 'editorialorbit' ),
			providerLabel || __( 'your sign-in provider', 'editorialorbit' )
		),
		__(
			'People can’t sign in with a password, reset a password or use app passwords.',
			'editorialorbit'
		),
		__(
			'Everyone who is signed in with a password now is signed out.',
			'editorialorbit'
		),
		sprintf(
			/* translators: %s: the emergency admin's name. */
			__(
				'%s can still use a password at the emergency sign-in.',
				'editorialorbit'
			),
			adminName || __( 'The emergency admin', 'editorialorbit' )
		),
	];
}

/**
 * Whether saving these rules needs the Administrator confirmation (EO-SSO-006): a rule maps to
 * Administrator that wasn't there when the rules were loaded.
 *
 * @param {Array} rules Rules now.
 * @param {Array} saved Rules as loaded.
 * @return {string[]} Groups newly mapped to Administrator.
 */
export function newAdminGroups( rules, saved ) {
	const before = new Set(
		( saved || [] )
			.filter( ( rule ) => rule.role === 'administrator' )
			.map( ( rule ) => String( rule.group ).toLowerCase() )
	);
	return ( rules || [] )
		.filter(
			( rule ) =>
				rule.role === 'administrator' &&
				String( rule.group ).trim() !== '' &&
				! before.has( String( rule.group ).toLowerCase() )
		)
		.map( ( rule ) => rule.group );
}

/**
 * Move one item in a list.
 *
 * @param {Array}  list Items.
 * @param {number} from Index.
 * @param {number} to   New index.
 * @return {Array} New list.
 */
export function moveItem( list, from, to ) {
	const items = [ ...( list || [] ) ];
	if (
		from < 0 ||
		from >= items.length ||
		to < 0 ||
		to >= items.length ||
		from === to
	) {
		return items;
	}
	const [ item ] = items.splice( from, 1 );
	items.splice( to, 0, item );
	return items;
}

/**
 * Clean rules for saving.
 *
 * @param {Array} rules Rules.
 * @return {Array<{group: string, role: string, team_ids: number[]}>} Rules.
 */
export function cleanRules( rules ) {
	return ( rules || [] )
		.map( ( rule ) => ( {
			group: String( rule.group || '' ).trim(),
			role: String( rule.role || '' ),
			team_ids: ( rule.team_ids || [] )
				.map( Number )
				.filter( ( id ) => id > 0 ),
		} ) )
		.filter( ( rule ) => rule.group !== '' );
}

/**
 * Split typed domains into a clean list.
 *
 * @param {string} text Domains separated by commas, spaces or lines.
 * @return {string[]} Domains.
 */
export function parseDomains( text ) {
	return [
		...new Set(
			String( text || '' )
				.split( /[\s,;]+/ )
				.map( ( d ) => d.trim().toLowerCase().replace( /^@/, '' ) )
				.filter( ( d ) => /^[a-z0-9.-]+\.[a-z]{2,}$/.test( d ) )
		),
	];
}

/**
 * A connection from the REST API in one shape (nested or flat columns).
 *
 * @param {Object} raw Connection.
 * @return {Object} Connection.
 */
export function normalizeConnection( raw ) {
	const c = raw && typeof raw === 'object' ? raw : {};
	const idp = c.idp || {};
	const oidc = c.oidc || {};
	const secret = oidc.client_secret || c.oidc_client_secret || {};
	return {
		...c,
		id: Number( c.id ) || 0,
		status: c.status || 'draft',
		protocol: c.protocol || 'saml',
		preset: c.preset || 'generic_saml',
		idp: {
			entity_id: idp.entity_id ?? c.idp_entity_id ?? '',
			sso_url: idp.sso_url ?? c.idp_sso_url ?? '',
			slo_url: idp.slo_url ?? c.idp_slo_url ?? '',
		},
		oidc: {
			issuer:
				oidc.issuer ??
				( c.protocol === 'oidc' ? c.idp_entity_id : '' ) ??
				'',
			client_id: oidc.client_id ?? c.oidc_client_id ?? '',
			client_secret:
				secret && typeof secret === 'object'
					? { set: Boolean( secret.set ), last4: secret.last4 || '' }
					: { set: false, last4: '' },
			scopes: oidc.scopes ?? c.oidc_scopes ?? 'openid email profile',
			token_auth: oidc.token_auth ?? c.options?.token_auth ?? '',
			config: oidc.config ?? c.oidc_config ?? null,
		},
		options: c.options || {},
		attribute_map: c.attribute_map || {},
		group_rules: Array.isArray( c.group_rules ) ? c.group_rules : [],
		allowed_domains: Array.isArray( c.allowed_domains )
			? c.allowed_domains
			: [],
		jit_enabled: c.jit_enabled !== false && c.jit_enabled !== 0,
		sync_roles: c.sync_roles !== false && c.sync_roles !== 0,
		scim_enabled: c.scim_enabled === true || c.scim_enabled === 1,
		default_role:
			c.default_role === undefined || c.default_role === null
				? 'contributor'
				: String( c.default_role ),
		certificates: Array.isArray( c.certificates ) ? c.certificates : [],
		endpoints: c.sp || c.rp || {},
		people: Number( c.people ) || 0,
	};
}

/**
 * A date as "3 Mar 2029".
 *
 * @param {string|null} iso ISO date.
 * @return {string} Text.
 */
export function shortDate( iso ) {
	if ( ! iso ) {
		return '';
	}
	const date = new Date( String( iso ).replace( ' ', 'T' ) );
	if ( Number.isNaN( date.getTime() ) ) {
		return '';
	}
	return date.toLocaleDateString( undefined, {
		day: 'numeric',
		month: 'short',
		year: 'numeric',
	} );
}

/**
 * "3 min ago", "2 h ago", "4 days ago".
 *
 * @param {string|null} iso   ISO date.
 * @param {number}      [now] Now in ms.
 * @return {string} Text, or '' when unknown.
 */
export function ago( iso, now = Date.now() ) {
	if ( ! iso ) {
		return '';
	}
	const at = new Date( String( iso ).replace( ' ', 'T' ) ).getTime();
	if ( Number.isNaN( at ) ) {
		return '';
	}
	const minutes = Math.max( 0, Math.round( ( now - at ) / 60000 ) );
	if ( minutes < 1 ) {
		return __( 'just now', 'editorialorbit' );
	}
	if ( minutes < 60 ) {
		/* translators: %d: minutes. */
		return sprintf( __( '%d min ago', 'editorialorbit' ), minutes );
	}
	const hours = Math.round( minutes / 60 );
	if ( hours < 24 ) {
		/* translators: %d: hours. */
		return sprintf( __( '%d h ago', 'editorialorbit' ), hours );
	}
	const days = Math.round( hours / 24 );
	return sprintf(
		/* translators: %d: days. */
		_n( '%d day ago', '%d days ago', days, 'editorialorbit' ),
		days
	);
}

/**
 * Days until a date (negative when past), or null.
 *
 * @param {string|null} iso   ISO date.
 * @param {number}      [now] Now in ms.
 * @return {number|null} Days.
 */
export function daysUntil( iso, now = Date.now() ) {
	if ( ! iso ) {
		return null;
	}
	const at = new Date( String( iso ).replace( ' ', 'T' ) ).getTime();
	return Number.isNaN( at ) ? null : Math.floor( ( at - now ) / 86400000 );
}

/**
 * The provider certificate expiring soonest within 30 days, or null.
 *
 * @param {Array}  certificates Certificates.
 * @param {number} [now]        Now in ms.
 * @return {Object|null} Certificate.
 */
export function expiringCertificate( certificates, now = Date.now() ) {
	const soon = ( certificates || [] )
		.filter( ( cert ) => cert.status !== 'expired' )
		.map( ( cert ) => ( { cert, days: daysUntil( cert.not_after, now ) } ) )
		.filter( ( row ) => row.days !== null && row.days <= 30 )
		.sort( ( a, b ) => a.days - b.days );
	return soon.length ? soon[ 0 ].cert : null;
}

/**
 * A fingerprint shown in groups of two (`AB:CD:…`), shortened.
 *
 * @param {string}  fingerprint Hex.
 * @param {boolean} [full]      Whole value.
 * @return {string} Text.
 */
export function fingerprintText( fingerprint, full = false ) {
	const hex = String( fingerprint || '' )
		.replace( /[^a-f0-9]/gi, '' )
		.toUpperCase();
	const pairs = hex.match( /.{1,2}/g ) || [];
	return full || pairs.length <= 8
		? pairs.join( ':' )
		: `${ pairs.slice( 0, 4 ).join( ':' ) }…${ pairs
				.slice( -4 )
				.join( ':' ) }`;
}

/**
 * Checklist rows for a test result.
 *
 * @param {Object} result Test result.
 * @return {Array<{id: string, label: string, description: string, status: string}>} Rows.
 */
export function testChecklist( result ) {
	return ( result?.checks || [] ).map( ( check, index ) => ( {
		id: `${ check.key || 'check' }-${ index }`,
		label: check.label || check.key,
		description: check.ok
			? String( check.detail || '' )
			: [ check.detail, check.fix ].filter( Boolean ).join( ' ' ),
		status: check.ok ? 'done' : 'blocking',
	} ) );
}

/**
 * "What would happen" in one sentence (EO-SSO-015).
 *
 * @param {Object|null} would     `{action, reason, name, user_login, role_name, teams[]}`.
 * @param {Function}    [message] Reason → sentence.
 * @return {string} Sentence.
 */
export function wouldSentence( would, message ) {
	if ( ! would ) {
		return '';
	}
	const name = would.name || __( 'This person', 'editorialorbit' );
	const teams = ( would.teams || [] ).join( ', ' );
	const role = would.role_name || __( 'no role', 'editorialorbit' );
	switch ( would.action ) {
		case 'create':
			return teams
				? sprintf(
						/* translators: 1: person's name, 2: role, 3: team names. */
						__(
							'%1$s would get an account as %2$s in %3$s.',
							'editorialorbit'
						),
						name,
						role,
						teams
				  )
				: sprintf(
						/* translators: 1: person's name, 2: role. */
						__(
							'%1$s would get an account as %2$s.',
							'editorialorbit'
						),
						name,
						role
				  );
		case 'link':
			return sprintf(
				/* translators: 1: person's name, 2: WordPress username. */
				__(
					'%1$s would be linked to the existing user %2$s.',
					'editorialorbit'
				),
				name,
				would.user_login || ''
			);
		case 'existing':
			return would.emergency
				? sprintf(
						/* translators: 1: person's name. */
						__(
							'%1$s would sign in. As the emergency admin, their role doesn’t change.',
							'editorialorbit'
						),
						name
				  )
				: sprintf(
						/* translators: 1: person's name, 2: role. */
						__( '%1$s would sign in as %2$s.', 'editorialorbit' ),
						name,
						role
				  );
		default:
			return sprintf(
				/* translators: 1: person's name, 2: why. */
				__( '%1$s couldn’t sign in: %2$s', 'editorialorbit' ),
				name,
				message ? message( would.reason ) : would.reason || ''
			);
	}
}

/**
 * Plain text report for Copy report (no secrets: only what the result holds).
 *
 * @param {Object} result     Test result.
 * @param {Object} connection Connection.
 * @return {string} Report.
 */
export function testReport( result, connection ) {
	const lines = [
		`${ __( 'Test sign-in', 'editorialorbit' ) }: ${
			connection?.name || ''
		} (${ ( connection?.protocol || '' ).toUpperCase() })`,
		`${ __( 'Result', 'editorialorbit' ) }: ${
			result?.passed
				? __( 'Passed', 'editorialorbit' )
				: __( 'Didn’t pass', 'editorialorbit' )
		}`,
		'',
	];
	for ( const check of result?.checks || [] ) {
		lines.push(
			`${ check.ok ? '✓' : '✕' } ${ check.label || check.key }${
				check.detail ? ` — ${ check.detail }` : ''
			}`
		);
		if ( ! check.ok && check.fix ) {
			lines.push( `  ${ check.fix }` );
		}
	}
	const would = wouldSentence( result?.would );
	if ( would ) {
		lines.push(
			'',
			`${ __( 'What would happen', 'editorialorbit' ) }: ${ would }`
		);
	}
	return lines.join( '\n' );
}

/**
 * Attributes from a test result as `[{name, values[]}]` (accepts an object map too).
 *
 * @param {Array|Object} attributes Attributes.
 * @return {Array<{name: string, values: string[]}>} Rows.
 */
export function attributeRows( attributes ) {
	if ( Array.isArray( attributes ) ) {
		return attributes.map( ( row ) => ( {
			name: String( row.name ),
			values: ( row.values || [] ).map( String ),
		} ) );
	}
	return Object.entries( attributes || {} ).map( ( [ name, values ] ) => ( {
		name,
		values: ( Array.isArray( values ) ? values : [ values ] ).map( String ),
	} ) );
}

/**
 * A provisioning key shown masked: `eorb_scim_••••a91c`.
 *
 * @param {string} last4 Last 4 characters.
 * @return {string} Text.
 */
export function maskedKey( last4 ) {
	return `eorb_scim_••••${ last4 || '' }`;
}

/**
 * Result chip words for a provisioning log row.
 *
 * @param {string} result `done`, `refused`, `failed`.
 * @return {{label: string, color: string}} Chip.
 */
export function resultChip( result ) {
	switch ( result ) {
		case 'done':
			return { label: __( 'Done', 'editorialorbit' ), color: '#1F7A4D' };
		case 'refused':
			return {
				label: __( 'Refused', 'editorialorbit' ),
				color: '#B42318',
			};
		default:
			return {
				label: __( 'Couldn’t apply', 'editorialorbit' ),
				color: '#B45309',
			};
	}
}

/**
 * How many recent changes must all be refused before SCR-SSO-02 warns (EO-SSO-016).
 */
export const REFUSED_STREAK = 20;

/**
 * Whether the provider's last {@link REFUSED_STREAK} changes were all refused or couldn't
 * apply: the amber "last 20 changes were refused" notice on SCR-SSO-02.
 *
 * @param {Array|null} rows Recent changes, newest first.
 * @return {boolean} Show the notice.
 */
export function refusedStreak( rows ) {
	if ( ! Array.isArray( rows ) || rows.length < REFUSED_STREAK ) {
		return false;
	}
	return rows
		.slice( 0, REFUSED_STREAK )
		.every( ( row ) => row && row.result !== 'done' );
}

/**
 * "Added by" words for a person.
 *
 * @param {string} source `sso`, `scim`, `manual`.
 * @return {string} Words.
 */
export function sourceWords( source ) {
	switch ( source ) {
		case 'scim':
			return __( 'Automatic account updates', 'editorialorbit' );
		case 'manual':
			return __( 'By hand', 'editorialorbit' );
		default:
			return __( 'First sign-in', 'editorialorbit' );
	}
}

/**
 * Where open work goes, as a picker value (`user:3`, `team:2`, '').
 *
 * @param {Object|null} target `{type, id}`.
 * @return {string} Value.
 */
export function targetValue( target ) {
	return target && target.type && target.id
		? `${ target.type }:${ target.id }`
		: '';
}

/**
 * The picker value back as `{type, id}` or null.
 *
 * @param {string} value Value.
 * @return {Object|null} Target.
 */
export function parseTarget( value ) {
	const match = /^(user|team):(\d+)$/.exec( String( value || '' ) );
	return match ? { type: match[ 1 ], id: Number( match[ 2 ] ) } : null;
}

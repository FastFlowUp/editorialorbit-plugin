/**
 * Pure helpers for Settings › Sign-in (SCR-AUTH-07), kept apart so they can be tested
 * without React.
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * The context the server prints (`window.eorbSignInSettings`, SignInSettingsScreen), with
 * safe defaults when it's missing.
 *
 * @param {Object|undefined} raw The printed object.
 * @return {{moduleOn: boolean, disabledByConstant: boolean, isEnterprise: boolean, notices: Object<string, string>, lockoutHandledBy: string|null, siteName: string, trustedProxies: boolean}} Context.
 */
export function readContext( raw ) {
	const value = raw && typeof raw === 'object' ? raw : {};
	const notices =
		value.notices && typeof value.notices === 'object' ? value.notices : {};
	const list = ( item ) => ( Array.isArray( item ) ? item : [] );

	return {
		moduleOn: value.moduleOn !== false,
		disabledByConstant: value.disabledByConstant === true,
		isEnterprise: value.isEnterprise === true,
		notices,
		lockoutHandledBy:
			typeof value.lockoutHandledBy === 'string'
				? value.lockoutHandledBy
				: null,
		siteName: typeof value.siteName === 'string' ? value.siteName : '',
		trustedProxies: value.trustedProxies === true,
		// M5 (module `sign_in`): providers, domains, two-step, emergency admin.
		m5: value.m5 === true,
		redirectUri:
			typeof value.redirectUri === 'string' ? value.redirectUri : '',
		roles: list( value.roles ),
		administrators: list( value.administrators ),
		twoStepHandledBy:
			typeof value.twoStepHandledBy === 'string'
				? value.twoStepHandledBy
				: null,
		twoStepCounts:
			value.twoStepCounts && typeof value.twoStepCounts === 'object'
				? value.twoStepCounts
				: {},
		socialHandledBy:
			typeof value.socialHandledBy === 'string'
				? value.socialHandledBy
				: null,
		emergencyLost: value.emergencyLost === true,
		cloudBroker:
			value.cloudBroker && typeof value.cloudBroker === 'object'
				? value.cloudBroker
				: { available: false, status: 'not_connected' },
		usersUrl: typeof value.usersUrl === 'string' ? value.usersUrl : '',
		guides:
			value.guides && typeof value.guides === 'object'
				? value.guides
				: {},
		webmail: list( value.webmail ),
		secretConstants:
			value.secretConstants && typeof value.secretConstants === 'object'
				? value.secretConstants
				: {},
	};
}

/**
 * The rows of **Ways to sign in**: key, name, one line, tier and whether this site has it.
 *
 * @param {{isEnterprise: boolean}} context Tiers.
 * @return {Array<{key: string, name: string, description: string, tier: string, available: boolean}>} Rows.
 */
export function methodRows( context ) {
	return [
		{
			key: 'password',
			name: __( 'Email and password', 'editorialorbit' ),
			description: __(
				'People sign in with their WordPress password.',
				'editorialorbit'
			),
			tier: 'free',
			available: true,
		},
		{
			key: 'google',
			name: __( 'Continue with Google', 'editorialorbit' ),
			description: __( 'Company Google accounts.', 'editorialorbit' ),
			tier: 'free',
			available: true,
		},
		{
			key: 'microsoft',
			name: __( 'Continue with Microsoft', 'editorialorbit' ),
			description: __(
				'Work or school Microsoft accounts.',
				'editorialorbit'
			),
			tier: 'free',
			available: true,
		},
		{
			key: 'sign_in_link',
			name: __( 'Email me a sign-in link', 'editorialorbit' ),
			description: __(
				'A link that works once, for 15 minutes.',
				'editorialorbit'
			),
			tier: 'free',
			available: true,
		},
		{
			key: 'sso',
			name: __( 'Sign in with SSO', 'editorialorbit' ),
			description: __(
				'Your company’s sign-in provider.',
				'editorialorbit'
			),
			tier: 'enterprise',
			available: context.isEnterprise,
		},
	];
}

/**
 * Whether Email and password may be switched off: another way on and an emergency admin
 * chosen (EO-AUTH-009). Never in Free.
 *
 * @param {Object} values Current values.
 * @return {boolean} Whether the switch can move.
 */
export function canTurnOffPassword( values ) {
	// Another way to sign in on, and an emergency admin chosen (EO-AUTH-009).
	const otherOn = [ 'google', 'microsoft', 'sign_in_link' ].some(
		( key ) => values[ `methods.${ key }` ] === true
	);
	return otherOn && Number( values.emergency_admin_id || 0 ) > 0;
}

/**
 * A lock's time as the site's clock shows it (hours and minutes; the date when it isn't today).
 *
 * @param {string} iso ISO 8601 time.
 * @param {Date}   now Now (tests).
 * @return {string} Text.
 */
export function lockTime( iso, now = new Date() ) {
	const date = new Date( iso );
	if ( Number.isNaN( date.getTime() ) ) {
		return '';
	}
	const time = date.toLocaleTimeString( undefined, {
		hour: '2-digit',
		minute: '2-digit',
	} );
	if ( date.toDateString() === now.toDateString() ) {
		return time;
	}
	return sprintf(
		/* translators: 1: date, 2: time. */
		__( '%1$s, %2$s', 'editorialorbit' ),
		date.toLocaleDateString( undefined, {
			month: 'short',
			day: 'numeric',
		} ),
		time
	);
}

/**
 * What a lock covers, in words.
 *
 * @param {{scope: string}} lock A lock.
 * @return {string} "One account from one address" or "All accounts from this address".
 */
export function lockScope( lock ) {
	return lock && lock.scope === 'ip'
		? __( 'All accounts from this address', 'editorialorbit' )
		: __( 'One account from this address', 'editorialorbit' );
}

/**
 * A whole number from an input, or the text as typed so the server can say what's wrong.
 *
 * @param {string} text Typed value.
 * @return {number|string} Value to store.
 */
export function toInt( text ) {
	return /^\d+$/.test( String( text ).trim() ) ? parseInt( text, 10 ) : text;
}

/**
 * Whether a provider has what it needs to be switched on: a client ID and a secret (saved,
 * typed, or from wp-config), and Microsoft's tenant ID for **Only our organisation**.
 *
 * @param {string}  provider    `google` or `microsoft`.
 * @param {Object}  values      Form values.
 * @param {Object}  secrets     `{ 'google.client_secret': {set} }` from GET /settings/auth.
 * @param {boolean} hasConstant The secret comes from wp-config.
 * @return {boolean} Ready.
 */
export function providerReady( provider, values, secrets, hasConstant ) {
	const id = String( values[ `${ provider }.client_id` ] || '' ).trim();
	const typed = String( values[ `${ provider }.client_secret` ] || '' );
	const saved = Boolean( secrets?.[ `${ provider }.client_secret` ]?.set );
	if ( ! id || ! ( typed || saved || hasConstant ) ) {
		return false;
	}
	if (
		provider === 'microsoft' &&
		values[ 'microsoft.audience' ] === 'tenant' &&
		! String( values[ 'microsoft.tenant_id' ] || '' ).trim()
	) {
		return false;
	}
	return true;
}

/**
 * Whether a client ID looks right: Google `….apps.googleusercontent.com`, Microsoft a GUID.
 *
 * @param {string} provider `google` or `microsoft`.
 * @param {string} id       Client ID.
 * @return {boolean} Looks right (or is empty).
 */
export function clientIdLooksRight( provider, id ) {
	const value = String( id || '' ).trim();
	if ( ! value ) {
		return true;
	}
	return provider === 'google'
		? /^[A-Za-z0-9._-]+\.apps\.googleusercontent\.com$/.test( value )
		: /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i.test(
				value
		  );
}

/**
 * Domains as people type them: lower case, no spaces, `*.` kept, duplicates removed.
 *
 * @param {string|string[]} input Typed domains.
 * @return {string[]} Domains.
 */
export function cleanDomains( input ) {
	const items = Array.isArray( input )
		? input
		: String( input || '' ).split( /[\s,]+/ );
	const out = [];
	for ( const item of items ) {
		const value = String( item || '' )
			.trim()
			.toLowerCase()
			.replace( /^@/, '' );
		if ( value && ! out.includes( value ) ) {
			out.push( value );
		}
	}
	return out;
}

/**
 * Webmail domains newly added (they need "Allow anyway").
 *
 * @param {string[]} domains Domains now.
 * @param {string[]} saved   Domains saved.
 * @param {string[]} webmail Webmail list.
 * @return {string[]} New webmail domains.
 */
export function newWebmail( domains, saved, webmail ) {
	return ( domains || [] ).filter(
		( domain ) =>
			( webmail || [] ).includes( domain ) &&
			! ( saved || [] ).includes( domain )
	);
}

/**
 * "12 of 15 Editors have it on".
 *
 * @param {{total: number, on: number}|undefined} count Count.
 * @param {string}                                name  Role name.
 * @return {string} Text, or '' with nobody in the role.
 */
export function twoStepCountText( count, name ) {
	if ( ! count || ! count.total ) {
		return '';
	}
	return sprintf(
		/* translators: 1: people with two-step on, 2: people in the role, 3: role name. */
		__( '%1$d of %2$d %3$s have it on', 'editorialorbit' ),
		count.on,
		count.total,
		name
	);
}

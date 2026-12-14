/**
 * Plain helpers for Settings › EditorialOrbit Cloud (SCR-CLD-06): what each row says,
 * kept out of the component so they're tested without a DOM.
 */
import { __, _n, sprintf } from '@wordpress/i18n';

export const ACCOUNT_URL = 'https://editorialorbit.com/account';
export const PLANS_URL = 'https://editorialorbit.com/account/plans';
export const HELP_URL =
	'https://editorialorbit.com/docs/go/eorb-settings.cloud';
export const TERMS_URL = 'https://editorialorbit.com/legal/terms';
export const PRIVACY_URL = 'https://editorialorbit.com/legal/privacy';

/**
 * Services the cloud offers that this plugin doesn't use yet: shown, not switchable. The relay
 * joined in R612.
 */
export const NOT_YET = [];

/** The services this site can switch, in screen order. */
export const SERVICES = [
	'relay',
	'notifications',
	'monitoring',
	'managed_ai',
	'reports',
	'backups',
	'sso',
	'intake',
];

const CODE = /^eoc1\.[A-Za-z0-9_-]{32}$/;

/**
 * @param {string} value What was pasted.
 * @return {string} Trimmed, without spaces or line breaks a copy may add.
 */
export function cleanCode( value ) {
	return String( value || '' ).replace( /\s+/g, '' );
}

/**
 * @param {string} value Cloud code.
 * @return {boolean} Whether it looks like a cloud code (`eoc1.` + 32 characters).
 */
export function looksLikeCode( value ) {
	return CODE.test( cleanCode( value ) );
}

/**
 * @param {number} value A number.
 * @return {string} Formatted for people (up to one decimal: credits can be 0.2).
 */
export function formatNumber( value ) {
	const number = Number( value );
	if ( ! Number.isFinite( number ) ) {
		return '0';
	}
	return new Intl.NumberFormat( undefined, {
		maximumFractionDigits: 1,
	} ).format( number );
}

/**
 * @param {string|null} iso ISO date.
 * @return {string} "3 Mar 2028", or '' when missing.
 */
export function formatDate( iso ) {
	if ( ! iso ) {
		return '';
	}
	const date = new Date( iso );
	if ( Number.isNaN( date.getTime() ) ) {
		return '';
	}
	return new Intl.DateTimeFormat( undefined, {
		day: 'numeric',
		month: 'short',
		year: 'numeric',
	} ).format( date );
}

/**
 * The service names people see (ux-guidelines §3).
 *
 * @param {string} service Key.
 * @return {string} Name.
 */
export function serviceName( service ) {
	switch ( service ) {
		case 'relay':
			return __( 'Publishing relay', 'editorialorbit' );
		case 'notifications':
			return __( 'Notifications', 'editorialorbit' );
		case 'monitoring':
			return __( 'Monitoring', 'editorialorbit' );
		case 'managed_ai':
			return __( 'Managed AI', 'editorialorbit' );
		case 'reports':
			return __( 'Reports', 'editorialorbit' );
		case 'backups':
			return __( 'Backups', 'editorialorbit' );
		case 'sso':
			return __( 'Sign in with Google and Microsoft', 'editorialorbit' );
		case 'intake':
			return __( 'Tasks from other systems', 'editorialorbit' );
		default:
			return service;
	}
}

/**
 * One sentence on what the service does.
 *
 * @param {string} service Key.
 * @return {string} Sentence.
 */
export function serviceHelp( service ) {
	switch ( service ) {
		case 'relay':
			return __(
				'Publishing to your other sites goes through the cloud, with retries for 24 hours. Off: this site publishes directly.',
				'editorialorbit'
			);
		case 'notifications':
			return __(
				'Emails, Slack and Teams messages are sent by EditorialOrbit Cloud. Off: WordPress sends the emails.',
				'editorialorbit'
			);
		case 'monitoring':
			return __(
				'The cloud checks this site every 5 minutes and alerts you when it’s down.',
				'editorialorbit'
			);
		case 'managed_ai':
			return __(
				'AI features can use EditorialOrbit Cloud instead of your own key.',
				'editorialorbit'
			);
		case 'reports':
			return __(
				'Google Analytics and Search Console pulled and rolled up by the cloud. Off: reports use this site’s own Google connection.',
				'editorialorbit'
			);
		case 'backups':
			return __(
				'Your editorial data, encrypted here and kept off-site for 30 days.',
				'editorialorbit'
			);
		case 'sso':
			return __(
				'Continue with Google and Microsoft without registering your own app. Your own app, when set up, is used instead.',
				'editorialorbit'
			);
		case 'intake':
			return __(
				'Your other systems (a newsroom CMS, forms, scripts) create draft tasks here with a key from your account. Off until you turn it on.',
				'editorialorbit'
			);
		default:
			return '';
	}
}

/**
 * The plan line: "5 sites · renews 3 Mar 2028".
 *
 * @param {Object|null} plan `plan` from `GET /cloud`.
 * @return {string} Line, or '' without a plan.
 */
export function planLine( plan ) {
	if ( ! plan ) {
		return '';
	}
	const date = formatDate( plan.renews_at );
	if ( ! date ) {
		return plan.name || '';
	}
	if ( plan.cancel_at_period_end ) {
		return sprintf(
			/* translators: 1: plan name, 2: date. */
			__( '%1$s · ends %2$s', 'editorialorbit' ),
			plan.name,
			date
		);
	}
	return sprintf(
		/* translators: 1: plan name, 2: date. */
		__( '%1$s · renews %2$s', 'editorialorbit' ),
		plan.name,
		date
	);
}

/**
 * "3 of 5".
 *
 * @param {Object} state `GET /cloud`.
 * @return {string} Sites used, or '' when unknown.
 */
export function sitesUsedLine( state ) {
	if (
		typeof state?.sites_used !== 'number' ||
		typeof state?.site_allowance !== 'number'
	) {
		return '';
	}
	return sprintf(
		/* translators: 1: sites used, 2: sites in the plan. */
		__( '%1$s of %2$s', 'editorialorbit' ),
		formatNumber( state.sites_used ),
		formatNumber( state.site_allowance )
	);
}

/**
 * Whether the cloud serves this site (a plan active for it).
 *
 * @param {Object} state `GET /cloud`.
 * @return {boolean} Serving.
 */
export function isServing( state ) {
	return Boolean( state?.plan ) && state.plan.active !== false;
}

/**
 * This period's usage for a service.
 *
 * @param {string} service Key.
 * @param {Object} state   `GET /cloud`.
 * @return {string} Usage, or ''.
 */
export function usageLine( service, state ) {
	const usage = state?.usage || {};
	switch ( service ) {
		case 'relay': {
			const n = Number( usage.relayed || 0 );
			return sprintf(
				/* translators: %s: number of publications. */
				_n(
					'%s publication this month',
					'%s publications this month',
					n,
					'editorialorbit'
				),
				formatNumber( n )
			);
		}
		case 'notifications': {
			const n = Number( usage.notifications_sent || 0 );
			return sprintf(
				/* translators: %s: number of notifications. */
				_n(
					'%s sent this month',
					'%s sent this month',
					n,
					'editorialorbit'
				),
				formatNumber( n )
			);
		}
		case 'monitoring':
			if (
				state?.site?.environment &&
				state.site.environment !== 'production'
			) {
				return __( 'Production sites only', 'editorialorbit' );
			}
			return __( 'Every 5 minutes', 'editorialorbit' );
		case 'managed_ai':
			return creditsLine( state?.credits );
		case 'intake':
			return intakeLine( state?.intake );
		default:
			return '';
	}
}

/**
 * The intake API's line: off in the account, or this month's requests.
 *
 * @param {Object|null} intake `intake` from `GET /cloud`.
 * @return {string} Line, or '' when the cloud hasn't said.
 */
export function intakeLine( intake ) {
	if ( ! intake ) {
		return '';
	}
	if ( ! intake.enabled ) {
		return __(
			'Off in your account: turn it on under Sites › this site › Intake API',
			'editorialorbit'
		);
	}
	return sprintf(
		/* translators: 1: requests used, 2: monthly allowance. */
		__( '%1$s of %2$s requests this month', 'editorialorbit' ),
		formatNumber( intake.used || 0 ),
		formatNumber( intake.allowance || 0 )
	);
}

/**
 * Where the intake API's keys and log live in the account.
 *
 * @param {Object} state `GET /cloud`.
 * @return {string} Account address for this site's intake page.
 */
export function intakeUrl( state ) {
	const id = state?.site?.id;
	return id
		? `${ ACCOUNT_URL }/sites/${ encodeURIComponent( id ) }/intake`
		: `${ ACCOUNT_URL }/sites`;
}

/**
 * "AI credits: 1,199 left this month" (+ pack credits).
 *
 * @param {Object|null} credits `credits` from `GET /cloud`.
 * @return {string} Line, or '' without credits.
 */
export function creditsLine( credits ) {
	if ( ! credits || typeof credits.left !== 'number' ) {
		return '';
	}
	const line = sprintf(
		/* translators: %s: AI credits left. */
		__( 'AI credits: %s left this month', 'editorialorbit' ),
		formatNumber( credits.left )
	);
	if ( Number( credits.pack_left ) > 0 ) {
		return sprintf(
			/* translators: 1: the credits sentence, 2: extra credits. */
			__( '%1$s (%2$s from extra packs)', 'editorialorbit' ),
			line,
			formatNumber( credits.pack_left )
		);
	}
	return line;
}

/**
 * How this site receives relayed publications (R612).
 *
 * @param {Object} state `GET /cloud`.
 * @return {string} `push` or `collect`.
 */
export function relayMode( state ) {
	return state?.site?.relay_mode === 'collect' ? 'collect' : 'push';
}

/**
 * The managed updates line.
 *
 * @param {Object|null} updates `updates` from `GET /cloud`.
 * @return {string} Policy in words.
 */
export function updatesLine( updates ) {
	const policy =
		updates && typeof updates === 'object' ? updates.policy : updates;
	switch ( policy ) {
		case 'auto':
			return __( 'Automatic', 'editorialorbit' );
		case 'staged':
			return __( 'Staged: staging sites first', 'editorialorbit' );
		case 'hold':
			return updates?.held_at
				? sprintf(
						/* translators: %s: plugin version, e.g. 1.4.2. */
						__( 'Held at %s', 'editorialorbit' ),
						updates.held_at
				  )
				: __( 'On hold', 'editorialorbit' );
		default:
			return __(
				'WordPress decides (your Plugins screen)',
				'editorialorbit'
			);
	}
}

/**
 * The sentence for a connection that ended on the cloud's side.
 *
 * @param {string|null} notice `notice` from `GET /cloud`.
 * @return {string} Sentence, or ''.
 */
export function noticeMessage( notice ) {
	if ( notice === 'unpaired' ) {
		return __(
			'This site was disconnected in your EditorialOrbit account. Connect it again with a new cloud code.',
			'editorialorbit'
		);
	}
	if ( notice === 'url_changed' ) {
		return __(
			'This site’s address changed, so it was disconnected. If it’s a copy, connect it as a new site with a new cloud code.',
			'editorialorbit'
		);
	}
	return '';
}

/**
 * The update and health check card text.
 *
 * @param {Object|null} update `update` from `GET /cloud`.
 * @return {{text: string, failed: boolean}|null} Text, or null.
 */
export function updateSummary( update ) {
	if ( ! update || ! update.to ) {
		return null;
	}
	if ( update.rolled_back ) {
		return {
			text: sprintf(
				/* translators: %s: version. */
				__( 'Rolled back to %s.', 'editorialorbit' ),
				update.to
			),
			failed: false,
		};
	}
	const failed = update.health && update.health.ok === false;
	const what = sprintf(
		/* translators: 1: old version, 2: new version, 3: date. */
		__( 'Updated from %1$s to %2$s on %3$s.', 'editorialorbit' ),
		update.from || '?',
		update.to,
		formatDate( update.updated_at )
	);
	if ( ! update.health ) {
		return { text: what, failed: false };
	}
	return {
		text: `${ what } ${
			failed
				? __(
						'The health check after the update failed.',
						'editorialorbit'
				  )
				: __( 'The health check passed.', 'editorialorbit' )
		}`,
		failed,
	};
}

/**
 * What the cloud receives, for the "What's sent" fold (same as readme "External services").
 *
 * @return {Array<{what: string, when: string}>} Rows.
 */
export function sentRows() {
	return [
		{
			what: __(
				'Your site’s address, name, environment, WordPress and EditorialOrbit versions, language and a public security key',
				'editorialorbit'
			),
			when: __( 'When you connect', 'editorialorbit' ),
		},
		{
			what: __(
				'Requests for your plan, usage and service switches',
				'editorialorbit'
			),
			when: __(
				'When this screen opens (at most once a minute)',
				'editorialorbit'
			),
		},
		{
			what: __( 'A request for news and update notes', 'editorialorbit' ),
			when: __( 'Twice a day', 'editorialorbit' ),
		},
		{
			what: __(
				'Notification emails (recipient, subject, text) and short Slack or Teams messages',
				'editorialorbit'
			),
			when: __( 'When Notifications is on', 'editorialorbit' ),
		},
		{
			what: __(
				'A health report (admin, REST API, cron, recent errors)',
				'editorialorbit'
			),
			when: __(
				'Every 5 minutes and after an update, when Monitoring is on',
				'editorialorbit'
			),
		},
		{
			what: __( 'The text you ask AI to work on', 'editorialorbit' ),
			when: __(
				'When an AI feature uses Managed AI; never stored',
				'editorialorbit'
			),
		},
	];
}

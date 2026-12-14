/**
 * Plain helpers for Settings › Sites & feeds (SCR-HUB-01…05, M2-T35…T37, T43, T46): words for
 * states, the plan's limit, error sentences and the page's URL parameters. UI words follow
 * ux-guidelines §3: "main site", "Connection problems", never "master", "hub" or "sync".
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { readBoot } from '../common/boot';

/**
 * The status words of a site (SCR-HUB-01 health pill).
 *
 * @param {string} state `health_state` from `GET /sites`.
 * @return {string} Words.
 */
export function healthLabel( state ) {
	switch ( state ) {
		case 'working':
			return __( 'Working', 'editorialorbit' );
		case 'attention':
			return __( 'Needs attention', 'editorialorbit' );
		case 'offline':
			return __( 'Can’t be reached', 'editorialorbit' );
		case 'waiting':
			return __( 'Waiting for the connection code', 'editorialorbit' );
		case 'expired':
			return __( 'Connection expired', 'editorialorbit' );
		default:
			return __( 'Unknown', 'editorialorbit' );
	}
}

/**
 * Badge tone of a health state.
 *
 * @param {string} state `health_state`.
 * @return {string} `ok`, `warn`, `error` or `neutral`.
 */
export function healthTone( state ) {
	switch ( state ) {
		case 'working':
			return 'ok';
		case 'attention':
			return 'warn';
		case 'offline':
		case 'expired':
			return 'error';
		default:
			return 'neutral';
	}
}

/**
 * The one-line reason under the status (flags and open problems).
 *
 * @param {Object} site Site from `GET /sites`.
 * @return {string} Reason, or ''.
 */
export function healthReason( site ) {
	const flags = site?.flags || [];
	if ( flags.includes( 'outdated' ) ) {
		return sprintf(
			/* translators: %s: site name or address. */
			__( 'Update EditorialOrbit on %s', 'editorialorbit' ),
			site?.name || site?.host || ''
		);
	}
	if ( flags.includes( 'expired' ) ) {
		return __( 'Connect it again with a new code', 'editorialorbit' );
	}
	if ( flags.includes( 'offline' ) ) {
		return __( 'The site didn’t answer', 'editorialorbit' );
	}
	if ( site?.health_state === 'waiting' ) {
		return __(
			'Paste the connection code in its Main site screen',
			'editorialorbit'
		);
	}
	if ( site?.open_errors > 0 ) {
		return sprintf(
			/* translators: %d: number of open problems. */
			_n(
				'%d connection problem',
				'%d connection problems',
				site.open_errors,
				'editorialorbit'
			),
			site.open_errors
		);
	}
	return '';
}

/**
 * Whether a site can be fixed with a new code (offline or expired, EO-HUB-008).
 *
 * @param {Object} site Site.
 * @return {boolean} Offer Connect again.
 */
export function needsRepair( site ) {
	return (
		! site?.is_local &&
		[ 'offline', 'expired', 'waiting' ].includes( site?.health_state )
	);
}

/**
 * Whether a site connected again while its "Connect again" dialog was open (R743): it is
 * paired (or only outdated) and its pairing is newer than when the dialog opened.
 *
 * @param {Object} before The site when the dialog opened (`paired_at`).
 * @param {Object} fresh  The site now (`status`, `paired_at`).
 * @return {boolean} Connected again.
 */
export function reconnected( before, fresh ) {
	if ( ! fresh || ! [ 'paired', 'outdated' ].includes( fresh.status ) ) {
		return false;
	}
	if ( ! fresh.paired_at ) {
		return false;
	}
	return (
		! before?.paired_at ||
		Date.parse( fresh.paired_at ) > Date.parse( before.paired_at )
	);
}

/**
 * The `X-EO-Site-Limit` header (`used/limit` or `used/unlimited`).
 *
 * @param {string|null|undefined} header Header value.
 * @return {{used: number, limit: number|null}|null} Usage, or null when missing.
 */
export function parseLimit( header ) {
	const match = /^(\d+)\/(\d+|unlimited)$/.exec( String( header || '' ) );
	if ( ! match ) {
		return null;
	}
	return {
		used: Number( match[ 1 ] ),
		limit: match[ 2 ] === 'unlimited' ? null : Number( match[ 2 ] ),
	};
}

/**
 * "N of M connected sites used", or '' when unlimited.
 *
 * @param {{used: number, limit: number|null}|null} usage Usage.
 * @return {string} Sentence.
 */
export function limitText( usage ) {
	if ( ! usage || usage.limit === null ) {
		return '';
	}
	return sprintf(
		/* translators: 1: used, 2: plan limit. */
		_n(
			'%1$d of %2$d connected site used',
			'%1$d of %2$d connected sites used',
			usage.limit,
			'editorialorbit'
		),
		usage.used,
		usage.limit
	);
}

/**
 * The SEO plugin's name.
 *
 * @param {string|null} plugin `yoast`, `rank_math` or null.
 * @return {string} Name.
 */
export function seoPluginName( plugin ) {
	if ( plugin === 'yoast' ) {
		return __( 'Yoast SEO', 'editorialorbit' );
	}
	if ( plugin === 'rank_math' ) {
		return __( 'Rank Math', 'editorialorbit' );
	}
	return __( 'None', 'editorialorbit' );
}

/**
 * A sentence for a pairing or site error (EO-HUB-001, EO-HUB-008).
 *
 * @param {Object} error    `{code, message, data}`.
 * @param {string} [master] The main site's name, for "Couldn’t reach …".
 * @return {string} Sentence.
 */
export function pairingError( error, master = '' ) {
	switch ( error?.code ) {
		case 'eorb_pairing_expired':
			return __( 'This code has expired', 'editorialorbit' );
		case 'eorb_pairing_used':
			return __( 'This code was already used', 'editorialorbit' );
		case 'eorb_pairing_invalid':
			return __(
				'This code isn’t valid. Copy it again.',
				'editorialorbit'
			);
		case 'eorb_master_unreachable':
			return master
				? sprintf(
						/* translators: %s: main site name. */
						__(
							'Couldn’t reach %s. Nothing changed.',
							'editorialorbit'
						),
						master
				  )
				: __(
						'Couldn’t reach the main site. Nothing changed.',
						'editorialorbit'
				  );
		case 'eorb_pairing_other_master':
			return __(
				'This site already takes content from another main site.',
				'editorialorbit'
			);
		case 'eorb_site_limit_reached': {
			const limit = Number( error?.data?.limit || 0 );
			return sprintf(
				/* translators: %d: number of connected sites in the plan. */
				_n(
					'Your plan includes %d connected site.',
					'Your plan includes %d connected sites.',
					limit,
					'editorialorbit'
				),
				limit
			);
		}
		default:
			return error?.message
				? String( error.message )
				: __( 'Something went wrong. Try again.', 'editorialorbit' );
	}
}

/**
 * Seconds until an ISO time, at least 0.
 *
 * @param {string} iso Time.
 * @param {number} now Unix ms.
 * @return {number} Seconds.
 */
export function secondsLeft( iso, now = Date.now() ) {
	const at = Date.parse( iso || '' );
	return Number.isFinite( at )
		? Math.max( 0, Math.round( ( at - now ) / 1000 ) )
		: 0;
}

/**
 * `14:52` for a countdown.
 *
 * @param {number} seconds Seconds.
 * @return {string} `m:ss`.
 */
export function clock( seconds ) {
	const s = Math.max( 0, Math.floor( seconds ) );
	return `${ Math.floor( s / 60 ) }:${ String( s % 60 ).padStart( 2, '0' ) }`;
}

/**
 * The exact date and time in the reader's locale, for the tooltip next to a relative time
 * (principles N10): "5 Dec 2026, 09:56".
 *
 * @param {string|null} iso Time.
 * @return {string} Date and time, or ''.
 */
export function exactTime( iso ) {
	const at = Date.parse( iso || '' );
	if ( ! Number.isFinite( at ) ) {
		return '';
	}
	return new Intl.DateTimeFormat( undefined, {
		dateStyle: 'medium',
		timeStyle: 'short',
	} ).format( at );
}

/**
 * A short "4 min ago" style time.
 *
 * @param {string|null} iso Time.
 * @param {number}      now Unix ms.
 * @return {string} Words, or '—'.
 */
export function ago( iso, now = Date.now() ) {
	const at = Date.parse( iso || '' );
	if ( ! Number.isFinite( at ) ) {
		return '—';
	}
	const minutes = Math.round( ( now - at ) / 60000 );
	if ( minutes < 1 ) {
		return __( 'Just now', 'editorialorbit' );
	}
	if ( minutes < 60 ) {
		return sprintf(
			/* translators: %d: minutes. */
			_n( '%d min ago', '%d min ago', minutes, 'editorialorbit' ),
			minutes
		);
	}
	const hours = Math.round( minutes / 60 );
	if ( hours < 24 ) {
		return sprintf(
			/* translators: %d: hours. */
			_n( '%d hour ago', '%d hours ago', hours, 'editorialorbit' ),
			hours
		);
	}
	const days = Math.round( hours / 24 );
	return sprintf(
		/* translators: %d: days. */
		_n( '%d day ago', '%d days ago', days, 'editorialorbit' ),
		days
	);
}

/**
 * Options for "When a task is approved" (`default_status`).
 *
 * @return {Array<{value: string, label: string}>} Options.
 */
export function statusOptions() {
	return [
		{
			value: 'publish',
			label: __(
				'Publish at the task’s scheduled time',
				'editorialorbit'
			),
		},
		{
			value: 'draft',
			label: __( 'Save as a draft there', 'editorialorbit' ),
		},
		{
			value: 'pending',
			label: __( 'Save as pending review there', 'editorialorbit' ),
		},
	];
}

/**
 * Options for images (`media_mode`).
 *
 * @return {Array<{value: string, label: string}>} Options.
 */
export function mediaOptions() {
	return [
		{
			value: 'sideload',
			label: __( 'Copy images to the site', 'editorialorbit' ),
		},
		{
			value: 'link',
			label: __(
				'Use images from this site’s address',
				'editorialorbit'
			),
		},
	];
}

/**
 * Options for the original page address (`canonical`).
 *
 * @return {Array<{value: string, label: string}>} Options.
 */
export function canonicalOptions() {
	return [
		{
			value: 'self',
			label: __( 'This site’s own address', 'editorialorbit' ),
		},
		{
			value: 'master',
			label: __( 'The main site’s address', 'editorialorbit' ),
		},
		{
			value: 'custom',
			label: __( 'Set on each task', 'editorialorbit' ),
		},
	];
}

/**
 * Options for tags (`tags`).
 *
 * @return {Array<{value: string, label: string}>} Options.
 */
export function tagOptions() {
	return [
		{
			value: 'create',
			label: __( 'Copy tags, creating missing ones', 'editorialorbit' ),
		},
		{
			value: 'existing',
			label: __( 'Copy only tags that already exist', 'editorialorbit' ),
		},
		{ value: 'none', label: __( 'Don’t send tags', 'editorialorbit' ) },
	];
}

/**
 * The section's own URL parameters: `view` (`sites`, `problems`, `add`, `site`) and `site`.
 *
 * @param {string} search `location.search`.
 * @return {{view: string, site: number}} Parameters.
 */
export function readView( search ) {
	const params = new URLSearchParams( search || '' );
	const view = params.get( 'view' ) || 'sites';
	return {
		view: [ 'sites', 'problems', 'add', 'site', 'switch' ].includes( view )
			? view
			: 'sites',
		site: Number( params.get( 'site' ) || 0 ),
	};
}

/**
 * The URL for a view (other parameters kept).
 *
 * @param {string} href Current address.
 * @param {string} view View.
 * @param {number} site Site ID for `site`.
 * @return {string} Address.
 */
export function viewUrl( href, view, site = 0 ) {
	const url = new URL( href );
	if ( view && view !== 'sites' ) {
		url.searchParams.set( 'view', view );
	} else {
		url.searchParams.delete( 'view' );
	}
	if ( site ) {
		url.searchParams.set( 'site', String( site ) );
	} else {
		url.searchParams.delete( 'site' );
	}
	url.searchParams.delete( 'eorb_pair' );
	url.searchParams.delete( 'feed' );
	return url.toString();
}

/**
 * How a site is named in sentences: its name where it's known, else its address (R953).
 *
 * @param {Object} site Site (`name`, `host`).
 * @return {string} Name or address.
 */
export function siteName( site ) {
	return String( site?.name || '' ).trim() || site?.host || '';
}

/**
 * The initial of a site, for the icon square.
 *
 * @param {Object} site Site.
 * @return {string} One letter.
 */
export function initial( site ) {
	return ( site?.name || site?.host || 'S' ).trim().charAt( 0 ).toUpperCase();
}

/**
 * Select options for a site's image sizes: "Use the site's own sizes", then the main site's
 * enabled cropping sizes ("Hero · 1920 × 800").
 *
 * @param {Array} presets `GET /images/presets`.
 * @return {Array} Options.
 */
export function imageSizeOptions( presets ) {
	return [
		{
			value: '',
			label: __( 'Use the site’s own sizes', 'editorialorbit' ),
		},
		...( Array.isArray( presets ) ? presets : [] )
			.filter( ( preset ) => preset.enabled && preset.crop !== false )
			.map( ( preset ) => ( {
				value: preset.slug,
				label: sprintf(
					/* translators: 1: size name, 2: width, 3: height. */
					__( '%1$s · %2$d × %3$d', 'editorialorbit' ),
					preset.name,
					preset.width,
					preset.height
				),
			} ) ),
	];
}

/**
 * Whether Image optimisation is on, from the Settings screen's boot data (`settings.images_on`);
 * true when the page doesn't say, so the request decides as before.
 *
 * @param {Object} [boot] Boot data (read from the page by default).
 * @return {boolean} On.
 */
export function imagesOn( boot = readBoot() ) {
	return boot?.settings?.images_on !== false;
}

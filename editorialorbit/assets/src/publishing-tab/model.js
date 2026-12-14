/**
 * Plain helpers for the connected-site cards under "Where to publish" (SCR-WF-10, SCR-WF-19,
 * M2-T39, M2-T58): status words, the overrides summary, what the Options drawer sends, and
 * error sentences. UI words: "Update on site", "Changed on the site", "Share preview link".
 */
import { dateI18n, getSettings } from '@wordpress/date';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * The status pill for a card's `display_status` (TC-HUB-010f).
 *
 * @param {string} status `display_status`.
 * @return {{label: string, status?: string, flag?: string, afterApproval?: boolean}} Pill.
 */
export function statusPill( status ) {
	switch ( status ) {
		case 'scheduled_after_approval':
			return {
				status: 'scheduled',
				label: __( 'Scheduled · after approval', 'editorialorbit' ),
				afterApproval: true,
			};
		case 'scheduled':
			return {
				status: 'scheduled',
				label: __( 'Scheduled', 'editorialorbit' ),
			};
		case 'live':
			return {
				status: 'published',
				label: __( 'Live', 'editorialorbit' ),
			};
		case 'failed':
			return {
				flag: 'couldnt-publish',
				label: __( 'Couldn’t publish', 'editorialorbit' ),
			};
		case 'out_of_sync':
			return {
				flag: 'changed-on-site',
				label: __( 'Changed on the site', 'editorialorbit' ),
			};
		case 'unscheduled':
			return {
				flag: 'not-scheduled',
				label: __(
					'Unscheduled · needs approval again',
					'editorialorbit'
				),
			};
		case 'blocked_environment':
			return {
				flag: 'not-scheduled',
				label: __(
					'Not sent: this is a staging site',
					'editorialorbit'
				),
			};
		case 'removed':
			return {
				flag: 'not-scheduled',
				label: __( 'Removed', 'editorialorbit' ),
			};
		case 'relaying':
			return {
				status: 'scheduled',
				label: __( 'Waiting to deliver', 'editorialorbit' ),
			};
		default:
			return {
				status: 'draft',
				label: __( 'Draft', 'editorialorbit' ),
			};
	}
}

/**
 * The line under a site card's name (R953): its address only when the site has no name (the
 * name is already the card's title), otherwise what it is.
 *
 * @param {Object} site Site (`name`, `host`).
 * @return {string} Line.
 */
export function postingTo( site ) {
	if ( String( site?.name || '' ).trim() ) {
		return __( 'Connected site', 'editorialorbit' );
	}
	return sprintf(
		/* translators: %s: site address. */
		__( 'Posting to %s', 'editorialorbit' ),
		site?.host || ''
	);
}

/**
 * The relay line on a card (EO-CLD-010, R612): "Waiting to deliver to blog.lumen.com (attempt 3)".
 *
 * @param {Object} target Target (`relay: {status, attempts, last_error}`).
 * @param {Object} site   Its site (`host`, `name`).
 * @return {string} Sentence, or '' when it isn't waiting for the relay.
 */
export function relaySentence( target, site ) {
	const relay = target?.relay;
	if ( ! relay ) {
		return '';
	}
	const where = String( site?.name || '' ).trim() || site?.host || '';
	const attempts = Number( relay.attempts || 0 );
	if ( attempts < 1 ) {
		return sprintf(
			/* translators: %s: site name, or its address when it has none. */
			__( 'Waiting to deliver to %s', 'editorialorbit' ),
			where
		);
	}
	return sprintf(
		/* translators: 1: site name, or its address when it has none, 2: attempt number. */
		__( 'Waiting to deliver to %1$s (attempt %2$d)', 'editorialorbit' ),
		where,
		attempts
	);
}

/**
 * The note on a Failed card (SCR-WF-10 "Error", R740): a site that never answered is "Can’t
 * reach {site}" with when to try again; a site that answered and refused "didn’t accept the
 * post" followed by its reason.
 *
 * @param {Object} target Target (`failure: 'unreachable'|'rejected'|null`, `last_error`).
 * @param {Object} site   Its site (`name`, `host`).
 * @return {string} Sentence.
 */
export function failedSentence( target, site ) {
	const name = site?.name || site?.host || '';
	if ( target?.failure === 'unreachable' ) {
		return sprintf(
			/* translators: %s: site name. */
			__(
				'Can’t reach %s. It didn’t answer, so try again when it’s back online.',
				'editorialorbit'
			),
			name
		);
	}
	const reason = target?.last_error ? ` ${ target.last_error }` : '';
	return (
		sprintf(
			/* translators: %s: site name. */
			__( '%s didn’t accept the post.', 'editorialorbit' ),
			name
		) + reason
	);
}

/**
 * The note for custom fields a connected site didn't save (`field_ignored` warnings, R750,
 * R780): "{site} didn’t save these fields: Region, Score." followed by why. Empty when the
 * site saved every field.
 *
 * @param {Object} target Target (`warnings: [{code, field, label?}]`).
 * @param {Object} site   Its site (`name`, `host`).
 * @return {string} Sentence, or ''.
 */
export function ignoredFieldsSentence( target, site ) {
	const names = [
		...new Set(
			( target?.warnings || [] )
				.filter( ( w ) => w?.code === 'field_ignored' )
				.map( ( w ) =>
					String( w.label || w.field || '' ).replace( /^meta\./, '' )
				)
				.filter( Boolean )
		),
	];
	if ( ! names.length ) {
		return '';
	}
	const name = site?.name || site?.host || '';
	return (
		sprintf(
			/* translators: 1: site name, 2: list of field names. */
			_n(
				'%1$s didn’t save this field: %2$s.',
				'%1$s didn’t save these fields: %2$s.',
				names.length,
				'editorialorbit'
			),
			name,
			names.join( ', ' )
		) +
		' ' +
		__(
			'The site keeps its own value there, the field is hidden on that site, or the user posts are created as can’t edit it. Everything else was saved.',
			'editorialorbit'
		)
	);
}

/**
 * The line of what this site gets differently ("Title changed for this site · …").
 *
 * @param {Object} target Target from `GET /tasks/{id}/targets`.
 * @return {string} Summary, or ''.
 */
export function overrideSummary( target ) {
	const over = target?.overrides || {};
	const seo = target?.seo_overrides || {};
	const parts = [];
	if ( over.title ) {
		parts.push( __( 'Title changed for this site', 'editorialorbit' ) );
	}
	if ( over.slug ) {
		parts.push( __( 'Own web address', 'editorialorbit' ) );
	}
	if ( over.categories ) {
		parts.push( __( 'Own categories', 'editorialorbit' ) );
	}
	if ( over.author ) {
		parts.push( __( 'Own author', 'editorialorbit' ) );
	}
	if ( over.featured_media ) {
		parts.push( __( 'Own image for this site', 'editorialorbit' ) );
	}
	if ( over.scheduled_at ) {
		parts.push( __( 'Own publish time', 'editorialorbit' ) );
	}
	if ( seo.title || seo.description || seo.focus_keyword || seo.canonical ) {
		parts.push( __( 'Own search details', 'editorialorbit' ) );
	}
	return parts.join( ' · ' );
}

/**
 * Why "Update on site" is off, or ''.
 *
 * @param {Object}  args
 * @param {boolean} args.paused     Publishing is paused.
 * @param {boolean} args.canPublish The person may publish.
 * @param {Object}  args.target     Target.
 * @return {string} Reason.
 */
export function updateBlockedReason( { paused, canPublish, target } ) {
	if ( paused ) {
		return __( 'Publishing is paused', 'editorialorbit' );
	}
	if ( ! canPublish ) {
		return __(
			'Only people who can publish can do this',
			'editorialorbit'
		);
	}
	if ( target?.display_status === 'blocked_environment' ) {
		return __(
			'A staging site doesn’t send to production sites',
			'editorialorbit'
		);
	}
	if (
		target?.display_status === 'scheduled_after_approval' ||
		target?.display_status === 'unscheduled'
	) {
		return __( 'Approve the task first', 'editorialorbit' );
	}
	if ( target?.sync_from_master === false ) {
		return __( 'Resume updates first', 'editorialorbit' );
	}
	return '';
}

/**
 * The drift sentence ("Ana Ruiz changed the post on blog.lumen.com at 08:14.").
 *
 * @param {Object}   target Target.
 * @param {Function} time   `( iso ) => string`.
 * @return {string} Sentence.
 */
export function driftSentence( target, time ) {
	const drift = target?.drift;
	if ( ! drift ) {
		return '';
	}
	const site = target?.site?.name || '';
	const who = drift.detail?.editor?.name || __( 'Someone', 'editorialorbit' );
	const when = drift.detail?.at || drift.detected_at;
	if ( drift.state === 'trashed' ) {
		return sprintf(
			/* translators: 1: person, 2: site name. */
			__( '%1$s moved the post to the trash on %2$s.', 'editorialorbit' ),
			who,
			site
		);
	}
	if ( drift.state === 'unpublished' ) {
		return sprintf(
			/* translators: 1: person, 2: site name. */
			__( '%1$s unpublished the post on %2$s.', 'editorialorbit' ),
			who,
			site
		);
	}
	return sprintf(
		/* translators: 1: person, 2: site name, 3: time. */
		__( '%1$s changed the post on %2$s at %3$s.', 'editorialorbit' ),
		who,
		site,
		when ? time( when ) : '—'
	);
}

/**
 * Format an ISO time the way every time on the screens reads (principles N10, R308, R980):
 * this site's time zone and its date and time formats from Settings › General, the same as
 * the date adapter's `format()`.
 *
 * @param {string} iso   Time.
 * @param {string} style `datetime`, `date` or `time`.
 * @return {string} Text, or '' for a bad time.
 */
export function formatSiteTime( iso, style = 'datetime' ) {
	if ( ! iso || Number.isNaN( new Date( iso ).getTime() ) ) {
		return '';
	}
	const formats = getSettings().formats || {};
	return dateI18n( formats[ style ] || formats.datetime, iso );
}

const OFFSET = /^([+-])(\d{2}):?(\d{2})$/;

/**
 * Minutes a zone is ahead of UTC at an instant, or null for a zone the browser doesn't know.
 *
 * @param {number} instant Milliseconds.
 * @param {string} zone    IANA zone or a UTC offset `±HH:MM`.
 * @return {number|null} Offset in minutes.
 */
export function zoneOffsetAt( instant, zone ) {
	const match = OFFSET.exec( zone || '' );
	if ( match ) {
		const minutes = Number( match[ 2 ] ) * 60 + Number( match[ 3 ] );
		return match[ 1 ] === '-' ? -minutes : minutes;
	}
	if ( ! zone ) {
		return null;
	}
	let parts;
	try {
		parts = new Intl.DateTimeFormat( 'en-US', {
			timeZone: zone,
			hourCycle: 'h23',
			year: 'numeric',
			month: '2-digit',
			day: '2-digit',
			hour: '2-digit',
			minute: '2-digit',
		} ).formatToParts( new Date( instant ) );
	} catch {
		return null;
	}
	const get = ( type ) =>
		Number( parts.find( ( part ) => part.type === type )?.value ?? 0 );
	const wall = Date.UTC(
		get( 'year' ),
		get( 'month' ) - 1,
		get( 'day' ),
		get( 'hour' ) % 24,
		get( 'minute' )
	);
	return Math.round(
		( wall - Math.floor( instant / 60000 ) * 60000 ) / 60000
	);
}

/**
 * This site's offset from UTC at an instant, in minutes.
 *
 * @param {number} instant Milliseconds.
 * @return {number} Offset.
 */
function siteOffsetAt( instant ) {
	const zone = getSettings().timezone || {};
	const named = zone.string ? zoneOffsetAt( instant, zone.string ) : null;
	return named ?? Math.round( ( Number( zone.offset ) || 0 ) * 60 );
}

/**
 * `60` → `+01:00`.
 *
 * @param {number} minutes Offset.
 * @return {string} Offset text.
 */
function offsetText( minutes ) {
	const sign = minutes < 0 ? '-' : '+';
	const abs = Math.abs( minutes );
	const hh = String( Math.floor( abs / 60 ) ).padStart( 2, '0' );
	const mm = String( abs % 60 ).padStart( 2, '0' );
	return `${ sign }${ hh }:${ mm }`;
}

/**
 * The short name of a zone at an instant ("CET", "EST"), else "UTC+01:00".
 *
 * @param {number} instant Milliseconds.
 * @param {string} zone    Zone.
 * @param {number} offset  Its offset then, in minutes.
 * @return {string} Name.
 */
function zoneAbbr( instant, zone, offset ) {
	if ( ! OFFSET.test( zone ) ) {
		for ( const locale of [ 'en-US', 'en-GB' ] ) {
			try {
				const name = new Intl.DateTimeFormat( locale, {
					timeZone: zone,
					timeZoneName: 'short',
				} )
					.formatToParts( new Date( instant ) )
					.find( ( part ) => part.type === 'timeZoneName' )?.value;
				if ( name && ! /^(GMT|UTC)/.test( name ) ) {
					return name;
				}
			} catch {
				break;
			}
		}
	}
	return offset === 0 ? 'UTC' : `UTC${ offsetText( offset ) }`;
}

/**
 * The small note under a connected site's date when that site's clock differs from this
 * site's at that moment: "10:00 am in Lumen Europe’s time (CET)" (R980). The day is added when
 * it's another day there. '' when the clocks agree or the zone is unknown.
 *
 * @param {string} iso  Time.
 * @param {Object} site Target `site` (`name`, `host`, `timezone`).
 * @return {string} Note, or ''.
 */
export function otherZoneNote( iso, site ) {
	const instant = iso ? new Date( iso ).getTime() : NaN;
	const zone = site?.timezone || '';
	if ( Number.isNaN( instant ) || ! zone ) {
		return '';
	}
	const there = zoneOffsetAt( instant, zone );
	const here = siteOffsetAt( instant );
	if ( there === null || there === here ) {
		return '';
	}
	const day = ( offset ) =>
		new Date( instant + offset * 60000 ).toISOString().slice( 0, 10 );
	const formats = getSettings().formats || {};
	const format =
		day( there ) === day( here ) ? formats.time : formats.datetime;
	return sprintf(
		/* translators: 1: time (or date and time) at the connected site, 2: site name, 3: its time zone, e.g. "CET". */
		__( '%1$s in %2$s’s time (%3$s)', 'editorialorbit' ),
		dateI18n( format, iso, offsetText( there ) ),
		site.name || site.host || '',
		zoneAbbr( instant, zone, there )
	);
}

/**
 * The date a card shows and what it means.
 *
 * @param {Object} target Target.
 * @return {{iso: string, kind: string}|null} Date, or null.
 */
export function cardDate( target ) {
	if ( target?.status === 'live' && target.published_at ) {
		return { iso: target.published_at, kind: 'published' };
	}
	if ( target?.scheduled_at ) {
		return { iso: target.scheduled_at, kind: 'scheduled' };
	}
	if ( target?.effective?.scheduled_at ) {
		return { iso: target.effective.scheduled_at, kind: 'planned' };
	}
	return null;
}

/**
 * What changed in the Options drawer, as `{overrides, seo_overrides}` for
 * `PUT /tasks/{id}/targets`; a reset field is sent as `null`.
 *
 * @param {Object} before Saved overrides `{overrides, seo_overrides}`.
 * @param {Object} draft  Drawer values `{overrides, seo_overrides}`.
 * @return {{overrides: Object, seo_overrides: Object}} Changes.
 */
export function overrideChanges( before, draft ) {
	const diff = ( saved = {}, next = {} ) => {
		const out = {};
		const keys = new Set( [
			...Object.keys( saved ),
			...Object.keys( next ),
		] );
		keys.forEach( ( key ) => {
			const a = saved[ key ];
			const b = next[ key ];
			const empty =
				b === undefined ||
				b === null ||
				b === '' ||
				( Array.isArray( b ) &&
					! b.length &&
					key !== 'categories' &&
					key !== 'tags' );
			if ( empty ) {
				if ( a !== undefined && a !== null && a !== '' ) {
					out[ key ] = null;
				}
				return;
			}
			if ( JSON.stringify( a ) !== JSON.stringify( b ) ) {
				out[ key ] = b;
			}
		} );
		return out;
	};
	return {
		overrides: diff( before?.overrides || {}, draft?.overrides || {} ),
		seo_overrides: diff(
			before?.seo_overrides || {},
			draft?.seo_overrides || {}
		),
	};
}

/**
 * Field errors of a saved target: `targets[0].overrides.slug` → `slug`.
 *
 * @param {Object} error `{code, message, data}`.
 * @return {Object<string, string>} Field => message.
 */
export function drawerErrors( error ) {
	const params = error?.data?.params || {};
	const out = {};
	Object.entries( params ).forEach( ( [ key, message ] ) => {
		const field = key
			.replace( /^targets\[\d+\]\./, '' )
			.replace( /^(overrides|seo_overrides)\./, ( m, group ) =>
				group === 'seo_overrides' ? 'seo.' : ''
			);
		out[ field ] = String( message );
	} );
	if ( error?.code === 'eorb_slug_in_use' ) {
		out.slug =
			error.message ||
			sprintf(
				/* translators: %s: suggested web address. */
				__(
					'Web address in use; it will be saved as %s',
					'editorialorbit'
				),
				error?.data?.suggested || ''
			);
	}
	return out;
}

/**
 * A sentence for a failed card action.
 *
 * @param {Object} error `{code, message, data}`.
 * @param {string} site  Site name.
 * @return {string} Sentence.
 */
export function actionError( error, site ) {
	if (
		error?.code === 'eorb_site_unreachable' ||
		error?.data?.status === 502
	) {
		/* translators: %s: site name. */
		return sprintf( __( 'Couldn’t reach %s', 'editorialorbit' ), site );
	}
	if ( error?.code === 'eorb_publishing_paused' ) {
		return __(
			'Publishing is paused for EditorialOrbit content.',
			'editorialorbit'
		);
	}
	return error?.message
		? String( error.message )
		: __( 'Something went wrong. Try again.', 'editorialorbit' );
}

/**
 * The seo plugin sentence for the drawer.
 *
 * @param {string|null} plugin `yoast`, `rank_math` or null.
 * @return {string} Sentence.
 */
export function seoPluginSentence( plugin ) {
	if ( plugin === 'yoast' ) {
		return __( 'This site uses Yoast SEO.', 'editorialorbit' );
	}
	if ( plugin === 'rank_math' ) {
		return __( 'This site uses Rank Math.', 'editorialorbit' );
	}
	return __(
		'This site has no SEO plugin. EditorialOrbit adds the search title and description itself.',
		'editorialorbit'
	);
}

/**
 * The page address without the scheme, for the card line.
 *
 * @param {string} url Address.
 * @return {string} Text.
 */
export function bare( url ) {
	return String( url || '' )
		.replace( /^https?:\/\//, '' )
		.replace( /\/$/, '' );
}

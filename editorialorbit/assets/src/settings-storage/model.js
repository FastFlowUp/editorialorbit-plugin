/**
 * Pure helpers for Settings › Storage & CDN (SCR-SET-05; EO-STO-001…009).
 *
 * Provider defaults mirror `Modules/Storage/S3/Endpoints.php`; keep the two in step.
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/** Every field of `eorb_settings_storage` the form sends (secrets are write-only). */
export const SECRET_KEYS = [ 'access_key', 'secret' ];

/** Fields inside the Advanced fold, in screen order. */
export const ADVANCED_KEYS = [
	'access_key',
	'secret',
	'bucket',
	'endpoint',
	'region',
	'path_prefix',
	'path_style',
	'send_acl',
	'cdn_url',
	'cache_control',
];

/**
 * The Provider menu: Amazon S3, Cloudflare R2 and other S3-compatible services, with
 * EditorialOrbit Cloud listed but disabled until it ships (TC-STO-001d).
 *
 * @return {Array<{value: string, label: string, description?: string, disabled?: boolean}>} Options.
 */
export function providerOptions() {
	return [
		{ value: 'aws', label: __( 'Amazon S3', 'editorialorbit' ) },
		{ value: 'r2', label: __( 'Cloudflare R2', 'editorialorbit' ) },
		{ value: 'wasabi', label: __( 'Wasabi', 'editorialorbit' ) },
		{ value: 'b2', label: __( 'Backblaze B2', 'editorialorbit' ) },
		{
			value: 'spaces',
			label: __( 'DigitalOcean Spaces', 'editorialorbit' ),
		},
		{
			value: 'other',
			label: __( 'Other S3-compatible', 'editorialorbit' ),
		},
		{
			value: 'cloud',
			label: __( 'EditorialOrbit Cloud', 'editorialorbit' ),
			description: __(
				'Coming in EditorialOrbit Cloud',
				'editorialorbit'
			),
			disabled: true,
		},
	];
}

/**
 * The provider's name for sentences ("Media files are sent to Cloudflare R2.").
 *
 * @param {string} provider Provider key.
 * @return {string} Name.
 */
export function providerName( provider ) {
	const found = providerOptions().find( ( item ) => item.value === provider );
	return found ? found.label : __( 'your storage', 'editorialorbit' );
}

const R2_HOST = /^https:\/\/([^./]+)\.r2\.cloudflarestorage\.com\/?$/i;

/**
 * The Cloudflare account ID in an R2 endpoint, or ''.
 *
 * @param {string} endpoint Endpoint URL.
 * @return {string} Account ID.
 */
export function r2Account( endpoint ) {
	const match = R2_HOST.exec( String( endpoint || '' ) );
	return match && match[ 1 ] !== '<account>' ? match[ 1 ] : '';
}

/**
 * Endpoint, region, path-style and ACL defaults for a provider (Endpoints::defaults()).
 *
 * @param {string} provider  Provider key.
 * @param {string} [region]  Region, when known.
 * @param {string} [account] R2 account ID, when known.
 * @return {{endpoint: string, region: string, path_style: boolean, send_acl: boolean}} Defaults.
 */
export function providerDefaults( provider, region = '', account = '' ) {
	switch ( provider ) {
		case 'aws': {
			const r = region || 'us-east-1';
			return {
				endpoint: `https://s3.${ r }.amazonaws.com`,
				region: r,
				path_style: false,
				send_acl: false,
			};
		}
		case 'r2':
			return {
				endpoint: `https://${
					account || '<account>'
				}.r2.cloudflarestorage.com`,
				region: 'auto',
				path_style: true,
				send_acl: false,
			};
		case 'wasabi': {
			const r = region || 'us-east-1';
			return {
				endpoint: `https://s3.${ r }.wasabisys.com`,
				region: r,
				path_style: false,
				send_acl: true,
			};
		}
		case 'b2': {
			const r = region || 'us-west-004';
			return {
				endpoint: `https://s3.${ r }.backblazeb2.com`,
				region: r,
				path_style: false,
				send_acl: false,
			};
		}
		case 'spaces': {
			const r = region || 'fra1';
			return {
				endpoint: `https://${ r }.digitaloceanspaces.com`,
				region: r,
				path_style: false,
				send_acl: true,
			};
		}
	}
	return {
		endpoint: '',
		region: region || 'us-east-1',
		path_style: true,
		send_acl: false,
	};
}

/** Providers whose endpoint is built from the region. */
const REGIONAL = [ 'aws', 'wasabi', 'b2', 'spaces' ];

/**
 * What to change when someone picks a provider (TC-STO-001): AWS fills the endpoint from
 * the region, R2 uses region `auto` and path-style, Other starts with an empty endpoint.
 * Fields set in wp-config.php are left alone.
 *
 * @param {string} provider New provider.
 * @param {Object} values   Current values.
 * @param {Object} [locked] Key => constant name.
 * @return {Object} Key => new value (provider included).
 */
export function prefillFor( provider, values = {}, locked = {} ) {
	const keepRegion =
		REGIONAL.includes( provider ) &&
		REGIONAL.includes( values.provider ) &&
		values.region &&
		values.region !== 'auto'
			? values.region
			: '';
	const defaults = providerDefaults(
		provider,
		keepRegion,
		r2Account( values.endpoint )
	);
	const changes = { provider };
	for ( const [ key, value ] of Object.entries( defaults ) ) {
		if ( ! Object.prototype.hasOwnProperty.call( locked, key ) ) {
			changes[ key ] = value;
		}
	}
	return changes;
}

/**
 * What to change when the region changes: regional providers rebuild the endpoint.
 *
 * @param {string} region   New region.
 * @param {Object} values   Current values.
 * @param {Object} [locked] Key => constant name.
 * @return {Object} Key => new value (region included).
 */
export function regionChanges( region, values = {}, locked = {} ) {
	const changes = { region };
	if (
		REGIONAL.includes( values.provider ) &&
		region &&
		! Object.prototype.hasOwnProperty.call( locked, 'endpoint' )
	) {
		changes.endpoint = providerDefaults( values.provider, region ).endpoint;
	}
	return changes;
}

/**
 * The masked value of a saved secret: `••••••••3F9A`, or '' when none is saved.
 *
 * @param {Object|undefined} secret `{set, last4}`.
 * @return {string} Placeholder.
 */
export function maskedSecret( secret ) {
	if ( ! secret?.set ) {
		return '';
	}
	return `••••••••${ secret.last4 || '' }`;
}

/**
 * The values `POST /storage/test` tries: the unsaved changes, secrets only when typed.
 *
 * @param {Object}   values  Form values.
 * @param {string[]} changed Changed keys.
 * @return {Object} Values to test.
 */
export function testValues( values, changed ) {
	const out = {};
	for ( const key of changed ) {
		const value = values[ key ];
		if ( SECRET_KEYS.includes( key ) && ! value ) {
			continue;
		}
		out[ key ] = value;
	}
	return out;
}

/**
 * The error summary title: "Fix 2 settings to save. Each one is marked below."
 *
 * @param {number} count Fields with an error.
 * @return {string} Title.
 */
export function errorSummaryTitle( count ) {
	return sprintf(
		/* translators: %d: number of settings with an error. */
		_n(
			'Fix %d setting to save. It’s marked below.',
			'Fix %d settings to save. Each one is marked below.',
			count,
			'editorialorbit'
		),
		count
	);
}

/**
 * The control id of a field, for the error summary links.
 *
 * @param {string} key Field key.
 * @return {string} DOM id.
 */
export const fieldId = ( key ) => `eo-storage-${ key.replace( /_/g, '-' ) }`;

/**
 * Field errors as summary items, in screen order.
 *
 * @param {Object<string, string>} errors Key => message.
 * @param {Object<string, string>} labels Key => field label.
 * @return {Array<{fieldId: string, message: string}>} Items.
 */
export function summaryItems( errors, labels ) {
	const order = [ 'provider', 'offload_enabled', 'offload_mode' ].concat(
		ADVANCED_KEYS
	);
	return Object.keys( errors || {} )
		.sort( ( a, b ) => {
			const ia = order.indexOf( a );
			const ib = order.indexOf( b );
			return ( ia < 0 ? 99 : ia ) - ( ib < 0 ? 99 : ib );
		} )
		.map( ( key ) => ( {
			fieldId: fieldId( key ),
			message: labels[ key ]
				? `${ labels[ key ] }: ${ errors[ key ] }`
				: errors[ key ],
		} ) );
}

/**
 * Whether any error sits in the Advanced fold (so it opens).
 *
 * @param {Object} errors Key => message.
 * @return {boolean} Yes.
 */
export const advancedHasError = ( errors ) =>
	Object.keys( errors || {} ).some( ( key ) =>
		ADVANCED_KEYS.includes( key )
	);

/**
 * "08:12" today, otherwise "3 Dec, 08:12", in the browser's locale.
 *
 * @param {string} iso  ISO date-time.
 * @param {Date}   now  Now.
 * @param {string} [lc] Locale.
 * @return {string} Text.
 */
export function checkedAt( iso, now = new Date(), lc = undefined ) {
	const at = new Date( iso );
	if ( Number.isNaN( at.getTime() ) ) {
		return '';
	}
	const time = new Intl.DateTimeFormat( lc, {
		hour: '2-digit',
		minute: '2-digit',
	} ).format( at );
	if ( at.toDateString() === now.toDateString() ) {
		return time;
	}
	const day = new Intl.DateTimeFormat( lc, {
		day: 'numeric',
		month: 'short',
	} ).format( at );
	return `${ day }, ${ time }`;
}

/**
 * The connection line: one status word plus "Cloudflare R2 · checked 08:12".
 *
 * @param {Object|null} status   `GET /storage/status`.
 * @param {string}      provider Saved provider.
 * @param {Date}        [now]    Now.
 * @return {{state: ('connected'|'failed'|'unchecked'|'incomplete'|'keys'), label: string, detail: string}} Summary.
 */
export function connectionSummary( status, provider, now = new Date() ) {
	if ( status?.keys_unreadable ) {
		return {
			state: 'keys',
			label: __( 'Keys can’t be read', 'editorialorbit' ),
			detail: __(
				'The site’s security keys changed. Re-enter your access keys.',
				'editorialorbit'
			),
		};
	}
	if ( ! status?.configured ) {
		return {
			state: 'incomplete',
			label: __( 'Not connected', 'editorialorbit' ),
			detail: __(
				'Add your storage details under Advanced, then check the connection.',
				'editorialorbit'
			),
		};
	}
	const name = providerName( provider );
	const test = status.last_test;
	if ( ! test ) {
		return {
			state: 'unchecked',
			label: __( 'Not checked yet', 'editorialorbit' ),
			detail: name,
		};
	}
	const when = checkedAt( test.at, now );
	const detail = when
		? sprintf(
				/* translators: 1: provider name, 2: time of the last check. */
				__( '%1$s · checked %2$s', 'editorialorbit' ),
				name,
				when
		  )
		: name;
	return test.passed
		? {
				state: 'connected',
				label: __( 'Connected', 'editorialorbit' ),
				detail,
		  }
		: {
				state: 'failed',
				label: __( 'Not working', 'editorialorbit' ),
				detail,
		  };
}

/**
 * The name of a test step (TC-STO-004).
 *
 * @param {string} step `put`, `get`, `public_url`, `cdn` or `delete`.
 * @return {string} Name.
 */
export function stepName( step ) {
	switch ( step ) {
		case 'put':
			return __( 'Upload a test file', 'editorialorbit' );
		case 'get':
			return __( 'Read it back', 'editorialorbit' );
		case 'public_url':
			return __( 'Open its public address', 'editorialorbit' );
		case 'cdn':
			return __( 'Open it through the CDN', 'editorialorbit' );
		case 'delete':
			return __( 'Delete the test file', 'editorialorbit' );
	}
	return step;
}

/**
 * Test steps as rows with "Passed", "Failed" or "Skipped" text, the error code and the hint.
 *
 * @param {Array} steps `steps` from `POST /storage/test`.
 * @return {Array<{id: string, name: string, state: ('passed'|'failed'|'skipped'), word: string, code: string, message: string, hint: string}>} Rows.
 */
export function stepRows( steps ) {
	return ( Array.isArray( steps ) ? steps : [] ).map( ( step ) => {
		let state = 'skipped';
		if ( step.passed === true ) {
			state = 'passed';
		} else if ( step.passed === false ) {
			state = 'failed';
		}
		const words = {
			passed: __( 'Passed', 'editorialorbit' ),
			failed: __( 'Failed', 'editorialorbit' ),
			skipped: __( 'Skipped', 'editorialorbit' ),
		};
		return {
			id: String( step.step ),
			name: stepName( step.step ),
			state,
			word: words[ state ],
			code: step.code ? String( step.code ) : '',
			status: step.http_status ? Number( step.http_status ) : 0,
			message: step.message ? String( step.message ) : '',
			hint: step.hint ? String( step.hint ) : '',
		};
	} );
}

const number = ( value ) =>
	new Intl.NumberFormat().format( Math.max( 0, Number( value ) || 0 ) );

/**
 * "about 18 minutes left", "less than a minute left", or ''.
 *
 * @param {number|null} seconds Estimate.
 * @return {string} Text.
 */
export function etaText( seconds ) {
	if ( ! seconds || seconds <= 0 ) {
		return '';
	}
	if ( seconds < 60 ) {
		return __( 'less than a minute left', 'editorialorbit' );
	}
	if ( seconds < 3600 ) {
		const minutes = Math.round( seconds / 60 );
		return sprintf(
			/* translators: %d: minutes. */
			_n(
				'about %d minute left',
				'about %d minutes left',
				minutes,
				'editorialorbit'
			),
			minutes
		);
	}
	const hours = Math.round( seconds / 3600 );
	return sprintf(
		/* translators: %d: hours. */
		_n(
			'about %d hour left',
			'about %d hours left',
			hours,
			'editorialorbit'
		),
		hours
	);
}

/**
 * The progress of a background job (bulk offload or copy back) for a ProgressBar.
 *
 * @param {Object} job    `{state, done, remaining, failed, eta_seconds}`.
 * @param {string} [verb] "moved" or "copied".
 * @return {{value: number, max: number, valueText: string, line: string, running: boolean, paused: boolean}} Progress.
 */
export function jobProgress( job, verb = 'moved' ) {
	const done = Math.max( 0, Number( job?.done ) || 0 );
	const failed = Math.max( 0, Number( job?.failed ) || 0 );
	const remaining = Math.max( 0, Number( job?.remaining ) || 0 );
	const max = done + failed + remaining;
	const valueText = sprintf(
		/* translators: 1: files done, 2: all files. */
		__( '%1$s of %2$s files', 'editorialorbit' ),
		number( done ),
		number( max )
	);
	const head =
		verb === 'copied'
			? sprintf(
					/* translators: 1: files copied back, 2: all files. */
					__( '%1$s of %2$s copied back', 'editorialorbit' ),
					number( done ),
					number( max )
			  )
			: sprintf(
					/* translators: 1: files moved, 2: all files. */
					__( '%1$s of %2$s moved', 'editorialorbit' ),
					number( done ),
					number( max )
			  );
	const running = job?.state === 'running';
	const paused = job?.state === 'paused';
	let tail = '';
	if ( running ) {
		tail = etaText( job?.eta_seconds );
	} else if ( paused ) {
		tail = __( 'paused', 'editorialorbit' );
	}
	return {
		value: done,
		max,
		valueText,
		line: tail ? `${ head } · ${ tail }` : head,
		running,
		paused,
	};
}

/**
 * Whether a job is still going, so the status is polled.
 *
 * @param {Object|null} status `GET /storage/status`.
 * @return {boolean} Running.
 */
export const jobRunning = ( status ) =>
	status?.bulk?.state === 'running' || status?.copy_back?.state === 'running';

/**
 * The idle line for files on this server: "4,160 files aren't in storage yet".
 *
 * @param {Object} totals `{attachments, offloaded, failed, local_only}`.
 * @return {string} Text.
 */
export function localFilesText( totals ) {
	const all = Math.max( 0, Number( totals?.attachments ) || 0 );
	if ( ! all ) {
		return __( 'No media files yet.', 'editorialorbit' );
	}
	const moved = Math.max( 0, Number( totals?.offloaded ) || 0 );
	const left = Math.max( 0, all - moved );
	if ( ! left ) {
		return sprintf(
			/* translators: %s: number of files. */
			_n(
				'All %s file is in storage.',
				'All %s files are in storage.',
				all,
				'editorialorbit'
			),
			number( all )
		);
	}
	return sprintf(
		/* translators: 1: files not moved yet, 2: all files. */
		__( '%1$s of %2$s files aren’t in storage yet.', 'editorialorbit' ),
		number( left ),
		number( all )
	);
}

/**
 * "3 files couldn't be moved".
 *
 * @param {number} count Errors.
 * @return {string} Text.
 */
export function errorsText( count ) {
	return sprintf(
		/* translators: %s: number of files. */
		_n(
			'%s file couldn’t be moved',
			'%s files couldn’t be moved',
			count,
			'editorialorbit'
		),
		number( count )
	);
}

/**
 * The paused banner: why moving stopped and what to do (TC-STO-003d, TC-STO-008c).
 *
 * @param {Object|null} status `GET /storage/status`.
 * @return {{title: string, text: string, reenter: boolean}|null} Banner, or null when not paused.
 */
export function pausedBanner( status ) {
	if ( ! status ) {
		return null;
	}
	if ( status.keys_unreadable || status.paused_reason === 'keys' ) {
		return {
			title: __(
				'Moving files paused: re-enter your keys',
				'editorialorbit'
			),
			text: __(
				'The site’s security keys changed, so the saved access keys can’t be read. New uploads stay on this server until you re-enter them.',
				'editorialorbit'
			),
			reenter: true,
		};
	}
	if ( status.paused ) {
		return {
			title: __(
				'Moving files paused: check your keys',
				'editorialorbit'
			),
			text: __(
				'Storage refused the access keys several times in a row. New uploads stay on this server. Fix the keys, check the connection, then resume.',
				'editorialorbit'
			),
			reenter: false,
		};
	}
	return null;
}

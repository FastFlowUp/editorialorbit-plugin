/**
 * Reports and Backups on Settings › EditorialOrbit Cloud (M8-T20, M8-T21): plain helpers the
 * cards use, kept apart so Jest can check them without a browser.
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/** The editorial tables a backup holds, with the names people see (ux-guidelines §3). */
export const TABLE_LABELS = {
	tasks: () => __( 'Tasks', 'editorialorbit' ),
	task_campaigns: () => __( 'Tasks in campaigns', 'editorialorbit' ),
	task_links: () => __( 'Related tasks', 'editorialorbit' ),
	watchers: () => __( 'Followers', 'editorialorbit' ),
	campaigns: () => __( 'Campaigns', 'editorialorbit' ),
	workflows: () => __( 'Workflows', 'editorialorbit' ),
	workflow_versions: () => __( 'Workflow versions', 'editorialorbit' ),
	steps: () => __( 'Steps', 'editorialorbit' ),
	workflow_runs: () => __( 'Task workflows', 'editorialorbit' ),
	step_runs: () => __( 'Task steps', 'editorialorbit' ),
	step_reviews: () => __( 'Reviews', 'editorialorbit' ),
	briefs: () => __( 'Briefs', 'editorialorbit' ),
	comments: () => __( 'Comments', 'editorialorbit' ),
	contents: () => __( 'Drafts', 'editorialorbit' ),
	content_versions: () => __( 'Versions', 'editorialorbit' ),
	templates: () => __( 'Templates', 'editorialorbit' ),
	label_types: () => __( 'Labels', 'editorialorbit' ),
	object_terms: () => __( 'Labels on tasks', 'editorialorbit' ),
	fields: () => __( 'Custom fields', 'editorialorbit' ),
	field_values: () => __( 'Custom field values', 'editorialorbit' ),
};

/**
 * @param {string} table Table key.
 * @return {string} Name people see.
 */
export function tableLabel( table ) {
	return TABLE_LABELS[ table ] ? TABLE_LABELS[ table ]() : table;
}

/**
 * @param {number} bytes Size.
 * @return {string} "1.2 MB", "840 KB".
 */
export function formatSize( bytes ) {
	const n = Number( bytes ) || 0;
	if ( n >= 1024 * 1024 ) {
		return sprintf(
			/* translators: %s: size in megabytes. */
			__( '%s MB', 'editorialorbit' ),
			( n / 1024 / 1024 ).toFixed( 1 )
		);
	}
	return sprintf(
		/* translators: %s: size in kilobytes. */
		__( '%s KB', 'editorialorbit' ),
		Math.max( 1, Math.round( n / 1024 ) )
	);
}

/**
 * The date an administrator types to confirm a restore: the backup's day in site time, as the
 * server works it out (`date` from the dry run).
 *
 * @param {Object|null} dryRun `POST /cloud/backups/{id}/dry-run`.
 * @return {string} YYYY-MM-DD, or ''.
 */
export function confirmDate( dryRun ) {
	return typeof dryRun?.date === 'string' ? dryRun.date : '';
}

/**
 * Whether the typed text confirms the restore.
 *
 * @param {Object|null} dryRun Dry run.
 * @param {string}      typed  Typed text.
 * @return {boolean} Confirmed.
 */
export function confirms( dryRun, typed ) {
	const date = confirmDate( dryRun );
	return date !== '' && String( typed || '' ).trim() === date;
}

/**
 * The dry run as rows for the table, tables with nothing in the backup or now left out.
 *
 * @param {Object|null} dryRun Dry run.
 * @return {Array<{table: string, label: string, backup: number, now: number, back: number, away: number}>} Rows.
 */
export function dryRunRows( dryRun ) {
	const tables = dryRun?.tables || {};
	return Object.keys( tables )
		.map( ( table ) => ( {
			table,
			label: tableLabel( table ),
			backup: Number( tables[ table ]?.backup || 0 ),
			now: Number( tables[ table ]?.now || 0 ),
			back: Number( tables[ table ]?.comes_back || 0 ),
			away: Number( tables[ table ]?.goes_away || 0 ),
		} ) )
		.filter( ( row ) => row.backup > 0 || row.now > 0 );
}

/**
 * One sentence on what a restore changes.
 *
 * @param {Object|null} dryRun Dry run.
 * @return {string} Sentence.
 */
export function dryRunSummary( dryRun ) {
	const rows = dryRunRows( dryRun );
	const back = rows.reduce( ( n, row ) => n + row.back, 0 );
	const away = rows.reduce( ( n, row ) => n + row.away, 0 );
	if ( back === 0 && away === 0 ) {
		return __(
			'Nothing was added or deleted since this backup; changed items go back to how they were.',
			'editorialorbit'
		);
	}
	return [
		back > 0
			? sprintf(
					/* translators: %s: number of items. */
					_n(
						'%s item deleted since the backup comes back.',
						'%s items deleted since the backup come back.',
						back,
						'editorialorbit'
					),
					back.toLocaleString()
			  )
			: '',
		away > 0
			? sprintf(
					/* translators: %s: number of items. */
					_n(
						'%s item added since the backup goes away.',
						'%s items added since the backup go away.',
						away,
						'editorialorbit'
					),
					away.toLocaleString()
			  )
			: '',
	]
		.filter( Boolean )
		.join( ' ' );
}

/**
 * What triggered a backup, for people.
 *
 * @param {string} trigger `nightly`, `manual`, `before_restore`.
 * @return {string} Label.
 */
export function triggerLabel( trigger ) {
	switch ( trigger ) {
		case 'nightly':
			return __( 'Nightly', 'editorialorbit' );
		case 'manual':
			return __( 'Backed up now', 'editorialorbit' );
		case 'before_restore':
			return __( 'Before a restore', 'editorialorbit' );
		default:
			return trigger || '';
	}
}

/**
 * The Reports connection in one line.
 *
 * @param {Object|null} google `google` from `GET /cloud/reports`.
 * @return {{tone: string, text: string}} Badge tone and text.
 */
export function reportsStatus( google ) {
	if ( ! google?.connected ) {
		return {
			tone: 'neutral',
			text: __( 'Google not connected', 'editorialorbit' ),
		};
	}
	if ( google.status === 'revoked' ) {
		return {
			tone: 'error',
			text: __( 'Google access removed', 'editorialorbit' ),
		};
	}
	if ( google.status === 'failing' ) {
		return { tone: 'warn', text: __( 'Not updating', 'editorialorbit' ) };
	}
	if ( ! google.ga4_property && ! google.gsc_site ) {
		return {
			tone: 'warn',
			text: __( 'Choose a property', 'editorialorbit' ),
		};
	}
	return { tone: 'ok', text: __( 'Connected', 'editorialorbit' ) };
}

/**
 * The message after coming back from Google's consent (`?eorb_cloud_reports=`).
 *
 * @param {string} result `connected`, `cancelled`, `no_refresh_token`, `scopes`, `failed`.
 * @return {{variant: string, message: string}|null} Toast, or null.
 */
export function returnMessage( result ) {
	switch ( result ) {
		case 'connected':
			return {
				variant: 'success',
				message: __(
					'Google connected. Choose the property to report on.',
					'editorialorbit'
				),
			};
		case 'cancelled':
			return {
				variant: 'info',
				message: __( 'Google wasn’t connected.', 'editorialorbit' ),
			};
		case 'scopes':
			return {
				variant: 'error',
				message: __(
					'Allow access to Analytics and Search Console to use Reports.',
					'editorialorbit'
				),
			};
		case 'no_refresh_token':
		case 'failed':
			return {
				variant: 'error',
				message: __(
					'Google couldn’t be connected. Try again.',
					'editorialorbit'
				),
			};
		default:
			return null;
	}
}

/**
 * Settings › Import helpers (SCR-IMP-01, SCR-IMP-02): plain words for runs, results and
 * totals. Pure functions, so the screen and its tests share them.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { dateI18n } from '@wordpress/date';

/**
 * Report keys in the order they are imported (importer-bundle.md §2.3), with plain names
 * (ux-guidelines.md §3: "Sets of steps", "Where to publish").
 *
 * @return {Array<[string, string]>} Key and label.
 */
export function entityLabels() {
	return [
		[ 'labels', __( 'Label types', 'editorialorbit' ) ],
		[ 'label_terms', __( 'Labels', 'editorialorbit' ) ],
		[ 'fields', __( 'Custom fields', 'editorialorbit' ) ],
		[ 'users', __( 'People', 'editorialorbit' ) ],
		[ 'teams', __( 'Teams', 'editorialorbit' ) ],
		[ 'workflows', __( 'Sets of steps', 'editorialorbit' ) ],
		[ 'campaigns', __( 'Campaigns', 'editorialorbit' ) ],
		[ 'assets', __( 'Files', 'editorialorbit' ) ],
		[ 'campaign_files', __( 'Campaign files', 'editorialorbit' ) ],
		[ 'tasks', __( 'Tasks', 'editorialorbit' ) ],
		[ 'task_links', __( 'Related tasks', 'editorialorbit' ) ],
		[ 'watchers', __( 'Watchers', 'editorialorbit' ) ],
		[ 'briefs', __( 'Briefs', 'editorialorbit' ) ],
		[ 'comments', __( 'Comments', 'editorialorbit' ) ],
		[ 'publish_targets', __( 'Where to publish', 'editorialorbit' ) ],
		[ 'history', __( 'History entries', 'editorialorbit' ) ],
	];
}

/**
 * The plain name of a report key.
 *
 * @param {string} key Key.
 * @return {string} Name.
 */
export function entityLabel( key ) {
	const found = entityLabels().find( ( [ name ] ) => name === key );
	return found ? found[ 1 ] : key;
}

/**
 * Where a run came from, in words.
 *
 * @param {Object} run Run from `GET /import`.
 * @return {string} "From CMP", "From a spreadsheet"…
 */
export function sourceLabel( run ) {
	const platform = run?.source?.platform || '';
	if ( platform === 'optimizely_cmp' ) {
		return __( 'From CMP', 'editorialorbit' );
	}
	if ( platform === 'csv' ) {
		return __( 'From a spreadsheet', 'editorialorbit' );
	}
	return __( 'Import', 'editorialorbit' );
}

/**
 * "From CMP · 3 Nov": the run's name in the list and the heading.
 *
 * @param {Object} run Run.
 * @return {string} Title.
 */
export function runTitle( run ) {
	const when = run?.started_at || run?.created_at;
	return when
		? `${ sourceLabel( run ) } · ${ dateI18n( 'j M', when ) }`
		: sourceLabel( run );
}

/**
 * Whether a run is still working.
 *
 * @param {Object} run Run.
 * @return {boolean} Running.
 */
export function isRunning( run ) {
	return [ 'uploading', 'validating', 'validated', 'importing' ].includes(
		run?.status
	);
}

/**
 * The result of a run as a tone and a sentence (SCR-IMP-01 "Result" column).
 *
 * @param {Object} run Run with `counts`.
 * @return {{tone: string, text: string}} Badge tone (`ok`, `warn`, `error`, `neutral`) and words.
 */
export function runResult( run ) {
	const failed = run?.counts?.failed || 0;
	switch ( run?.status ) {
		case 'uploading':
			return {
				tone: 'neutral',
				text: __( 'Uploading', 'editorialorbit' ),
			};
		case 'validating':
		case 'validated':
			return {
				tone: 'neutral',
				text: __( 'Checking the bundle', 'editorialorbit' ),
			};
		case 'importing':
			return {
				tone: 'neutral',
				text: __( 'Importing', 'editorialorbit' ),
			};
		case 'cancelled':
			return {
				tone: 'off',
				text: __( 'Cancelled', 'editorialorbit' ),
			};
		case 'failed':
			return {
				tone: 'error',
				text: __( 'Stopped · nothing was imported', 'editorialorbit' ),
			};
		case 'done':
			if ( run.dry_run ) {
				return failed > 0
					? {
							tone: 'warn',
							text: sprintf(
								/* translators: %d: records that would fail. */
								_n(
									'Test run · %d would fail',
									'Test run · %d would fail',
									failed,
									'editorialorbit'
								),
								failed
							),
					  }
					: {
							tone: 'ok',
							text: __( 'Test passed', 'editorialorbit' ),
					  };
			}
			return failed > 0
				? {
						tone: 'warn',
						text: sprintf(
							/* translators: %d: records that couldn't be imported. */
							_n(
								'Finished · %d couldn’t be imported',
								'Finished · %d couldn’t be imported',
								failed,
								'editorialorbit'
							),
							failed
						),
				  }
				: { tone: 'ok', text: __( 'Finished', 'editorialorbit' ) };
		default:
			return { tone: 'neutral', text: run?.status || '' };
	}
}

/**
 * The second line of a run in the list.
 *
 * @param {Object} run Run.
 * @return {string} "Test run · nothing was saved", or what it brought.
 */
export function runSubtitle( run ) {
	if ( run?.dry_run ) {
		return __( 'Test run · nothing was saved', 'editorialorbit' );
	}
	const imported = run?.counts?.imported || 0;
	if ( run?.status === 'done' && imported > 0 ) {
		return sprintf(
			/* translators: %s: number of records imported. */
			_n(
				'%s item imported',
				'%s items imported',
				imported,
				'editorialorbit'
			),
			imported.toLocaleString()
		);
	}
	return run?.filename || '';
}

/**
 * Rows of the "What was imported" table: known keys first, in import order, then others.
 * Rows where nothing happened are left out.
 *
 * @param {Object<string, Object>} totals Entity → counts.
 * @return {Array<{key: string, label: string, imported: number, created: number, updated: number, skipped: number, failed: number, conflicts: number}>} Rows.
 */
export function totalRows( totals = {} ) {
	const keys = entityLabels().map( ( [ key ] ) => key );
	const ordered = [
		...keys.filter( ( key ) => totals[ key ] ),
		...Object.keys( totals ).filter( ( key ) => ! keys.includes( key ) ),
	];
	return ordered
		.filter( ( key ) => key !== 'users' )
		.map( ( key ) => {
			const row = totals[ key ] || {};
			const created = Number( row.created || 0 );
			const updated = Number( row.updated || 0 );
			return {
				key,
				label: entityLabel( key ),
				imported: created + updated,
				created,
				updated,
				skipped: Number( row.skipped || 0 ),
				failed: Number( row.failed || 0 ),
				conflicts: Number( row.conflicts || 0 ),
			};
		} )
		.filter(
			( row ) =>
				row.imported + row.skipped + row.failed + row.conflicts > 0
		);
}

/**
 * The summary sentence under the heading (SCR-IMP-02).
 *
 * @param {Object}  totals Entity → counts.
 * @param {boolean} dryRun Test run.
 * @return {string} "Imported 1,086 items · 3 couldn’t be imported · 47 skipped."
 */
export function summarySentence( totals = {}, dryRun = false ) {
	const rows = totalRows( totals );
	const sum = ( key ) =>
		rows.reduce( ( total, row ) => total + row[ key ], 0 );
	const parts = [];
	const created = sum( 'created' );
	const updated = sum( 'updated' );
	if ( dryRun ) {
		parts.push(
			sprintf(
				/* translators: 1: new records, 2: changed records. */
				__( 'Would add %1$s and update %2$s', 'editorialorbit' ),
				created.toLocaleString(),
				updated.toLocaleString()
			)
		);
	} else {
		parts.push(
			sprintf(
				/* translators: %s: number of records imported. */
				_n(
					'Imported %s item',
					'Imported %s items',
					created + updated,
					'editorialorbit'
				),
				( created + updated ).toLocaleString()
			)
		);
	}
	const failed = sum( 'failed' );
	if ( failed > 0 ) {
		parts.push(
			sprintf(
				/* translators: %s: number of records. */
				_n(
					'%s couldn’t be imported',
					'%s couldn’t be imported',
					failed,
					'editorialorbit'
				),
				failed.toLocaleString()
			)
		);
	}
	const skipped = sum( 'skipped' );
	if ( skipped > 0 ) {
		parts.push(
			sprintf(
				/* translators: %s: number of records. */
				__( '%s unchanged', 'editorialorbit' ),
				skipped.toLocaleString()
			)
		);
	}
	const conflicts = sum( 'conflicts' );
	if ( conflicts > 0 ) {
		parts.push(
			sprintf(
				/* translators: %s: number of records. */
				_n(
					'%s kept as edited here',
					'%s kept as edited here',
					conflicts,
					'editorialorbit'
				),
				conflicts.toLocaleString()
			)
		);
	}
	return `${ parts.join( ' · ' ) }.`;
}

/**
 * Progress rows while a run works: phases with records.
 *
 * @param {Object<string, Object>} progress Phase → `{done, total}`.
 * @return {Array<{key: string, label: string, done: number, total: number}>} Rows.
 */
export function progressRows( progress = {} ) {
	return Object.entries( progress || {} )
		.filter( ( [ , row ] ) => row && Number( row.total ) > 0 )
		.map( ( [ key, row ] ) => ( {
			key,
			label: entityLabel( key ),
			done: Number( row.done || 0 ),
			total: Number( row.total || 0 ),
		} ) );
}

/**
 * The WP-CLI command shown under "For developers".
 *
 * @param {boolean} dryRun Test run first.
 * @return {string} Command.
 */
export function cliCommand( dryRun = false ) {
	return `wp editorialorbit import bundle.zip --user=<your-login>${
		dryRun ? ' --dry-run' : ''
	}`;
}

/**
 * The URL of a run's results (`&job=`), or the list (no ID).
 *
 * @param {string}      href Current URL.
 * @param {number|null} id   Run ID.
 * @return {string} URL.
 */
export function jobUrl( href, id ) {
	const url = new URL( href );
	if ( id ) {
		url.searchParams.set( 'job', String( id ) );
	} else {
		url.searchParams.delete( 'job' );
	}
	return url.toString();
}

/**
 * Records "no longer in CMP", one row per type: how many and a few source IDs.
 *
 * @param {Array<{entity: string, source_id: string}>} rows Report rows.
 * @param {number}                                     max  Examples per type.
 * @return {Array<{rowId: string, item: string, count: number, examples: string}>} Rows.
 */
export function groupMissing( rows = [], max = 3 ) {
	const groups = new Map();
	for ( const row of rows || [] ) {
		const list = groups.get( row.entity ) || [];
		list.push( row.source_id );
		groups.set( row.entity, list );
	}
	return Array.from( groups.entries() ).map( ( [ entity, ids ] ) => ( {
		rowId: entity,
		item: entityLabel( entity ),
		count: ids.length,
		examples:
			ids.slice( 0, max ).join( ', ' ) +
			( ids.length > max ? ', …' : '' ),
	} ) );
}

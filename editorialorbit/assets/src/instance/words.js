/**
 * Shared words for the safe-mode banner and the "What is this site?" dialog (SCR-CORE-06,
 * SCR-CORE-07). UI words: "address", "paused", "connections"; never "safe mode" or "URL".
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * An environment as people read it.
 *
 * @param {string} environment `production`, `staging`, `development` or `local`.
 * @return {string} Label.
 */
export function environmentLabel( environment ) {
	switch ( environment ) {
		case 'staging':
			return __( 'Staging', 'editorialorbit' );
		case 'development':
			return __( 'Development', 'editorialorbit' );
		case 'local':
			return __( 'Local', 'editorialorbit' );
		case 'production':
			return __( 'Production', 'editorialorbit' );
		default:
			return '';
	}
}

/**
 * "7 scheduled tasks · 2 connected sites · 12 emails · 30 background jobs", leaving out
 * what is zero; '' when nothing is paused.
 *
 * @param {Object} counts `{scheduled_tasks, connected_sites, emails, jobs}`.
 * @return {string} Summary.
 */
export function pausedSummary( counts ) {
	if ( ! counts ) {
		return '';
	}
	const parts = [];
	if ( counts.scheduled_tasks > 0 ) {
		parts.push(
			sprintf(
				/* translators: %d: number of scheduled tasks. */
				_n(
					'%d scheduled task',
					'%d scheduled tasks',
					counts.scheduled_tasks,
					'editorialorbit'
				),
				counts.scheduled_tasks
			)
		);
	}
	if ( counts.connected_sites > 0 ) {
		parts.push(
			sprintf(
				/* translators: %d: number of connected sites. */
				_n(
					'%d connected site',
					'%d connected sites',
					counts.connected_sites,
					'editorialorbit'
				),
				counts.connected_sites
			)
		);
	}
	if ( counts.emails > 0 ) {
		parts.push(
			sprintf(
				/* translators: %d: number of emails waiting. */
				_n( '%d email', '%d emails', counts.emails, 'editorialorbit' ),
				counts.emails
			)
		);
	}
	if ( counts.jobs > 0 ) {
		parts.push(
			sprintf(
				/* translators: %d: number of background jobs. */
				_n(
					'%d background job',
					'%d background jobs',
					counts.jobs,
					'editorialorbit'
				),
				counts.jobs
			)
		);
	}
	return parts.join( ' · ' );
}

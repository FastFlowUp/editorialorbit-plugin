/**
 * Plain words for Connection problems (SCR-HUB-04, EO-HUB-015, connector-protocol.md §11).
 */
import { __ } from '@wordpress/i18n';

/**
 * The title of a problem, by its code.
 *
 * @param {string} code Code.
 * @return {string} Title.
 */
export function problemTitle( code ) {
	const titles = {
		site_unreachable: __( 'Can’t reach the site', 'editorialorbit' ),
		site_unpaired: __(
			'Site stopped trusting this site',
			'editorialorbit'
		),
		site_url_changed: __( 'Site’s address changed', 'editorialorbit' ),
		connector_outdated: __(
			'EditorialOrbit needs an update on the site',
			'editorialorbit'
		),
		push_rejected: __(
			'The site didn’t accept the post',
			'editorialorbit'
		),
		slug_conflict: __( 'Web address was taken', 'editorialorbit' ),
		media_failed: __(
			'Featured image didn’t reach the site',
			'editorialorbit'
		),
		seo_write_failed: __(
			'Search details weren’t saved',
			'editorialorbit'
		),
		mapping_broken: __(
			'Category or author doesn’t exist on the site',
			'editorialorbit'
		),
		webhook_invalid: __(
			'A message from the site was refused',
			'editorialorbit'
		),
		drift_detected: __( 'Changed on the site', 'editorialorbit' ),
		preview_failed: __( 'Preview couldn’t be made', 'editorialorbit' ),
		environment_blocked: __(
			'Not sent: this is a staging site',
			'editorialorbit'
		),
		repair_approval_pending: __(
			'Waiting for the site to approve the new address',
			'editorialorbit'
		),
		site_in_safe_mode: __( 'The site is paused', 'editorialorbit' ),
	};
	return titles[ code ] || __( 'Connection problem', 'editorialorbit' );
}

/**
 * Whether a problem is informational (shown with a warning mark, not an error mark).
 *
 * @param {Object} row Problem.
 * @return {boolean} Informational.
 */
export function isInfo( row ) {
	return (
		Boolean( row?.info ) ||
		[
			'drift_detected',
			'environment_blocked',
			'mapping_broken',
			'slug_conflict',
		].includes( row?.code )
	);
}

/**
 * The query for `GET /integration-errors`.
 *
 * @param {{status: string, site: string, page: number}} state Filters.
 * @return {Object} Query.
 */
export function problemsQuery( state ) {
	return {
		status: state.status === 'resolved' ? 'resolved' : 'open',
		site_id: state.site ? Number( state.site ) : undefined,
		page: state.page || 1,
		per_page: 50,
	};
}

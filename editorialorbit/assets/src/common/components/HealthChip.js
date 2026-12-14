/**
 * HealthChip (EO-PLAN-014): a campaign's health as a pill: On track, At risk, Off track.
 * Accepts the API's `on_track` / `at_risk` / `off_track` and Orbit UI's hyphenated slugs.
 * Shows nothing without a health value. A manual override adds "(set by hand)" to the tooltip.
 *
 *   <HealthChip health={ campaign.health } manual={ campaign.health_manual } />
 */
import { __ } from '@wordpress/i18n';
import { StatusPill } from '@editorialorbit/ui';

/**
 * The Orbit UI health slug.
 *
 * @param {string|null|undefined} health `on_track`, `at-risk`, …
 * @return {string} `on-track`, `at-risk` or `off-track`; '' when unknown.
 */
export function healthSlug( health ) {
	const slug = String( health || '' ).replace( /_/g, '-' );
	return [ 'on-track', 'at-risk', 'off-track' ].includes( slug ) ? slug : '';
}

/**
 * @param {Object}    props
 * @param {string}    props.health   Health value.
 * @param {boolean}   [props.manual] Set by hand instead of automatically.
 * @param {string}    [props.note]   The owner's note, shown in the tooltip.
 * @param {'sm'|'md'} [props.size]   Size.
 */
export function HealthChip( {
	health,
	manual = false,
	note,
	size = 'sm',
	...rest
} ) {
	const slug = healthSlug( health );
	if ( ! slug ) {
		return null;
	}
	const parts = [
		note,
		manual ? __( 'Set by hand', 'editorialorbit' ) : '',
	].filter( Boolean );
	return (
		<StatusPill
			variant="health"
			status={ slug }
			size={ size }
			tooltip={ parts.length ? parts.join( ' · ' ) : undefined }
			{ ...rest }
		/>
	);
}

export default HealthChip;

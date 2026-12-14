<?php
/**
 * Plain labels for `sso.*` and `scim.*` Activity log rows (EO-SSO-014, sso.md §9).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Sso\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Added through `eorb_activity_labels`; the rows sit in the "Sign-in and accounts" filter group
 * (AuthEvents::filter_group(), prefixes `auth.`, `sso.`, `scim.`).
 */
final class SsoActivityLabels {

	/**
	 * `eorb_activity_labels`.
	 *
	 * @param mixed $labels Labels.
	 * @return mixed
	 */
	public static function filter( $labels ) {
		return is_array( $labels ) ? array_merge( $labels, self::labels() ) : $labels;
	}

	/**
	 * Every label.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array(
			'sso.login'                      => __( 'Signed in with single sign-on', 'editorialorbit' ),
			'sso.login_failed'               => __( 'Couldn\'t sign in with single sign-on', 'editorialorbit' ),
			'sso.password_blocked'           => __( 'Password sign-in refused: single sign-on is required', 'editorialorbit' ),
			'sso.emergency_login'            => __( 'Used the emergency sign-in', 'editorialorbit' ),
			'sso.logout'                     => __( 'Signed out of single sign-on', 'editorialorbit' ),
			'sso.user_created'               => __( 'Account created on first sign-in', 'editorialorbit' ),
			'sso.user_linked'                => __( 'Account linked to the sign-in provider', 'editorialorbit' ),
			'sso.user_updated'               => __( 'Profile updated from the sign-in provider', 'editorialorbit' ),
			'sso.role_changed'               => __( 'Role or teams changed by group rules', 'editorialorbit' ),
			'sso.user_deactivated'           => __( 'Turned off access', 'editorialorbit' ),
			'sso.user_reactivated'           => __( 'Turned access back on', 'editorialorbit' ),
			'sso.tasks_reassigned'           => __( 'Handed on open work', 'editorialorbit' ),
			'sso.connection_created'         => __( 'Added a sign-in provider', 'editorialorbit' ),
			'sso.connection_updated'         => __( 'Changed a sign-in provider', 'editorialorbit' ),
			'sso.connection_activated'       => __( 'Turned on a sign-in provider', 'editorialorbit' ),
			'sso.connection_off'             => __( 'Turned off a sign-in provider', 'editorialorbit' ),
			'sso.connection_deleted'         => __( 'Removed a sign-in provider', 'editorialorbit' ),
			'sso.network_connection_changed' => __( 'Changed the network\'s sign-in provider', 'editorialorbit' ),
			'sso.metadata_refreshed'         => __( 'Updated provider settings from its metadata', 'editorialorbit' ),
			'sso.metadata_failed'            => __( 'Couldn\'t update provider settings', 'editorialorbit' ),
			'sso.certificate_added'          => __( 'Added a provider certificate', 'editorialorbit' ),
			'sso.certificate_removed'        => __( 'Removed a provider certificate', 'editorialorbit' ),
			'sso.certificate_expiring'       => __( 'A provider certificate expires soon', 'editorialorbit' ),
			'sso.sp_certificate_switched'    => __( 'Switched to the site\'s new certificate', 'editorialorbit' ),
			'sso.require_changed'            => __( 'Changed Require single sign-on', 'editorialorbit' ),
			'sso.emergency_admin_changed'    => __( 'Changed the emergency admin', 'editorialorbit' ),
			'sso.disabled_by_constant'       => __( 'Single sign-on is turned off in wp-config.php', 'editorialorbit' ),
			'sso.test_run'                   => __( 'Ran a test sign-in', 'editorialorbit' ),
			'scim.key_created'               => __( 'Created a provisioning key', 'editorialorbit' ),
			'scim.key_removed'               => __( 'Removed a provisioning key', 'editorialorbit' ),
			'scim.user_created'              => __( 'Account created by automatic account updates', 'editorialorbit' ),
			'scim.user_updated'              => __( 'Account updated by automatic account updates', 'editorialorbit' ),
			'scim.user_deactivated'          => __( 'Access turned off by automatic account updates', 'editorialorbit' ),
			'scim.user_deleted'              => __( 'Account unlinked by automatic account updates', 'editorialorbit' ),
			'scim.group_created'             => __( 'Group added by automatic account updates', 'editorialorbit' ),
			'scim.group_updated'             => __( 'Group changed by automatic account updates', 'editorialorbit' ),
			'scim.group_deleted'             => __( 'Group removed by automatic account updates', 'editorialorbit' ),
			'scim.group_member_added'        => __( 'Added to a group by automatic account updates', 'editorialorbit' ),
			'scim.group_member_removed'      => __( 'Removed from a group by automatic account updates', 'editorialorbit' ),
			'scim.request_refused'           => __( 'Refused an automatic account update', 'editorialorbit' ),
			'task.reassigned'                => __( 'Reassigned the task', 'editorialorbit' ),
		);
	}
}

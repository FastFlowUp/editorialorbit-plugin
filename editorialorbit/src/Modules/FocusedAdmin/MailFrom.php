<?php
/**
 * Email sender name and address (EO-ADM-008).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\FocusedAdmin;

defined( 'ABSPATH' ) || exit;

/**
 * `eorb_email_from`: while Focused admin is on, EditorialOrbit's emails come from the Branding
 * sender (it overrides the General tab's name). The filter runs only around EditorialOrbit's own
 * `wp_mail()` calls (`Core\Notifications\EmailFrom`), so WordPress's and other plugins' emails
 * keep their sender (TC-ADM-008c).
 */
final class MailFrom {

	/**
	 * Branding settings.
	 *
	 * @var BrandingSettings
	 */
	private BrandingSettings $settings;

	/**
	 * Build the sender.
	 *
	 * @param BrandingSettings $settings Branding settings.
	 */
	public function __construct( BrandingSettings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Hook the sender.
	 */
	public function register(): void {
		add_filter( 'eorb_email_from', array( $this, 'from' ), 20 );
	}

	/**
	 * `eorb_email_from`.
	 *
	 * @param mixed $from `{name, email}`.
	 * @return mixed
	 */
	public function from( $from ) {
		if ( ! is_array( $from ) || ! $this->settings->enabled() ) {
			return $from;
		}

		$name  = trim( str_replace( array( "\r", "\n" ), '', $this->settings->text( 'sender_name' ) ) );
		$email = $this->settings->text( 'sender_email' );

		if ( '' !== $name ) {
			$from['name'] = $name;
		}
		if ( '' !== $email && is_email( $email ) ) {
			$from['email'] = $email;
		}

		return $from;
	}
}

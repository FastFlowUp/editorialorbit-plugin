<?php
/**
 * The set-up after sign-in when a role requires it, and the wp-admin rules around it
 * (SCR-AUTH-05; auth.md §5.5; EO-AUTH-016, EO-AUTH-018, EO-AUTH-019).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\SignIn\TwoStep;

use EditorialOrbit\Core\Admin\OwnScreens;
use EditorialOrbit\Modules\SignIn\Login\LoginMessages;
use EditorialOrbit\Modules\SignIn\Login\SessionStarter;
use EditorialOrbit\Modules\SignIn\Mail\AuthEmail;
use EditorialOrbit\Modules\SignIn\Support\Halt;
use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * - `login_redirect` (99): someone whose role requires two-step and who hasn't set it up goes to
 *   `?action=eorb_two_step_setup` after signing in (grace starts then).
 * - `login_form_eorb_two_step_setup`: QR, key, first code, then the 10 backup codes (SCR-AUTH-05,
 *   plain HTML on the sign-in page). **Set up later ({n} days left)** while grace lasts.
 * - `admin_init` (1): after grace, every wp-admin page sends them to the set-up (the profile and
 *   AJAX stay open); cookie REST calls get `403 eorb_two_step_setup_required` (application
 *   passwords are unaffected). The emergency admin is never blocked.
 * - wp-admin banners: the grace reminder, "You have {n} backup codes left."
 */
class TwoStepSetup {

	/**
	 * The wp-login.php action.
	 */
	public const ACTION = 'eorb_two_step_setup';

	/**
	 * Two-step rules.
	 *
	 * @var TwoStepManager
	 */
	private TwoStepManager $manager;

	/**
	 * Build it.
	 *
	 * @param TwoStepManager $manager Two-step rules.
	 */
	public function __construct( TwoStepManager $manager ) {
		$this->manager = $manager;
	}

	/**
	 * Hook WordPress.
	 */
	public function register(): void {
		add_action( 'login_form_' . self::ACTION, array( $this, 'page' ) );
		add_filter( 'login_redirect', array( $this, 'after_sign_in' ), 99, 3 );
		add_action( 'wp_login', array( $this, 'start_grace' ), 30, 2 );
		add_action( 'admin_init', array( $this, 'enforce_admin' ), 1 );
		add_filter( 'rest_authentication_errors', array( $this, 'enforce_rest' ), 120 );
		add_action( 'admin_notices', array( $this, 'notices' ) );
	}

	/**
	 * `wp_login`: grace starts at the first sign-in after the rule.
	 *
	 * @param mixed $user_login Login name.
	 * @param mixed $user       The user.
	 */
	public function start_grace( $user_login, $user = null ): void {
		unset( $user_login );
		if ( $user instanceof WP_User && $this->manager->active() ) {
			$this->manager->roles()->on_sign_in( $user );
		}
	}

	/**
	 * `login_redirect` (99): the set-up first when the role requires it. The emergency admin is
	 * never held there (EO-AUTH-009): they land where they asked and get the set-up banner.
	 *
	 * @param mixed $redirect_to Where core would go.
	 * @param mixed $requested   What was asked for.
	 * @param mixed $user        The user, or an error.
	 * @return mixed
	 */
	public function after_sign_in( $redirect_to, $requested = '', $user = null ) {
		unset( $requested );
		if ( ! $user instanceof WP_User || ! is_string( $redirect_to ) || ! $this->manager->active() || ! $this->manager->roles()->pending( $user ) || $this->manager->roles()->is_emergency_admin( $user ) ) {
			return $redirect_to;
		}

		return self::url( $redirect_to );
	}

	/**
	 * The set-up page address with where to go afterwards.
	 *
	 * @param string $redirect_to Afterwards.
	 */
	public static function url( string $redirect_to = '' ): string {
		$args = array( 'action' => self::ACTION );
		if ( '' !== $redirect_to ) {
			$args['redirect_to'] = rawurlencode( $redirect_to );
		}

		return add_query_arg( $args, wp_login_url() );
	}

	/**
	 * `admin_init` (1): after the grace period, wp-admin waits for the set-up.
	 */
	public function enforce_admin(): void {
		if ( wp_doing_ajax() || ! is_user_logged_in() || ! $this->manager->active() ) {
			return;
		}
		$user = wp_get_current_user();
		if ( ! $this->manager->roles()->overdue( $user ) ) {
			return;
		}
		global $pagenow;
		if ( 'profile.php' === $pagenow ) {
			return;
		}

		Halt::redirect( self::url( admin_url() ) );
	}

	/**
	 * `rest_authentication_errors`: cookie REST calls wait for the set-up after grace.
	 *
	 * @param mixed $result Earlier result.
	 * @return mixed
	 */
	public function enforce_rest( $result ) {
		if ( null !== $result && true !== $result ) {
			return $result;
		}
		if ( ! is_user_logged_in() || ! $this->manager->active() ) {
			return $result;
		}
		if ( function_exists( 'rest_get_authenticated_app_password' ) && null !== rest_get_authenticated_app_password() ) {
			return $result;
		}
		$user = wp_get_current_user();
		if ( ! $this->manager->roles()->overdue( $user ) ) {
			return $result;
		}

		$route = isset( $GLOBALS['wp']->query_vars['rest_route'] ) && is_string( $GLOBALS['wp']->query_vars['rest_route'] ) ? $GLOBALS['wp']->query_vars['rest_route'] : '';
		if ( '' === $route && isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ) {
			$route = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) );
		}
		if ( str_contains( $route, '/editorialorbit/v1/me/two-step' ) ) {
			return $result;
		}

		return new WP_Error(
			'eorb_two_step_setup_required',
			__( 'Set up two-step verification to keep working. Your role requires it.', 'editorialorbit' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Notices for the person themselves, on the Dashboard, their profile and EditorialOrbit
	 * screens only: grace reminder, backup codes left (once).
	 */
	public function notices(): void {
		if ( ! is_user_logged_in() || ! $this->manager->active() || ! OwnScreens::current_or( 'dashboard', 'profile' ) ) {
			return;
		}
		$user    = wp_get_current_user();
		$profile = admin_url( 'profile.php#eo-two-step' );

		if ( $this->manager->roles()->pending( $user ) ) {
			$days = $this->manager->roles()->days_left( $user );
			$text = $days > 0
				/* translators: 1: site name, 2: days left. */
				? sprintf( _n( '%1$s asks everyone in your role to use two-step verification. Set it up in the next %2$d day.', '%1$s asks everyone in your role to use two-step verification. Set it up in the next %2$d days.', $days, 'editorialorbit' ), AuthEmail::site_name(), $days )
				/* translators: %s: site name. */
				: sprintf( __( '%s asks everyone in your role to use two-step verification. Set it up now.', 'editorialorbit' ), AuthEmail::site_name() );
			printf(
				'<div class="notice notice-warning eo-two-step-notice"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
				esc_html( $text ),
				esc_url( $profile ),
				esc_html__( 'Set up two-step verification', 'editorialorbit' )
			);
		}

		$left = get_user_meta( $user->ID, TwoStepManager::META_BACKUP_NOTICE, true );
		if ( '' !== $left && is_numeric( $left ) && $this->manager->store()->is_enabled( $user->ID ) ) {
			// Said once after a backup code was used.
			delete_user_meta( $user->ID, TwoStepManager::META_BACKUP_NOTICE );
			$left = (int) $left;
			/* translators: %d: backup codes left. */
			$text = sprintf( _n( 'You have %d backup code left. Make new ones in your profile.', 'You have %d backup codes left. Make new ones in your profile.', $left, 'editorialorbit' ), $left );
			if ( $left <= 3 ) {
				$text .= ' ' . __( 'If you have a new phone, set up your authenticator app on it too.', 'editorialorbit' );
			}
			printf(
				'<div class="notice notice-info is-dismissible eo-two-step-notice"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
				esc_html( $text ),
				esc_url( $profile ),
				esc_html__( 'Open your profile', 'editorialorbit' )
			);
		}
	}

	/**
	 * `login_form_eorb_two_step_setup`: the set-up page.
	 */
	public function page(): void {
		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'Cache-Control: no-store', true );
		}

		$user = wp_get_current_user();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- where to go next; checked by wp_validate_redirect().
		$redirect_to = isset( $_REQUEST['redirect_to'] ) && is_string( $_REQUEST['redirect_to'] ) ? wp_validate_redirect( esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ), admin_url() ) : admin_url();

		if ( ! $user instanceof WP_User || 0 === $user->ID ) {
			Halt::redirect( add_query_arg( 'redirect_to', rawurlencode( self::url( $redirect_to ) ), wp_login_url() ) );
			return;
		}
		if ( ! $this->manager->active() || $this->manager->store()->is_enabled( $user->ID ) ) {
			Halt::redirect( $redirect_to );
			return;
		}

		$roles    = $this->manager->roles();
		$required = $roles->applies( $user );
		$days     = $required ? $roles->days_left( $user ) : 0;
		// The emergency admin may always leave the set-up for later (never blocked, EO-AUTH-009).
		if ( $required && $roles->is_emergency_admin( $user ) ) {
			$required = false;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- "Set up later" only redirects, and only during grace.
		if ( 'GET' === $method && isset( $_GET['eorb_later'] ) && ( ! $required || ( $days > 0 && ! $roles->overdue( $user ) ) ) ) {
			Halt::redirect( $redirect_to );
			return;
		}

		if ( 'POST' === $method ) {
			$nonce = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
			$typed = isset( $_POST['eorb_code'] ) && is_string( $_POST['eorb_code'] ) ? sanitize_text_field( wp_unslash( $_POST['eorb_code'] ) ) : '';
			if ( false === wp_verify_nonce( $nonce, self::ACTION ) ) {
				$this->render( $user, $this->manager->pending_setup( $user ), __( 'This page was open for a long time. Enter the newest code.', 'editorialorbit' ), $redirect_to, $required, $days );
				return;
			}
			$codes = $this->manager->confirm( $user, $typed );
			if ( is_array( $codes ) ) {
				$this->render_codes( $codes, $redirect_to );
				return;
			}
			$view = 'eorb_setup_expired' === $codes->get_error_code() ? $this->manager->start_setup( $user ) : $this->manager->pending_setup( $user );
			$this->render( $user, $view, $codes->get_error_message(), $redirect_to, $required, $days );
			return;
		}

		$this->render( $user, $this->manager->start_setup( $user ), '', $redirect_to, $required, $days );
	}

	/**
	 * Steps 1 and 2: QR code, key and the first code.
	 *
	 * @param WP_User        $user        The person.
	 * @param array|WP_Error $view        From start_setup().
	 * @param string         $error       Inline error.
	 * @param string         $redirect_to Afterwards.
	 * @param bool           $required    Whether the role requires it.
	 * @param int            $days        Grace days left.
	 * @phpstan-param array{qr_svg: string, key_groups: list<string>, account: string, expires_at: string}|WP_Error $view
	 */
	private function render( WP_User $user, $view, string $error, string $redirect_to, bool $required, int $days ): void {
		if ( ! function_exists( 'login_header' ) ) {
			Halt::now();
			return;
		}
		if ( $view instanceof WP_Error ) {
			Halt::redirect( $redirect_to );
			return;
		}

		$site = AuthEmail::site_name();
		LoginMessages::set_heading(
			__( 'Set up two-step verification', 'editorialorbit' ),
			__( 'Add your account to an authenticator app such as Google Authenticator, Microsoft Authenticator, 1Password or Authy.', 'editorialorbit' ),
			self::stepper( 1 )
		);
		self::body_class( 'eo-login--two-step-setup' );

		$messages = new WP_Error();
		if ( $required ) {
			/* translators: %s: site name. */
			$messages->add( 'eorb_two_step_role', esc_html( sprintf( __( '%s asks everyone in your role to use two-step verification.', 'editorialorbit' ), $site ) ), 'message' );
		}
		login_header( __( 'Set up two-step verification', 'editorialorbit' ), '', $messages );

		$described = '' === $error ? '' : ' aria-describedby="eorb-code-error" aria-invalid="true"';
		?>
		<form name="eorb-two-step-setup" id="eorb-two-step-setup" class="eo-login__setup" action="<?php echo esc_url( self::url( $redirect_to ) ); ?>" method="post" autocomplete="off">
			<div class="eo-login__qr">
				<div class="eo-login__qr-code"><?php echo $view['qr_svg']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG drawn by QrSvg from fixed markup and numbers; the label is escaped there. ?></div>
				<div class="eo-login__qr-text">
					<p class="eo-login__qr-account"><?php echo esc_html( $view['account'] ); ?></p>
					<p class="eo-login__qr-help"><?php esc_html_e( 'Can\'t scan it? Enter this key', 'editorialorbit' ); ?></p>
					<p class="eo-login__key">
						<code class="eo-login__key-value" id="eorb-key"><?php echo esc_html( implode( ' ', $view['key_groups'] ) ); ?></code>
						<button type="button" class="eo-login__copy hide-if-no-js" data-eo-copy="eorb-key" data-eo-copied="<?php esc_attr_e( 'Copied', 'editorialorbit' ); ?>"><?php esc_html_e( 'Copy', 'editorialorbit' ); ?></button>
					</p>
				</div>
			</div>
			<p>
				<label for="eorb_code"><?php esc_html_e( 'Enter the 6-digit code', 'editorialorbit' ); ?></label>
				<input type="text" name="eorb_code" id="eorb_code" class="input eo-login__code" value="" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]*" maxlength="9" required<?php echo $described; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes. ?> />
				<?php if ( '' !== $error ) : ?>
					<span class="eo-login__field-error" id="eorb-code-error" role="alert"><?php echo esc_html( $error ); ?></span>
				<?php endif; ?>
			</p>
			<?php wp_nonce_field( self::ACTION, '_wpnonce', false ); ?>
			<p class="submit">
				<input type="submit" name="wp-submit" id="wp-submit" class="button button-primary button-large" value="<?php esc_attr_e( 'Turn on', 'editorialorbit' ); ?>" />
			</p>
			<?php if ( ! $required || $days > 0 ) : ?>
				<p class="eo-login__switch">
					<a class="eo-login__text-button" href="<?php echo esc_url( add_query_arg( 'eorb_later', '1', self::url( $redirect_to ) ) ); ?>">
						<?php
						echo esc_html(
							$required
								/* translators: %d: days left. */
								? sprintf( _n( 'Set up later (%d day left)', 'Set up later (%d days left)', $days, 'editorialorbit' ), $days )
								: __( 'Set up later', 'editorialorbit' )
						);
						?>
					</a>
				</p>
			<?php endif; ?>
		</form>
		<?php
		login_footer( 'eorb_code' );
		Halt::now();
	}

	/**
	 * Step 3: the backup codes, shown once.
	 *
	 * @param string[] $codes       Codes.
	 * @param string   $redirect_to Afterwards.
	 */
	private function render_codes( array $codes, string $redirect_to ): void {
		if ( ! function_exists( 'login_header' ) ) {
			Halt::now();
			return;
		}

		LoginMessages::set_heading(
			__( 'Save your backup codes', 'editorialorbit' ),
			__( 'Save these backup codes. Each one works once if you lose your phone.', 'editorialorbit' ),
			self::stepper( 3 )
		);
		self::body_class( 'eo-login--two-step-codes' );
		$messages = new WP_Error();
		$messages->add( 'eorb_two_step_on', esc_html__( 'Two-step verification is on.', 'editorialorbit' ), 'message' );
		login_header( __( 'Save your backup codes', 'editorialorbit' ), '', $messages );

		$file = sanitize_file_name( strtolower( AuthEmail::site_name() ) ) . '-backup-codes.txt';
		?>
		<div class="eo-login__panel eo-login__codes-step" data-eo-backup-codes data-eo-file="<?php echo esc_attr( $file ); ?>" data-eo-site="<?php echo esc_attr( AuthEmail::site_name() ); ?>">
			<ol class="eo-login__codes" id="eorb-codes">
				<?php foreach ( $codes as $code ) : ?>
					<li><code><?php echo esc_html( $code ); ?></code></li>
				<?php endforeach; ?>
			</ol>
			<p class="eo-login__codes-actions hide-if-no-js">
				<button type="button" class="eo-login__button eo-login__button--secondary" data-eo-codes-download><?php esc_html_e( 'Download as text', 'editorialorbit' ); ?></button>
				<button type="button" class="eo-login__button eo-login__button--secondary" data-eo-copy="eorb-codes" data-eo-copied="<?php esc_attr_e( 'Copied', 'editorialorbit' ); ?>"><?php esc_html_e( 'Copy', 'editorialorbit' ); ?></button>
				<button type="button" class="eo-login__button eo-login__button--secondary" data-eo-codes-print><?php esc_html_e( 'Print', 'editorialorbit' ); ?></button>
			</p>
			<p class="forgetmenot eo-login__saved">
				<input type="checkbox" id="eorb_saved" data-eo-codes-saved />
				<label for="eorb_saved"><?php esc_html_e( 'I\'ve saved my backup codes', 'editorialorbit' ); ?></label>
			</p>
			<p class="eo-login__actions">
				<a class="eo-login__button eo-login__button--primary eo-login__done" href="<?php echo esc_url( SessionStarter::destination( wp_get_current_user(), $redirect_to ) ); ?>" data-eo-codes-done aria-disabled="true"><?php esc_html_e( 'Done', 'editorialorbit' ); ?></a>
			</p>
		</div>
		<?php
		login_footer();
		Halt::now();
	}

	/**
	 * The three-step stepper (Scan · Enter code · Save backup codes).
	 *
	 * @param int $current 1 for scan and code, 3 for codes.
	 */
	private static function stepper( int $current ): string {
		$steps = array(
			1 => __( 'Scan', 'editorialorbit' ),
			2 => __( 'Enter code', 'editorialorbit' ),
			3 => __( 'Save backup codes', 'editorialorbit' ),
		);
		$html  = '<ol class="eo-login__stepper" aria-label="' . esc_attr__( 'Set-up steps', 'editorialorbit' ) . '">';
		foreach ( $steps as $number => $label ) {
			$state = 3 === $current ? ( 3 === $number ? 'current' : 'done' ) : ( 3 === $number ? 'todo' : 'current' );
			$aria  = 'current' === $state ? ' aria-current="step"' : '';
			$html .= '<li class="eo-login__step eo-login__step--' . $state . '"' . $aria . '><span class="eo-login__step-number" aria-hidden="true">' . (int) $number . '</span>' . esc_html( $label ) . '</li>';
		}

		return $html . '</ol>';
	}

	/**
	 * Add a body class to the sign-in page.
	 *
	 * @param string $name Class.
	 */
	private static function body_class( string $name ): void {
		add_filter(
			'login_body_class',
			static function ( $classes ) use ( $name ) {
				if ( is_array( $classes ) ) {
					$classes[] = $name;
				}
				return $classes;
			},
			30
		);
	}
}

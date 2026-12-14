<?php
/**
 * The Instances list of the account menu (EO-CORE-020, EO-CORE-021, instances.md §1, §6).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Instance;

use EditorialOrbit\Core\Notifications\AdminBarItem;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Core\Settings\SettingsRepository;
use EditorialOrbit\Core\Settings\Tabs\GeneralTab;
use InvalidArgumentException;
use WP_User;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON (REST errors); the screens escape them where they show them.

/**
 * Builds `{current, network, saved, starting}` for one person:
 *
 * - `current`: this site, as recorded (name, address, environment);
 * - `network`: other sites of the network where the person has an `eorb_*` capability and the
 *   plugin is active (`get_blogs_of_user`), at most {@see self::NETWORK_MAX}, then `more`;
 * - `saved`: the person's own list, user meta `eorb_instances` (not per site, so it follows
 *   them across a network), at most {@see self::MAX};
 * - `starting`: the administrators' starting list, `eorb_settings_general.instances` when the
 *   site has one, else `eorb_network_defaults.instances`. People can add to it, not remove.
 *
 * Every row carries `href`: `{address}/wp-admin/admin.php?page=eorb-home` passed through the
 * filter `eorb_instance_link( $url, $address )`, which single sign-on uses to start sign-in on
 * the other site (EO-SSO-018). Nothing is ever fetched from another instance.
 */
final class InstanceList {

	/**
	 * User meta key of the person's own list.
	 */
	public const META = 'eorb_instances';

	/**
	 * At most this many saved instances.
	 */
	public const MAX = 20;

	/**
	 * Network sites listed before "More sites…".
	 */
	public const NETWORK_MAX = 10;

	/**
	 * Name length.
	 */
	public const NAME_MIN = 2;
	public const NAME_MAX = 60;

	/**
	 * Site transient (per user) caching the network rows for a few minutes.
	 */
	private const NETWORK_CACHE = 'eorb_instances_net_';

	/**
	 * Where an instance link lands.
	 */
	private const HOME_PATH = '/wp-admin/admin.php?page=eorb-home';

	/**
	 * Build the list.
	 *
	 * @param InstanceService         $service  This site's identity.
	 * @param SettingsRepository|null $settings Settings (the starting list).
	 */
	public function __construct( private InstanceService $service, private ?SettingsRepository $settings = null ) {}

	/**
	 * Whether a user sees the Instances group (any `eorb_*` capability).
	 *
	 * @param WP_User $user User.
	 */
	public static function can_see( WP_User $user ): bool {
		return AdminBarItem::is_editorial_user( $user );
	}

	/**
	 * Everything the menu shows for a user.
	 *
	 * @param int $user_id User.
	 * @return array{current: array<string, string>, network: list<array<string, mixed>>, more: string|null, saved: list<array<string, mixed>>, starting: list<array<string, mixed>>}
	 */
	public function for_user( int $user_id ): array {
		$current  = $this->current();
		$network  = $this->network( $user_id );
		$starting = $this->starting();
		$saved    = $this->saved( $user_id );

		// One row per instance: this site and network sites first, then the starting list.
		$seen = array( InstanceIdentity::normalise( $current['url'] ) => true );
		foreach ( $network['sites'] as $site ) {
			$seen[ InstanceIdentity::normalise( (string) $site['url'] ) ] = true;
		}
		$starting = $this->unique( $starting, $seen );
		$saved    = $this->unique( $saved, $seen );

		return array(
			'current'  => $current,
			'network'  => $network['sites'],
			'more'     => $network['more'],
			'saved'    => $saved,
			'starting' => $starting,
		);
	}

	/**
	 * This site.
	 *
	 * @return array{name: string, url: string, host: string, environment: string}
	 */
	public function current(): array {
		$url = $this->service->identity()->current_url();

		return array(
			'name'        => self::site_name( (string) get_bloginfo( 'name' ), $url ),
			'url'         => $url,
			'host'        => InstanceIdentity::short( $url ),
			'environment' => $this->service->current_environment(),
		);
	}

	/**
	 * The person's own list, in order, with links.
	 *
	 * @param int $user_id User.
	 * @return list<array<string, mixed>>
	 */
	public function saved( int $user_id ): array {
		$stored = get_user_meta( $user_id, self::META, true );
		$rows   = array();
		foreach ( is_array( $stored ) ? $stored : array() as $row ) {
			$clean = is_array( $row ) ? self::try_row( $row ) : null;
			if ( null !== $clean && count( $rows ) < self::MAX ) {
				$rows[] = $clean;
			}
		}
		usort( $rows, static fn( array $a, array $b ): int => $a['position'] <=> $b['position'] );

		$out = array();
		foreach ( array_values( $rows ) as $index => $row ) {
			$out[] = $this->with_link( array( 'position' => $index ) + $row );
		}

		return $out;
	}

	/**
	 * The starting list: this site's, else the network's.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function starting(): array {
		$rows = array();
		if ( null !== $this->settings ) {
			$site = $this->settings->get( GeneralTab::KEY, 'instances' );
			$rows = is_array( $site ) ? $site : array();
		}
		if ( array() === $rows ) {
			$rows = NetworkDefaults::get()['instances'];
		}

		$out = array();
		foreach ( $rows as $row ) {
			$clean = is_array( $row ) ? self::try_row( $row ) : null;
			if ( null !== $clean ) {
				unset( $clean['position'] );
				$out[] = $this->with_link( $clean );
			}
		}

		return $out;
	}

	/**
	 * Replace the person's own list (`PUT /me/instances`). Rows that repeat this site, a
	 * starting row or an earlier row are dropped.
	 *
	 * @param int   $user_id User.
	 * @param mixed $rows    `[{name, url, environment, position?}]`.
	 * @return list<array<string, mixed>> The saved list.
	 * @throws RestError `400 eorb_too_many_instances`, `400 eorb_invalid_instance_url`, `400 eorb_invalid_instance_name`.
	 */
	public function save( int $user_id, $rows ): array {
		if ( ! is_array( $rows ) ) {
			throw new RestError( 'rest_invalid_param', __( 'Send the list of instances.', 'editorialorbit' ), 400 );
		}
		$rows = array_values( $rows );
		if ( count( $rows ) > self::MAX ) {
			throw new RestError(
				'eorb_too_many_instances',
				/* translators: %d: the most instances a list can hold (20). */
				sprintf( __( 'Your list can hold up to %d instances. Remove one first.', 'editorialorbit' ), self::MAX ),
				400,
				array( 'max' => self::MAX )
			);
		}

		$clean = array();
		foreach ( $rows as $index => $row ) {
			try {
				$clean[] = self::clean_row( is_array( $row ) ? $row : array(), (int) $index );
			} catch ( InvalidArgumentException $error ) {
				throw new RestError(
					1 === $error->getCode() ? 'eorb_invalid_instance_url' : 'eorb_invalid_instance_name',
					$error->getMessage(),
					400,
					array(
						'index' => (int) $index,
						'field' => 1 === $error->getCode() ? 'url' : 'name',
					)
				);
			}
		}
		usort( $clean, static fn( array $a, array $b ): int => $a['position'] <=> $b['position'] );

		$seen = array( $this->service->identity()->current_key() => true );
		foreach ( $this->starting() as $row ) {
			$seen[ InstanceIdentity::normalise( $row['url'] ) ] = true;
		}

		$stored = array();
		foreach ( $clean as $row ) {
			$key = InstanceIdentity::normalise( $row['url'] );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$stored[]     = array(
				'name'        => $row['name'],
				'url'         => $row['url'],
				'environment' => $row['environment'],
				'position'    => count( $stored ),
			);
		}

		update_user_meta( $user_id, self::META, $stored );

		return $this->saved( $user_id );
	}

	/**
	 * Validate the starting list of Settings › General (`eorb_settings_general.instances`).
	 *
	 * @param mixed $value Rows.
	 * @return list<array{name: string, url: string, environment: string}>
	 * @throws InvalidArgumentException With the inline message.
	 */
	public static function validate_starting( $value ): array {
		if ( ! is_array( $value ) ) {
			throw new InvalidArgumentException( esc_html__( 'Send a list of instances.', 'editorialorbit' ) );
		}
		if ( count( $value ) > self::MAX ) {
			/* translators: %d: the most instances a list can hold (20). */
			throw new InvalidArgumentException( esc_html( sprintf( __( 'The starting list can hold up to %d instances.', 'editorialorbit' ), self::MAX ) ) );
		}

		$out  = array();
		$seen = array();
		foreach ( array_values( $value ) as $index => $row ) {
			$clean = self::clean_row( is_array( $row ) ? $row : array(), (int) $index );
			$key   = InstanceIdentity::normalise( $clean['url'] );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$out[]        = array(
				'name'        => $clean['name'],
				'url'         => $clean['url'],
				'environment' => $clean['environment'],
			);
		}

		return $out;
	}

	/**
	 * One stored row, cleaned, or null when it isn't valid (skipped).
	 *
	 * @param array<mixed> $row Row.
	 * @return array{name: string, url: string, host: string, environment: string, position: int}|null
	 */
	public static function try_row( array $row ): ?array {
		try {
			return self::clean_row( $row );
		} catch ( InvalidArgumentException $error ) {
			unset( $error );
			return null;
		}
	}

	/**
	 * One row, cleaned; a bad row throws (code 1: address, 2: name).
	 *
	 * @param array<mixed> $row   Row.
	 * @param int          $index Position when none is given.
	 * @return array{name: string, url: string, host: string, environment: string, position: int}
	 * @throws InvalidArgumentException When the row is invalid.
	 */
	public static function clean_row( array $row, int $index = 0 ): array {
		// Names are kept as typed (one line, no control characters) and escaped wherever shown.
		$name = isset( $row['name'] ) && is_string( $row['name'] ) ? trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', wp_check_invalid_utf8( $row['name'] ) ) ) : '';
		$raw  = isset( $row['url'] ) && is_string( $row['url'] ) ? trim( $row['url'] ) : '';
		$url  = '' === $raw ? '' : (string) esc_url_raw( $raw, array( 'http', 'https' ) );
		$env  = isset( $row['environment'] ) && is_string( $row['environment'] ) && in_array( $row['environment'], InstanceIdentity::ENVIRONMENTS, true ) ? $row['environment'] : 'production';

		$url_ok = '' !== $url && self::valid_url( $url );
		if ( ! $url_ok ) {
			throw new InvalidArgumentException( esc_html__( 'Enter a full address starting with https://', 'editorialorbit' ), 1 );
		}
		$length = mb_strlen( $name );
		if ( $length < self::NAME_MIN || $length > self::NAME_MAX ) {
			/* translators: 1: fewest characters (2), 2: most characters (60). */
			throw new InvalidArgumentException( esc_html( sprintf( __( 'Enter a name of %1$d to %2$d characters.', 'editorialorbit' ), self::NAME_MIN, self::NAME_MAX ) ), 2 );
		}

		$display = InstanceIdentity::display( $url );

		return array(
			'name'        => $name,
			'url'         => $display,
			'host'        => InstanceIdentity::short( $display ),
			'environment' => $env,
			'position'    => isset( $row['position'] ) && is_numeric( $row['position'] ) ? (int) $row['position'] : $index,
		);
	}

	/**
	 * An https address, or http on a local host; no user name or password in it.
	 *
	 * @param string $url Address.
	 */
	public static function valid_url( string $url ): bool {
		if ( '' !== (string) wp_parse_url( $url, PHP_URL_USER ) ) {
			return false;
		}

		return NetworkDefaults::valid_instance_url( $url );
	}

	/**
	 * The link of an instance: its Home, through `eorb_instance_link` (single sign-on, M6-T38).
	 *
	 * @param string $address The instance's address (where its wp-login.php is).
	 * @param string $home    The admin Home address, when it isn't under `$address`.
	 */
	public static function link( string $address, string $home = '' ): string {
		$address = untrailingslashit( $address );
		$plain   = '' !== $home ? $home : $address . self::HOME_PATH;

		/**
		 * Filters the link of another instance in the Instances menu.
		 *
		 * Single sign-on returns `{address}/wp-login.php?eorb_sso=start&redirect_to=…` when the
		 * person signed in through it (EO-SSO-018). No token may go into the link.
		 *
		 * @param string $url     Plain link to the instance's Home.
		 * @param string $address The instance's address.
		 */
		$url = apply_filters( 'eorb_instance_link', $plain, $address );

		return is_string( $url ) && '' !== $url ? $url : $plain;
	}

	/**
	 * Forget the cached network rows of a user (or everyone's, when 0).
	 *
	 * @param int $user_id User.
	 */
	public static function forget_network( int $user_id ): void {
		if ( $user_id > 0 ) {
			delete_site_transient( self::NETWORK_CACHE . $user_id );
		}
	}

	/**
	 * Other sites of the network where the person can use EditorialOrbit.
	 *
	 * @param int $user_id User.
	 * @return array{sites: list<array<string, mixed>>, more: string|null}
	 */
	private function network( int $user_id ): array {
		if ( ! is_multisite() || $user_id <= 0 ) {
			return array(
				'sites' => array(),
				'more'  => null,
			);
		}

		$cached = get_site_transient( self::NETWORK_CACHE . $user_id );
		if ( ! is_array( $cached ) || ! isset( $cached['sites'], $cached['blog'] ) || get_current_blog_id() !== (int) $cached['blog'] ) {
			$cached = array(
				'blog'  => get_current_blog_id(),
				'sites' => $this->scan_network( $user_id ),
			);
			set_site_transient( self::NETWORK_CACHE . $user_id, $cached, 5 * MINUTE_IN_SECONDS );
		}

		$sites = array();
		foreach ( (array) $cached['sites'] as $site ) {
			if ( count( $sites ) >= self::NETWORK_MAX ) {
				break;
			}
			$site['href'] = self::link( (string) $site['address'], (string) $site['home'] );
			unset( $site['home'] );
			$sites[] = $site;
		}

		return array(
			'sites' => $sites,
			'more'  => count( (array) $cached['sites'] ) > self::NETWORK_MAX ? admin_url( 'my-sites.php' ) : null,
		);
	}

	/**
	 * Read the network once: each of the person's sites (but this one) where the plugin is
	 * active and they hold an `eorb_*` capability, up to one more than shown.
	 *
	 * @param int $user_id User.
	 * @return list<array<string, mixed>>
	 */
	private function scan_network( int $user_id ): array {
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$network_active = defined( 'EORB_FILE' ) && is_plugin_active_for_network( plugin_basename( (string) constant( 'EORB_FILE' ) ) );
		$basename       = defined( 'EORB_FILE' ) ? plugin_basename( (string) constant( 'EORB_FILE' ) ) : '';
		$here           = get_current_blog_id();
		$found          = array();

		foreach ( get_blogs_of_user( $user_id ) as $blog ) {
			$vars    = get_object_vars( $blog );
			$blog_id = (int) ( $vars['userblog_id'] ?? 0 );
			if ( $blog_id <= 0 || $blog_id === $here || ! empty( $vars['archived'] ) || ! empty( $vars['deleted'] ) || ! empty( $vars['spam'] ) ) {
				continue;
			}
			if ( count( $found ) > self::NETWORK_MAX ) {
				break;
			}

			switch_to_blog( $blog_id );
			$active = $network_active || in_array( $basename, (array) get_option( 'active_plugins', array() ), true );
			$user   = new WP_User( $user_id );
			if ( $active && self::can_see( $user ) ) {
				$address  = untrailingslashit( (string) get_site_url() );
				$recorded = get_option( InstanceService::OPTION );
				$env      = is_array( $recorded ) && isset( $recorded['environment'] ) && in_array( $recorded['environment'], InstanceIdentity::ENVIRONMENTS, true ) ? (string) $recorded['environment'] : 'production';
				$home     = (string) get_home_url();
				$found[]  = array(
					'id'          => $blog_id,
					'name'        => self::site_name( (string) get_option( 'blogname' ), $home ),
					'url'         => InstanceIdentity::display( $home ),
					'host'        => InstanceIdentity::short( $home ),
					'environment' => $env,
					'address'     => $address,
					'home'        => admin_url( 'admin.php?page=eorb-home' ),
				);
			}
			restore_current_blog();
		}

		return $found;
	}

	/**
	 * Rows not seen before, with links.
	 *
	 * @param list<array<string, mixed>> $rows Rows.
	 * @param array<string, bool>        $seen Identity keys already listed (updated).
	 * @return list<array<string, mixed>>
	 */
	private function unique( array $rows, array &$seen ): array {
		$out = array();
		foreach ( $rows as $row ) {
			$key = InstanceIdentity::normalise( (string) $row['url'] );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$out[]        = $row;
		}

		return $out;
	}

	/**
	 * A row with its link.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array<string, mixed>
	 */
	private function with_link( array $row ): array {
		$row['href'] = self::link( (string) $row['url'] );

		return $row;
	}

	/**
	 * A site's name, or its host when it has none.
	 *
	 * @param string $name Name.
	 * @param string $url  Address.
	 */
	private static function site_name( string $name, string $url ): string {
		$name = trim( wp_specialchars_decode( $name, ENT_QUOTES ) );

		return '' !== $name ? $name : InstanceIdentity::short( $url );
	}
}

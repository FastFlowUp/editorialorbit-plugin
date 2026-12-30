<?php
/**
 * Network defaults for every site's instance (EO-CORE-021, instances.md §1, settings-schema.md).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Instance;

defined( 'ABSPATH' ) || exit;

/**
 * Network option `eorb_network_defaults`: `{staging_domains, default_environment,
 * copies_send_email, instances}`, edited in an **EditorialOrbit** section on Network Admin ›
 * Settings (`wpmu_options`, saved on `update_wpmu_options`, `manage_network_options`).
 * A site's own setting wins where it has one; `EORB_STAGING_DOMAINS` adds to both.
 */
final class NetworkDefaults {

	public const OPTION = 'eorb_network_defaults';

	/**
	 * Nonce action for the section.
	 */
	private const NONCE = 'eorb_network_defaults';

	/**
	 * At most this many starting instances (EO-CORE-020).
	 */
	public const MAX_INSTANCES = 20;

	/**
	 * The defaults when nothing is saved.
	 *
	 * @return array{staging_domains: list<string>, default_environment: string|null, copies_send_email: bool, instances: list<array{name: string, url: string, environment: string}>}
	 */
	public static function defaults(): array {
		return array(
			'staging_domains'     => array(),
			'default_environment' => null,
			'copies_send_email'   => false,
			'instances'           => array(),
		);
	}

	/**
	 * The saved defaults (the built-in ones off multisite).
	 *
	 * @return array{staging_domains: list<string>, default_environment: string|null, copies_send_email: bool, instances: list<array{name: string, url: string, environment: string}>}
	 */
	public static function get(): array {
		if ( ! is_multisite() ) {
			return self::defaults();
		}

		return self::clean( get_site_option( self::OPTION, array() ) );
	}

	/**
	 * Validate and normalise stored or submitted values.
	 *
	 * @param mixed $value Raw value.
	 * @return array{staging_domains: list<string>, default_environment: string|null, copies_send_email: bool, instances: list<array{name: string, url: string, environment: string}>}
	 */
	public static function clean( $value ): array {
		$value = is_array( $value ) ? $value : array();
		$clean = self::defaults();

		$domains = $value['staging_domains'] ?? array();
		if ( is_string( $domains ) ) {
			$domains = preg_split( '/[\s,]+/', $domains );
		}
		foreach ( is_array( $domains ) ? $domains : array() as $domain ) {
			$domain = is_string( $domain ) ? strtolower( trim( $domain ) ) : '';
			if ( '' !== $domain && 1 === preg_match( '/^[a-z0-9*.-]+$/', $domain ) && ! in_array( $domain, $clean['staging_domains'], true ) ) {
				$clean['staging_domains'][] = $domain;
			}
		}

		$environment = $value['default_environment'] ?? null;
		if ( is_string( $environment ) && in_array( $environment, InstanceIdentity::ENVIRONMENTS, true ) ) {
			$clean['default_environment'] = $environment;
		}

		$clean['copies_send_email'] = ! empty( $value['copies_send_email'] );

		foreach ( is_array( $value['instances'] ?? null ) ? $value['instances'] : array() as $instance ) {
			if ( count( $clean['instances'] ) >= self::MAX_INSTANCES || ! is_array( $instance ) ) {
				continue;
			}
			$name = isset( $instance['name'] ) && is_string( $instance['name'] ) ? sanitize_text_field( $instance['name'] ) : '';
			$url  = isset( $instance['url'] ) && is_string( $instance['url'] ) ? esc_url_raw( trim( $instance['url'] ) ) : '';
			$env  = isset( $instance['environment'] ) && is_string( $instance['environment'] ) && in_array( $instance['environment'], InstanceIdentity::ENVIRONMENTS, true ) ? $instance['environment'] : 'production';
			if ( mb_strlen( $name ) < 2 || mb_strlen( $name ) > 60 || ! self::valid_instance_url( $url ) ) {
				continue;
			}
			$clean['instances'][] = array(
				'name'        => $name,
				'url'         => $url,
				'environment' => $env,
			);
		}

		return $clean;
	}

	/**
	 * An instance address must be https, or http on a local host (EO-CORE-020).
	 *
	 * @param string $url Address.
	 */
	public static function valid_instance_url( string $url ): bool {
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$host   = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( '' === $host ) {
			return false;
		}
		if ( 'https' === $scheme ) {
			return true;
		}
		if ( 'http' !== $scheme ) {
			return false;
		}
		foreach ( InstanceIdentity::LOCAL_PATTERNS as $pattern ) {
			if ( InstanceIdentity::matches( $host, $pattern ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Hook the Network Settings section.
	 */
	public function register(): void {
		add_action( 'wpmu_options', array( $this, 'render' ) );
		add_action( 'update_wpmu_options', array( $this, 'save' ) );
	}

	/**
	 * `wpmu_options`: the EditorialOrbit section on Network Admin › Settings.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_network_options' ) ) {
			return;
		}

		$values = self::get();
		$labels = self::environment_labels();
		$lines  = array();
		foreach ( $values['instances'] as $instance ) {
			$lines[] = $instance['name'] . ' | ' . $instance['url'] . ' | ' . $instance['environment'];
		}

		wp_nonce_field( self::NONCE, '_eorb_network_nonce' );
		?>
		<h2 id="editorialorbit"><?php echo esc_html( 'EditorialOrbit' ); ?></h2>
		<p><?php esc_html_e( 'Defaults for every site in this network. A site\'s own settings win where it has them.', 'editorialorbit' ); ?></p>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="eorb_staging_domains"><?php esc_html_e( 'Staging addresses', 'editorialorbit' ); ?></label></th>
				<td>
					<textarea name="eorb_network_defaults[staging_domains]" id="eorb_staging_domains" class="large-text code" rows="3"><?php echo esc_textarea( implode( "\n", $values['staging_domains'] ) ); ?></textarea>
					<p class="description"><?php esc_html_e( 'One per line, for example preview.lumen.com or *.preview.lumen.com. Sites at these addresses never publish to your production sites.', 'editorialorbit' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="eorb_default_environment"><?php esc_html_e( 'Environment for sites that don\'t set one', 'editorialorbit' ); ?></label></th>
				<td>
					<select name="eorb_network_defaults[default_environment]" id="eorb_default_environment">
						<option value=""><?php esc_html_e( 'Use WordPress\'s setting', 'editorialorbit' ); ?></option>
						<?php foreach ( $labels as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $values['default_environment'], $key ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Copies of a site', 'editorialorbit' ); ?></th>
				<td>
					<label for="eorb_copies_send_email">
						<input type="checkbox" name="eorb_network_defaults[copies_send_email]" id="eorb_copies_send_email" value="1" <?php checked( $values['copies_send_email'] ); ?> />
						<?php esc_html_e( 'Send emails from copies', 'editorialorbit' ); ?>
					</label>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="eorb_network_instances"><?php esc_html_e( 'Starting list of instances', 'editorialorbit' ); ?></label></th>
				<td>
					<textarea name="eorb_network_defaults[instances]" id="eorb_network_instances" class="large-text code" rows="4"><?php echo esc_textarea( implode( "\n", $lines ) ); ?></textarea>
					<p class="description"><?php esc_html_e( 'One per line: name | address | environment (production, staging, development or local). Everyone sees these in their account menu.', 'editorialorbit' ); ?></p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * `update_wpmu_options`: save the section.
	 */
	public function save(): void {
		if ( ! current_user_can( 'manage_network_options' ) || ! isset( $_POST['_eorb_network_nonce'], $_POST['eorb_network_defaults'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_eorb_network_nonce'] ) ), self::NONCE ) ) {
			return;
		}

		// Text areas keep their line breaks; clean() then validates every field.
		$raw = map_deep( wp_unslash( $_POST['eorb_network_defaults'] ), 'sanitize_textarea_field' );
		$raw = is_array( $raw ) ? $raw : array();

		if ( isset( $raw['instances'] ) && is_string( $raw['instances'] ) ) {
			$rows = array();
			foreach ( (array) preg_split( '/\r\n|\r|\n/', $raw['instances'] ) as $line ) {
				$cells = array_map( 'trim', explode( '|', (string) $line ) );
				if ( count( $cells ) < 2 ) {
					continue;
				}
				$rows[] = array(
					'name'        => $cells[0],
					'url'         => $cells[1],
					'environment' => $cells[2] ?? 'production',
				);
			}
			$raw['instances'] = $rows;
		}

		self::update( $raw );
	}

	/**
	 * Store validated values.
	 *
	 * @param mixed $values Values.
	 * @return array<string, mixed> What was stored.
	 */
	public static function update( $values ): array {
		$clean = self::clean( $values );
		update_site_option( self::OPTION, $clean );

		return $clean;
	}

	/**
	 * Environment labels as the UI shows them.
	 *
	 * @return array<string, string>
	 */
	public static function environment_labels(): array {
		return array(
			'production'  => __( 'Production', 'editorialorbit' ),
			'staging'     => __( 'Staging', 'editorialorbit' ),
			'development' => __( 'Development', 'editorialorbit' ),
			'local'       => __( 'Local', 'editorialorbit' ),
		);
	}
}

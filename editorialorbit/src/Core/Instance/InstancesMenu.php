<?php
/**
 * Instances in the account menu (EO-CORE-020, SCR-CORE-08, R59c).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Instance;

use EditorialOrbit\Core\Admin\AssetLoader;
use WP_Admin_Bar;

defined( 'ABSPATH' ) || exit;

/**
 * `admin_bar_menu` p100 adds the **Instances** group to WordPress's account menu
 * (`my-account`) in wp-admin, for people with an `eorb_*` capability: this site first (checked,
 * not a link), "This network" (multisite), "Your list" (the starting list, then the person's
 * own), then **Add an instance…** and **Edit list…**; Log out moves below the group. The rows
 * are plain admin-bar links, so they work without JavaScript and Ctrl/⌘-click opens a new tab.
 * The `instances` script (`assets/src/instances/`) opens the Add and Edit list dialogs from the
 * data printed in `#eo-instances` (no request when the menu opens).
 */
final class InstancesMenu {

	public const GROUP    = 'eorb-instances';
	public const ENTRY    = 'instances';
	public const MOUNT_ID = 'eo-instances';

	/**
	 * Build the menu.
	 *
	 * @param InstanceList     $instances The list.
	 * @param AssetLoader|null $assets Scripts.
	 */
	public function __construct( private InstanceList $instances, private ?AssetLoader $assets = null ) {}

	/**
	 * Hook it.
	 */
	public function register(): void {
		add_action( 'admin_bar_menu', array( $this, 'add_nodes' ), 100 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ), 20 );
		add_action( 'admin_footer', array( $this, 'print_data' ) );
		foreach ( array( 'add_user_to_blog', 'remove_user_from_blog', 'set_user_role' ) as $hook ) {
			add_action( $hook, array( self::class, 'forget' ), 10, 1 );
		}
	}

	/**
	 * Forget a user's cached network rows.
	 *
	 * @param mixed $user_id User.
	 */
	public static function forget( $user_id ): void {
		InstanceList::forget_network( (int) $user_id );
	}

	/**
	 * Whether the group shows on this request.
	 */
	public function applies(): bool {
		return is_admin() && is_user_logged_in() && InstanceList::can_see( wp_get_current_user() );
	}

	/**
	 * `admin_enqueue_scripts`: the dialogs' script and the menu's styles.
	 */
	public function enqueue(): void {
		if ( null !== $this->assets && $this->applies() && is_admin_bar_showing() ) {
			$this->assets->enqueue_entry( self::ENTRY );
		}
	}

	/**
	 * `admin_footer`: the data the dialogs start from.
	 */
	public function print_data(): void {
		if ( ! $this->applies() || ! is_admin_bar_showing() ) {
			return;
		}

		$data = $this->instances->for_user( get_current_user_id() );
		printf(
			'<div id="%1$s" data-eo-instances="%2$s"></div>',
			esc_attr( self::MOUNT_ID ),
			esc_attr( (string) wp_json_encode( $data ) )
		);
	}

	/**
	 * `admin_bar_menu` p100.
	 *
	 * @param WP_Admin_Bar $admin_bar The admin bar.
	 */
	public function add_nodes( WP_Admin_Bar $admin_bar ): void {
		// `my-account` itself is added later (p9991); the group binds to it when the bar renders.
		if ( ! $this->applies() ) {
			return;
		}

		$data   = $this->instances->for_user( get_current_user_id() );
		$labels = NetworkDefaults::environment_labels();

		$admin_bar->add_group(
			array(
				'parent' => 'my-account',
				'id'     => self::GROUP,
				'meta'   => array( 'class' => 'eo-instances' ),
			)
		);
		$this->heading( $admin_bar, 'eorb-instances-heading', __( 'Instances', 'editorialorbit' ), 'eo-instances__heading--group' );

		$current = $data['current'];
		$admin_bar->add_node(
			array(
				'parent' => self::GROUP,
				'id'     => 'eorb-instance-current',
				'title'  => '<span class="eo-instances__check" aria-hidden="true"></span>'
					. self::row_html( $current['name'], $current['host'], $current['environment'], $labels )
					. '<span class="screen-reader-text"> ' . esc_html__( '(this site)', 'editorialorbit' ) . '</span>',
				'meta'   => array( 'class' => 'eo-instances__row eo-instances__row--current' ),
			)
		);

		if ( array() !== $data['network'] ) {
			$this->heading( $admin_bar, 'eorb-instances-network', __( 'This network', 'editorialorbit' ) );
			foreach ( $data['network'] as $site ) {
				$this->row( $admin_bar, 'eorb-instance-site-' . (int) $site['id'], $site, $labels, 'eo-instances__row--network' );
			}
			if ( null !== $data['more'] ) {
				$admin_bar->add_node(
					array(
						'parent' => self::GROUP,
						'id'     => 'eorb-instances-more',
						'title'  => esc_html__( 'More sites…', 'editorialorbit' ),
						'href'   => $data['more'],
						'meta'   => array( 'class' => 'eo-instances__more' ),
					)
				);
			}
		}

		$rows = array_merge(
			array_map( static fn( array $row ): array => array( 'starting' => true ) + $row, $data['starting'] ),
			$data['saved']
		);
		if ( array() !== $rows ) {
			$this->heading( $admin_bar, 'eorb-instances-saved', __( 'Your list', 'editorialorbit' ) );
			foreach ( $rows as $index => $row ) {
				$this->row( $admin_bar, 'eorb-instance-' . ( $index + 1 ), $row, $labels, ! empty( $row['starting'] ) ? 'eo-instances__row--starting' : 'eo-instances__row--saved' );
			}
		} elseif ( array() === $data['network'] ) {
			$admin_bar->add_node(
				array(
					'parent' => self::GROUP,
					'id'     => 'eorb-instances-help',
					'title'  => esc_html__( 'Add other EditorialOrbit sites you work on.', 'editorialorbit' ),
					'meta'   => array( 'class' => 'eo-instances__help' ),
				)
			);
		}

		$admin_bar->add_node(
			array(
				'parent' => self::GROUP,
				'id'     => 'eorb-instances-add',
				'title'  => '<span class="eo-instances__plus" aria-hidden="true">+</span>' . esc_html__( 'Add an instance…', 'editorialorbit' ),
				'href'   => '#eorb-instances-add',
				'meta'   => array(
					'class' => 'eo-instances__action eo-instances__action--add',
					'rel'   => 'nofollow',
				),
			)
		);
		if ( array() !== $rows ) {
			$admin_bar->add_node(
				array(
					'parent' => self::GROUP,
					'id'     => 'eorb-instances-edit',
					'title'  => esc_html__( 'Edit list…', 'editorialorbit' ),
					'href'   => '#eorb-instances-edit',
					'meta'   => array(
						'class' => 'eo-instances__action eo-instances__action--edit',
						'rel'   => 'nofollow',
					),
				)
			);
		}

		// Log out comes last, below the Instances group (SCR-CORE-08 layout).
		$logout = $admin_bar->get_node( 'logout' );
		if ( null !== $logout ) {
			$admin_bar->remove_node( 'logout' );
			$admin_bar->add_group(
				array(
					'parent' => 'my-account',
					'id'     => 'eorb-account-end',
					'meta'   => array( 'class' => 'eo-account-end' ),
				)
			);
			$args           = (array) $logout;
			$args['parent'] = 'eorb-account-end';
			$admin_bar->add_node( $args );
		}
	}

	/**
	 * The words and pill of one row, escaped.
	 *
	 * @param string                $name        Name.
	 * @param string                $host        Host.
	 * @param string                $environment Environment.
	 * @param array<string, string> $labels      Environment labels.
	 */
	public static function row_html( string $name, string $host, string $environment, array $labels ): string {
		$environment = in_array( $environment, InstanceIdentity::ENVIRONMENTS, true ) ? $environment : 'production';

		return '<span class="eo-instances__name">' . esc_html( $name ) . '</span>'
			. '<span class="eo-instances__host">' . esc_html( $host ) . '</span>'
			. '<span class="eo-instances__pill eo-instances__pill--' . esc_attr( $environment ) . '">' . esc_html( $labels[ $environment ] ?? $environment ) . '</span>';
	}

	/**
	 * A section heading inside the group.
	 *
	 * @param WP_Admin_Bar $admin_bar The admin bar.
	 * @param string       $id        Node ID.
	 * @param string       $title     Words.
	 * @param string       $extra     Extra class.
	 */
	private function heading( WP_Admin_Bar $admin_bar, string $id, string $title, string $extra = '' ): void {
		$admin_bar->add_node(
			array(
				'parent' => self::GROUP,
				'id'     => $id,
				'title'  => '<span class="eo-instances__heading-text">' . esc_html( $title ) . '</span>',
				'meta'   => array( 'class' => trim( 'eo-instances__heading ' . $extra ) ),
			)
		);
	}

	/**
	 * A link row.
	 *
	 * @param WP_Admin_Bar          $admin_bar The admin bar.
	 * @param string                $id        Node ID.
	 * @param array<string, mixed>  $row       Row.
	 * @param array<string, string> $labels    Environment labels.
	 * @param string                $extra     Extra class.
	 */
	private function row( WP_Admin_Bar $admin_bar, string $id, array $row, array $labels, string $extra ): void {
		$title = self::row_html( (string) $row['name'], (string) $row['host'], (string) $row['environment'], $labels );
		if ( ! empty( $row['starting'] ) ) {
			$title .= '<span class="screen-reader-text"> ' . esc_html__( '(added by your admin)', 'editorialorbit' ) . '</span>';
		}

		$admin_bar->add_node(
			array(
				'parent' => self::GROUP,
				'id'     => $id,
				'title'  => $title,
				'href'   => (string) $row['href'],
				'meta'   => array(
					'class' => 'eo-instances__row ' . $extra,
					'title' => (string) $row['url'],
				),
			)
		);
	}
}

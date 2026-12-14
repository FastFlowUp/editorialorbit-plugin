<?php
/**
 * Settings › Main site, the one screen of a connected site (EO-HUB-007, EO-HUB-001,
 * EO-HUB-004, EO-HUB-005; ADR-024).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\ConnectedSite;

use EditorialOrbit\Core\Admin\HelpLinks;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Connector;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Identity;
use EditorialOrbit\Vendor\EditorialOrbit\ConnectorCore\Rest\WebhookAdminController;

defined( 'ABSPATH' ) || exit;

/**
 * One page, `admin.php?page=eorb-main-site`, for `manage_options`, on a site in connected-site
 * mode (`eorb_site_mode = connected`). Rendered by PHP with WordPress's own admin styles; the
 * `connected-site` script sends the forms to the `/pairing` routes with `wp.apiFetch` and
 * reloads. States: not connected (paste a connection code, choose who posts are created as), a
 * connect link (`&eorb_pair={code}`: shows the main site's name and address and connects only
 * after Confirm), connected (main site, connected date, acts-as user, last contact, "Share
 * author email addresses", failed updates with Retry, Disconnect), outdated ("Update
 * EditorialOrbit to stay connected") and "Switch main site?". The UI says "main site" and
 * "connection code", never "master" or "pairing" (ux-guidelines §3, R383).
 */
final class MainSiteScreen {

	public const HANDLE = 'editorialorbit-connected-site';

	/**
	 * Screen hook suffix.
	 *
	 * @var string
	 */
	private string $hook = '';

	/**
	 * `admin_menu`: EditorialOrbit › Main site, the only EditorialOrbit page of a connected site.
	 */
	public function register(): void {
		$connector = Connector::instance();
		$pending   = null !== $connector && null !== $connector->pairing->switches()->pending();
		$hook      = add_menu_page(
			__( 'Main site', 'editorialorbit' ),
			// A switch or a move waits for this site's admin: a count badge (SCR-HUB-08).
			__( 'EditorialOrbit', 'editorialorbit' ) . ( $pending ? ' <span class="awaiting-mod count-1"><span class="pending-count">1</span></span>' : '' ),
			'manage_options',
			SiteMode::PAGE,
			array( $this, 'render' ),
			'dashicons-admin-site-alt3',
			59
		);
		add_submenu_page( SiteMode::PAGE, __( 'Main site', 'editorialorbit' ), __( 'Main site', 'editorialorbit' ), 'manage_options', SiteMode::PAGE, array( $this, 'render' ) );
		$this->hook = $hook;
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'load-' . $hook, static fn() => HelpLinks::add( SiteMode::PAGE, __( 'Main site', 'editorialorbit' ) ) );
	}

	/**
	 * `plugin_action_links_…`: a Settings link.
	 *
	 * @param mixed $links Links.
	 * @return mixed
	 */
	public function action_links( $links ) {
		if ( ! is_array( $links ) ) {
			return $links;
		}
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'editorialorbit' ) . '</a>' );

		return $links;
	}

	/**
	 * The screen's address.
	 *
	 * @param array<string, string> $args More query arguments.
	 */
	public static function url( array $args = array() ): string {
		return SiteMode::page_url( $args );
	}

	/**
	 * `admin_enqueue_scripts`.
	 *
	 * @param string $hook Screen hook.
	 */
	public function enqueue( $hook ): void {
		if ( $hook !== $this->hook ) {
			return;
		}

		$dir   = EORB_PATH . 'build/';
		$asset = is_readable( $dir . 'connected-site.asset.php' ) ? require $dir . 'connected-site.asset.php' : array();
		$deps  = is_array( $asset ) && is_array( $asset['dependencies'] ?? null ) ? array_values( array_filter( $asset['dependencies'], 'is_string' ) ) : array();
		$ver   = is_array( $asset ) && is_string( $asset['version'] ?? null ) ? $asset['version'] : EORB_VERSION;
		$url   = plugins_url( 'build/', EORB_FILE );

		if ( is_readable( $dir . 'connected-site.css' ) ) {
			wp_enqueue_style( self::HANDLE, $url . 'connected-site.css', array(), $ver );
		}
		wp_enqueue_script( self::HANDLE, $url . 'connected-site.js', array_values( array_unique( array_merge( $deps, array( 'wp-api-fetch', 'wp-i18n' ) ) ) ), $ver, true );
		wp_set_script_translations( self::HANDLE, 'editorialorbit', EORB_PATH . 'languages' );
	}

	/**
	 * Render the page.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage options for this site.', 'editorialorbit' ), 403 );
		}

		echo '<div class="wrap eorb-connector">';
		echo '<h1>' . esc_html__( 'Main site', 'editorialorbit' ) . '</h1>';
		echo '<p class="eorb-connector__intro">' . esc_html__( 'Your EditorialOrbit main site publishes to this site. Connect once with a connection code from the main site; no passwords are shared.', 'editorialorbit' ) . '</p>';
		echo '<div class="eorb-connector__status" role="status" aria-live="polite"></div>';

		$connector = Connector::instance();
		if ( null === $connector ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'The connection settings couldn\'t load. Reload the page; if it keeps happening, check Tools › Site Health.', 'editorialorbit' ) . '</p></div>';
			echo '</div>';
			return;
		}

		$pending = $connector->pairing->switches()->pending();
		if ( $connector->settings->is_paired() && 'switch' === ( $pending['type'] ?? null ) ) {
			$this->render_switch( $connector );
		} elseif ( $connector->settings->is_paired() ) {
			if ( null !== $pending ) {
				$this->render_switch( $connector ); // The moved notice, above the usual screen.
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only notice after a switch.
			if ( isset( $_GET['eorb_notice'] ) && 'old_not_told' === $_GET['eorb_notice'] ) {
				echo '<div class="notice notice-warning inline"><p>' . esc_html__( "The previous main site couldn't be told. It will be told the next time it connects.", 'editorialorbit' ) . '</p></div>';
			}
			$this->render_paired( $connector );
			$this->render_pair_form( $connector, __( 'Use a different main site', 'editorialorbit' ) );
		} else {
			$this->render_unpaired( $connector );
		}

		echo '</div>';
	}

	/**
	 * Not connected: the connection form (and the connect-link confirmation).
	 *
	 * @param Connector $connector Library.
	 */
	private function render_unpaired( Connector $connector ): void {
		$this->render_pair_form( $connector, __( 'Connect to a main site', 'editorialorbit' ) );
	}

	/**
	 * The pairing form: pasted code or connect link. On a paired site a code from another main
	 * site opens the switch screen instead of pairing (EO-HUB-020).
	 *
	 * @param Connector $connector Library.
	 * @param string    $title     Card heading.
	 */
	private function render_pair_form( Connector $connector, string $title ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: the code is only shown; pairing needs the confirm click (REST + nonce).
		$code    = isset( $_GET['eorb_pair'] ) && is_string( $_GET['eorb_pair'] ) ? sanitize_text_field( wp_unslash( $_GET['eorb_pair'] ) ) : '';
		$preview = '' === $code ? null : $connector->pairing->inspect( $code );
		$users   = $connector->pairing->eligible_users();

		echo '<div class="card eorb-connector__card">';
		echo '<h2>' . esc_html( $title ) . '</h2>';

		if ( is_array( $preview ) ) {
			echo '<p class="eorb-connector__confirm">';
			printf(
				/* translators: 1: main site name, 2: main site address. */
				esc_html__( 'Connect this site to %1$s (%2$s)? Nothing is connected until you confirm.', 'editorialorbit' ),
				'<strong>' . esc_html( $preview['master_name'] ) . '</strong>',
				esc_html( (string) wp_parse_url( $preview['master_url'], PHP_URL_HOST ) )
			);
			echo '</p>';
		} elseif ( null !== $preview ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $preview->get_error_message() ) . '</p></div>';
		} else {
			echo '<p>' . esc_html__( 'On your main site, open EditorialOrbit › Settings › Sites & feeds › Add site, then paste the connection code here. Codes work once, for 10 minutes.', 'editorialorbit' ) . '</p>';
		}

		echo '<form class="eorb-connector__form" data-eorb-action="pair">';
		echo '<p><label for="eorb-connector-code">' . esc_html__( 'Connection code', 'editorialorbit' ) . '</label><br />';
		echo '<textarea id="eorb-connector-code" name="code" rows="3" class="large-text code" required spellcheck="false" autocomplete="off">' . esc_textarea( $code ) . '</textarea></p>';

		echo '<p><label for="eorb-connector-acts-as">' . esc_html__( 'Posts from the main site are created as', 'editorialorbit' ) . '</label><br />';
		if ( array() === $users ) {
			echo '<span class="description">' . esc_html__( "No one here can edit and publish other people's posts. Add an Editor first.", 'editorialorbit' ) . '</span>';
		} else {
			echo '<select id="eorb-connector-acts-as" name="acts_as_user_id" required>';
			$current = get_current_user_id();
			foreach ( $users as $user ) {
				echo '<option value="' . esc_attr( (string) $user['id'] ) . '"' . selected( $current, $user['id'], false ) . '>' . esc_html( $user['name'] ) . '</option>';
			}
			echo '</select>';
			echo '<br /><span class="description">' . esc_html__( "This person's permissions apply to everything the main site does here. Choose an Editor or an Administrator.", 'editorialorbit' ) . '</span>';
		}
		echo '</p>';

		$label = is_array( $preview ) ? __( 'Confirm and connect', 'editorialorbit' ) : __( 'Connect to main site', 'editorialorbit' );
		echo '<p><button type="submit" class="button button-primary"' . disabled( array() === $users, true, false ) . '>' . esc_html( $label ) . '</button></p>';
		echo '</form>';
		echo '</div>';
	}

	/**
	 * SCR-HUB-08 "Switch main site?" and its moved variant (EO-HUB-020). WordPress's own admin
	 * styles (R312); the UI says "main site" and "security key".
	 *
	 * @param Connector $connector Library.
	 */
	private function render_switch( Connector $connector ): void {
		$view    = $connector->pairing->switches()->view()['pending'];
		$current = is_array( $view ) ? (array) $view['current'] : array();
		$new     = is_array( $view ) ? (array) $view['new'] : array();
		$now     = self::host( (string) ( $current['url'] ?? '' ) );
		$labels  = array(
			'production'  => __( 'Production', 'editorialorbit' ),
			'staging'     => __( 'Staging', 'editorialorbit' ),
			'development' => __( 'Development', 'editorialorbit' ),
			'local'       => __( 'Local', 'editorialorbit' ),
		);
		$env     = $labels[ (string) ( $new['environment'] ?? 'production' ) ] ?? '';

		if ( is_array( $view ) && 'moved' === $view['type'] ) {
			$to = self::host( (string) ( $new['url'] ?? '' ) );
			echo '<div class="notice notice-warning inline eorb-connector__moved">';
			/* translators: 1: the main site's recorded address, 2: its new address. */
			echo '<p><strong>' . esc_html( sprintf( __( '%1$s says it moved to %2$s', 'editorialorbit' ), $now, $to ) ) . '</strong></p>';
			/* translators: %s: the main site's recorded address. */
			echo '<p>' . esc_html( sprintf( __( "The request is signed with %s's security key. Approve only if you know about the move.", 'editorialorbit' ), $now ) ) . '</p>';
			echo '<p><button type="button" class="button" data-eorb-decision="not_now">' . esc_html__( 'Not now', 'editorialorbit' ) . '</button> ';
			echo '<button type="button" class="button button-primary" data-eorb-decision="approve_move" data-eorb-done="' . esc_attr__( 'New address approved', 'editorialorbit' ) . '">' . esc_html__( 'Approve the new address', 'editorialorbit' ) . '</button></p>';
			echo '</div>';
			return;
		}

		$to    = self::host( (string) ( $new['url'] ?? '' ) );
		$posts = (int) ( $current['posts'] ?? 0 );
		echo '<div class="card eorb-connector__card eorb-connector__switch">';
		echo '<h2>' . esc_html__( 'Switch main site?', 'editorialorbit' ) . '</h2>';
		echo '<p>' . esc_html__( 'Someone is trying to connect this site to a different main site.', 'editorialorbit' ) . '</p>';
		echo '<ul class="eorb-connector__sides">';
		echo '<li class="eorb-connector__side"><h3>' . esc_html__( 'Now', 'editorialorbit' ) . '</h3><p>' . esc_html( (string) ( $current['name'] ?? '' ) . ' · ' . $now ) . '</p>';
		/* translators: %s: date the pairing was made. */
		echo '<p class="description">' . esc_html( sprintf( __( 'Since %s', 'editorialorbit' ), self::date( (string) ( $current['since'] ?? '' ) ) ) ) . '</p>';
		/* translators: %d: number of posts that came from the main site. */
		echo '<p class="description">' . esc_html( sprintf( _n( '%d post came from it', '%d posts came from it', $posts, 'editorialorbit' ), $posts ) ) . '</p></li>';
		echo '<li class="eorb-connector__side"><h3>' . esc_html__( 'New', 'editorialorbit' ) . '</h3><p>' . esc_html( (string) ( $new['name'] ?? '' ) . ' · ' . $to ) . '</p><p class="description">' . esc_html( $env ) . '</p></li>';
		echo '</ul>';
		echo '<h3>' . esc_html__( 'What happens if you switch', 'editorialorbit' ) . '</h3><ul class="ul-disc">';
		/* translators: %s: current main site address. */
		echo '<li>' . esc_html( sprintf( __( '%s will stop sending content here. Posts it sent stay on this site.', 'editorialorbit' ), $now ) ) . '</li>';
		/* translators: %s: new main site address. */
		echo '<li>' . esc_html( sprintf( __( '%s can publish here instead.', 'editorialorbit' ), $to ) ) . '</li>';
		// Only a production site refuses a non-production main site (EO-HUB-019, R587).
		if ( 'production' !== ( $new['environment'] ?? 'production' ) && 'production' === Identity::environment() ) {
			echo '<li>' . esc_html__( "It's a staging site, so it can't publish to this production site unless you allow it.", 'editorialorbit' ) . '</li>';
		}
		echo '</ul><p>';
		/* translators: %s: current main site address. */
		echo '<button type="button" class="button" data-eorb-decision="keep" data-eorb-done="' . esc_attr( sprintf( __( 'Still connected to %s', 'editorialorbit' ), $now ) ) . '">' . esc_html( sprintf( __( 'Keep %s', 'editorialorbit' ), $now ) ) . '</button> ';
		printf(
			'<button type="button" class="button button-primary" data-eorb-decision="switch" data-eorb-confirm="%1$s" data-eorb-done="%2$s">%3$s</button>',
			/* translators: 1: new main site, 2: current main site, 3: number of posts. */
			esc_attr( sprintf( _n( "Switch to %1\$s? %2\$s won't be able to update the %3\$d post it sent.", "Switch to %1\$s? %2\$s won't be able to update the %3\$d posts it sent.", $posts, 'editorialorbit' ), $to, $now, $posts ) ),
			/* translators: %s: new main site address. */
			esc_attr( sprintf( __( 'Now connected to %s', 'editorialorbit' ), $to ) ),
			/* translators: %s: new main site address. */
			esc_html( sprintf( __( 'Switch to %s', 'editorialorbit' ), $to ) )
		);
		echo '</p></div>';
	}

	/**
	 * Host and path of an address, for the switch screen.
	 *
	 * @param string $url Address.
	 */
	private static function host( string $url ): string {
		return rtrim( (string) preg_replace( '#^[a-z][a-z0-9+.-]*://#i', '', $url ), '/' );
	}

	/**
	 * Paired: main site, health, preferences, failed updates, Disconnect.
	 *
	 * @param Connector $connector Library.
	 */
	private function render_paired( Connector $connector ): void {
		$pairing = (array) $connector->settings->pairing();
		$master  = $connector->pairing->master_summary();
		$failed  = WebhookAdminController::shape_failed( $connector->events->failed() );
		$users   = $connector->pairing->eligible_users();
		$host    = (string) wp_parse_url( (string) $master['url'], PHP_URL_HOST );

		if ( $connector->health->is_outdated() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Update EditorialOrbit to stay connected.', 'editorialorbit' ) . '</p></div>';
		}

		echo '<div class="card eorb-connector__card">';
		printf(
			'<h2>%s</h2>',
			sprintf(
				/* translators: %s: main site name. */
				esc_html__( 'Connected to %s', 'editorialorbit' ),
				esc_html( (string) $master['name'] )
			)
		);

		echo '<table class="form-table eorb-connector__details" role="presentation"><tbody>';
		$this->row( __( 'Main site', 'editorialorbit' ), '<a href="' . esc_url( (string) $master['url'] ) . '">' . esc_html( '' !== $host ? $host : (string) $master['url'] ) . '</a>' );
		$this->row( __( 'Connected on', 'editorialorbit' ), esc_html( self::date( (string) $master['paired_at'] ) ) );
		$this->row(
			__( 'Last contact', 'editorialorbit' ),
			esc_html( is_string( $pairing['last_contact_at'] ?? null ) ? self::date( $pairing['last_contact_at'] ) : __( 'Not yet', 'editorialorbit' ) )
		);

		$select  = '<form class="eorb-connector__inline-form" data-eorb-action="acts-as"><label class="screen-reader-text" for="eorb-connector-acts-as">' . esc_html__( 'Posts from the main site are created as', 'editorialorbit' ) . '</label>';
		$select .= '<select id="eorb-connector-acts-as" name="acts_as_user_id">';
		foreach ( $users as $user ) {
			$select .= '<option value="' . esc_attr( (string) $user['id'] ) . '"' . selected( (int) $master['acts_as_user']['id'], $user['id'], false ) . '>' . esc_html( $user['name'] ) . '</option>';
		}
		$select .= '</select> <button type="submit" class="button">' . esc_html__( 'Save', 'editorialorbit' ) . '</button></form>';
		$this->row( __( 'Posts are created as', 'editorialorbit' ), $select );

		$share  = '<label><input type="checkbox" data-eorb-action="share-emails"' . checked( $connector->settings->share_author_emails(), true, false ) . ' /> ' . esc_html__( 'Share author email addresses with the main site', 'editorialorbit' ) . '</label>';
		$share .= '<p class="description">' . esc_html__( 'Helps the main site match its people to authors here. Off: only names and user IDs are shared.', 'editorialorbit' ) . '</p>';
		$this->row( __( 'Authors', 'editorialorbit' ), $share );

		$staging  = '<label><input type="checkbox" data-eorb-action="accept-staging"' . checked( $connector->settings->accept_staging_master(), true, false ) . ' /> ' . esc_html__( 'Accept content from a staging main site', 'editorialorbit' ) . '</label>';
		$staging .= '<p class="description">' . esc_html__( 'Off: a staging or development copy of the main site can\'t publish here. Turn it on only for a launch rehearsal; the main site must also allow it in its wp-config.php.', 'editorialorbit' ) . '</p>';
		$this->row( __( 'Staging main sites', 'editorialorbit' ), $staging );
		echo '</tbody></table>';
		echo '</div>';

		echo '<div class="card eorb-connector__card">';
		echo '<h2>' . esc_html__( 'Updates sent to the main site', 'editorialorbit' ) . '</h2>';
		if ( array() === $failed ) {
			echo '<p>' . esc_html__( 'Every change made here to posts from the main site has reached it.', 'editorialorbit' ) . '</p>';
		} else {
			printf(
				'<p><strong>%s</strong></p>',
				esc_html(
					sprintf(
						/* translators: %d: number of updates that failed. */
						_n( '%d update didn’t reach the main site after 24 hours of trying.', '%d updates didn’t reach the main site after 24 hours of trying.', count( $failed ), 'editorialorbit' ),
						count( $failed )
					)
				)
			);
			echo '<ul class="eorb-connector__failed">';
			foreach ( $failed as $event ) {
				$title = $event['post_id'] > 0 ? get_the_title( $event['post_id'] ) : '';
				echo '<li><span>' . esc_html( self::event_label( $event['event'] ) . ( '' !== $title ? ' · ' . $title : '' ) . ' · ' . self::date( $event['created_at'] ) ) . '</span> ';
				echo '<button type="button" class="button button-small" data-eorb-action="retry" data-event-id="' . esc_attr( $event['event_id'] ) . '">' . esc_html__( 'Retry', 'editorialorbit' ) . '</button></li>';
			}
			echo '</ul>';
		}
		echo '</div>';

		echo '<div class="card eorb-connector__card eorb-connector__danger">';
		echo '<h2>' . esc_html__( 'Disconnect', 'editorialorbit' ) . '</h2>';
		echo '<p>' . esc_html(
			sprintf(
				/* translators: %s: main site address. */
				__( '%s will stop sending content here. Posts it sent stay on this site.', 'editorialorbit' ),
				'' !== $host ? $host : (string) $master['name']
			)
		) . '</p>';
		echo '<p><button type="button" class="button eorb-connector__disconnect" data-eorb-action="disconnect" data-confirm="' . esc_attr(
			sprintf(
				/* translators: %s: main site address. */
				__( 'Disconnect from %s? It won’t be able to update the posts it sent. The posts stay on this site.', 'editorialorbit' ),
				'' !== $host ? $host : (string) $master['name']
			)
		) . '">' . esc_html__( 'Disconnect', 'editorialorbit' ) . '</button></p>';
		echo '</div>';
	}

	/**
	 * One details row.
	 *
	 * @param string $label Label (plain text).
	 * @param string $html  Value (already escaped).
	 */
	private function row( string $label, string $html ): void {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . $html . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $html is escaped by every caller.
	}

	/**
	 * A date in the site's format and timezone.
	 *
	 * @param string $iso RFC 3339.
	 */
	private static function date( string $iso ): string {
		$time = strtotime( $iso );

		return false === $time ? '' : (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time );
	}

	/**
	 * Plain words for an event.
	 *
	 * @param string $event Event key.
	 */
	private static function event_label( string $event ): string {
		$labels = array(
			'post.updated'      => __( 'Post edited', 'editorialorbit' ),
			'post.unpublished'  => __( 'Post unpublished', 'editorialorbit' ),
			'post.trashed'      => __( 'Post moved to the Trash', 'editorialorbit' ),
			'post.deleted'      => __( 'Post deleted', 'editorialorbit' ),
			'post.published'    => __( 'Scheduled post published', 'editorialorbit' ),
			'structure.changed' => __( 'Categories, tags or people changed', 'editorialorbit' ),
			'health.changed'    => __( 'Site versions changed', 'editorialorbit' ),
		);

		return $labels[ $event ] ?? $event;
	}
}

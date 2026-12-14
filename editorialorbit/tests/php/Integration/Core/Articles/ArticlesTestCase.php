<?php
/**
 * Shared set-up for related posts and the "Updated" date (EO-CORE-023, EO-CORE-024).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Core\Articles;

use EditorialOrbit\Core\Articles\ArticlesServiceProvider;
use EditorialOrbit\Core\Articles\ArticlesSettings;
use EditorialOrbit\Core\Articles\RelatedPosts;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Plugin;
use EditorialOrbit\Support\Dates;
use EditorialOrbit\Tests\Integration\Core\Rest\RestTestCase;

/**
 * The provider is a core one (always on); boot() again adds the hooks a previous test's
 * tear-down removed (the same callbacks, so nothing runs twice).
 */
abstract class ArticlesTestCase extends RestTestCase {

	/**
	 * Set up.
	 */
	public function set_up(): void {
		parent::set_up();

		$found = false;
		foreach ( Plugin::instance()->providers() as $provider ) {
			if ( $provider instanceof ArticlesServiceProvider ) {
				$provider->boot();
				$found = true;
			}
		}
		if ( ! $found ) {
			Plugin::instance()->add_provider( new ArticlesServiceProvider() );
		}

		// Fixtures publish directly; the approval check is the Workflows module's business.
		add_filter( 'eorb_gated_post_types', '__return_empty_array' );

		delete_option( ArticlesSettings::OPTION );
		$this->settings()->forget();
		RelatedPosts::bump();

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- core global, reset between tests.
		rest_get_server();
	}

	/**
	 * The container.
	 */
	protected function container(): Container {
		return Plugin::instance()->container();
	}

	/**
	 * The settings reader.
	 */
	protected function settings(): ArticlesSettings {
		return $this->container()->get( ArticlesSettings::class );
	}

	/**
	 * Store settings straight in the option.
	 *
	 * @param array<string, mixed> $values Values.
	 */
	protected function set_settings( array $values ): void {
		update_option( ArticlesSettings::OPTION, $values );
		$this->settings()->forget();
	}

	/**
	 * A published post.
	 *
	 * @param array<string, mixed> $args Overrides.
	 */
	protected function post( array $args = array() ): int {
		return (int) self::factory()->post->create(
			array_merge(
				array(
					'post_status' => 'publish',
					'post_type'   => 'post',
					'post_title'  => 'Post ' . wp_generate_password( 6, false ),
				),
				$args
			)
		);
	}

	/**
	 * A post published `$days` ago.
	 *
	 * @param int                  $days Days ago.
	 * @param array<string, mixed> $args Overrides.
	 */
	protected function post_days_ago( int $days, array $args = array() ): int {
		$date = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );

		return $this->post(
			array_merge(
				array(
					'post_date'     => get_date_from_gmt( $date ),
					'post_date_gmt' => $date,
				),
				$args
			)
		);
	}

	/**
	 * A task for a post, in a campaign (written straight to `eorb_tasks`).
	 *
	 * @param int      $post_id     Post.
	 * @param int|null $campaign_id Campaign.
	 */
	protected function task( int $post_id, ?int $campaign_id ): int {
		global $wpdb;
		$table    = $wpdb->prefix . 'eorb_tasks';
		$now      = Dates::now_utc();
		$existing = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE post_id = %d', $table, $post_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixture.
		if ( $existing > 0 ) {
			$wpdb->update( $table, array( 'campaign_id' => $campaign_id ), array( 'id' => $existing ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixture.
			return $existing;
		}
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- fixture.
			$table,
			array(
				'post_id'     => $post_id,
				'post_type'   => 'post',
				'title'       => get_the_title( $post_id ),
				'status'      => 'published',
				'campaign_id' => $campaign_id,
				'created_at'  => $now,
				'updated_at'  => $now,
			)
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Sign in with a new user of a role.
	 *
	 * @param string $role Role.
	 */
	protected function as_role( string $role ): int {
		$user = (int) self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $user );

		return $user;
	}
}

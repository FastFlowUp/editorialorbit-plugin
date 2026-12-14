<?php
/**
 * Custom fields arrive matched by key (R750; EO-HUB-002).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the tests use WordPress's own `auth_post_meta_{key}` filter.

namespace EditorialOrbit\Tests\Integration\Modules\ConnectedSite;

/**
 * `fields.meta` is stored as post meta under the same key, never over protected keys or values
 * EditorialOrbit didn't write, only when the acts-as user may edit that meta.
 *
 * @covers TC-HUB-002m
 */
final class FieldSyncTest extends IntegrationTestCase {

	public function set_up(): void {
		parent::set_up();
		$this->pair();
	}

	/**
	 * Send a publication with these fields.
	 *
	 * @param array<string, mixed>|null $meta  `fields.meta`, or null to leave `fields` out.
	 * @param string                    $title Title (a new one makes a new hash).
	 * @return array<string, mixed> Response data.
	 */
	private function send( ?array $meta, string $title ): array {
		$changes = array( 'title' => $title );
		if ( null !== $meta ) {
			$changes['fields'] = array( 'meta' => $meta );
		}
		$response = $this->signed( 'PUT', '/connector/publications/pt_fields', array(), $this->payload( $changes ) );
		$this->assertContains( $response->get_status(), array( 200, 201 ), (string) wp_json_encode( $response->get_data() ) );

		return $response->get_data();
	}

	public function test_fields_are_stored_under_the_same_key(): void {
		$data = $this->send(
			array(
				'region'   => 'EMEA',
				'reviewed' => '1',
				'markets'  => array( 'UK', 'DE' ),
				'pages'    => 12,
			),
			'Fields one'
		);
		$post = (int) $data['post_id'];

		$this->assertSame( 'EMEA', get_post_meta( $post, 'region', true ) );
		$this->assertSame( '1', get_post_meta( $post, 'reviewed', true ) );
		$this->assertSame( array( 'UK', 'DE' ), get_post_meta( $post, 'markets', true ) );
		$this->assertSame( '12', (string) get_post_meta( $post, 'pages', true ) );
		$this->assertSame( array( 'markets', 'pages', 'region', 'reviewed' ), get_post_meta( $post, '_eorb_hub_fields_written', true ) );
		$this->assertSame( array(), array_values( array_filter( $data['warnings'] ?? array(), static fn( array $w ): bool => 'field_ignored' === $w['code'] ) ) );

		// A changed value is updated; a field the main site stops sending (cleared) is deleted.
		$this->send( array( 'region' => 'APAC' ), 'Fields two' );
		$this->assertSame( 'APAC', get_post_meta( $post, 'region', true ) );
		$this->assertFalse( metadata_exists( 'post', $post, 'reviewed' ) );
		$this->assertFalse( metadata_exists( 'post', $post, 'markets' ) );
		$this->assertSame( array( 'region' ), get_post_meta( $post, '_eorb_hub_fields_written', true ) );

		// `fields` left out (the site's "Send custom fields" is off): nothing changes.
		$this->send( null, 'Fields three' );
		$this->assertSame( 'APAC', get_post_meta( $post, 'region', true ) );
	}

	public function test_protected_and_foreign_keys_are_never_overwritten(): void {
		$first = $this->send( array( 'region' => 'EMEA' ), 'Guarded one' );
		$post  = (int) $first['post_id'];
		// Values the site or another plugin keeps on the same post.
		update_post_meta( $post, 'theme_layout', 'wide' );
		update_post_meta( $post, '_wp_page_template', 'page-wide.php' );

		$data = $this->send(
			array(
				'region'            => 'APAC',
				'theme_layout'      => 'narrow',
				'_wp_page_template' => 'evil.php',
				'_edit_lock'        => '1:1',
				'Bad Key'           => 'x',
			),
			'Guarded two'
		);

		$this->assertSame( 'APAC', get_post_meta( $post, 'region', true ) );
		$this->assertSame( 'wide', get_post_meta( $post, 'theme_layout', true ) );
		$this->assertSame( 'page-wide.php', get_post_meta( $post, '_wp_page_template', true ) );
		$this->assertNotSame( '1:1', get_post_meta( $post, '_edit_lock', true ) );
		$this->assertFalse( metadata_exists( 'post', $post, 'Bad Key' ) );
		$ignored = array_column( array_filter( $data['warnings'], static fn( array $w ): bool => 'field_ignored' === $w['code'] ), 'field' );
		sort( $ignored );
		$this->assertSame( array( 'meta.Bad Key', 'meta._edit_lock', 'meta._wp_page_template', 'meta.theme_layout' ), $ignored );
		$this->assertSame( array( 'region' ), get_post_meta( $post, '_eorb_hub_fields_written', true ) );
	}

	public function test_the_acts_as_user_must_be_allowed_to_edit_the_field(): void {
		$deny = static fn(): bool => false;
		$this->add( 'auth_post_meta_secret_score', $deny );

		$data = $this->send(
			array(
				'secret_score' => '99',
				'region'       => 'EMEA',
			),
			'Caps one'
		);
		$post = (int) $data['post_id'];

		$this->assertFalse( metadata_exists( 'post', $post, 'secret_score' ) );
		$this->assertSame( 'EMEA', get_post_meta( $post, 'region', true ) );
		$this->assertContains(
			array(
				'code'  => 'field_ignored',
				'field' => 'meta.secret_score',
			),
			$data['warnings']
		);
	}
}

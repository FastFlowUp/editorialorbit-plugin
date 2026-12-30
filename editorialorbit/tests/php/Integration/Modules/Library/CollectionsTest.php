<?php
/**
 * Collections and the zip download (EO-LIB-004).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Library;

use EditorialOrbit\Core\Exports\ExportService;
use EditorialOrbit\Modules\Library\Collections\CollectionService;
use ZipArchive;

/**
 * `/collections` routes.
 */
final class CollectionsTest extends LibraryTestCase {

	/**
	 * Name is required.
	 *
	 * @covers TC-LIB-004b
	 */
	public function test_name_is_required(): void {
		$this->sign_in( 'editor' );
		$response = $this->call( 'POST', '/collections', array( 'description' => 'x' ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_missing_callback_param', $response->as_error()->get_error_code() );
	}

	/**
	 * One asset in two collections keeps its folder; order and removal persist; deleting keeps files.
	 *
	 * @covers TC-LIB-004
	 * @covers TC-LIB-004c
	 * @covers TC-LIB-004d
	 * @covers TC-LIB-004f
	 */
	public function test_membership_order_and_delete(): void {
		$this->sign_in( 'editor' );
		$brand = $this->folders()->create( 'Brand' );
		$a     = $this->attachment( 'a.png' );
		$b     = $this->attachment( 'b.png' );
		$c     = $this->attachment( 'c.png' );
		$this->folders()->move( array( $a ), $brand['id'] );

		$first = $this->call(
			'POST',
			'/collections',
			array(
				'name'        => 'Lumen 3.0 launch kit',
				'description' => 'Everything for the launch',
			)
		);
		$this->assertSame( 201, $first->get_status() );
		$first_id  = (int) $first->get_data()['id'];
		$second_id = (int) $this->call( 'POST', '/collections', array( 'name' => 'Partner kit' ) )->get_data()['id'];

		$this->call( 'PUT', "/collections/$first_id/items", array( 'items' => array( $a, $b, $c ) ) );
		$this->call( 'PUT', "/collections/$second_id/items", array( 'items' => array( $a ) ) );
		$this->assertSame( $brand['id'], $this->folders()->folder_of( $a ), 'Folders are untouched.' );

		$reordered = $this->call( 'PUT', "/collections/$first_id/items", array( 'items' => array( $c, $a ) ) )->get_data();
		$this->assertSame( array( $c, $a ), wp_list_pluck( $reordered['items'], 'attachment_id' ) );
		$this->assertSame( 2, $reordered['count'] );
		$this->assertNotNull( get_post( $b ), 'Removing from a collection keeps the file.' );

		$list = $this->call( 'GET', '/collections' )->get_data();
		$this->assertCount( 2, $list );

		$this->assertSame( array( 'deleted' => true ), $this->call( 'DELETE', "/collections/$first_id" )->get_data() );
		$this->assertNotNull( get_post( $a ) );
		$this->assertSame( 404, $this->call( 'GET', "/collections/$first_id" )->get_status() );
	}

	/**
	 * Authors read but can't change.
	 *
	 * @covers TC-LIB-004g
	 */
	public function test_author_reads_only(): void {
		$this->sign_in( 'editor' );
		$id = (int) $this->call( 'POST', '/collections', array( 'name' => 'Kit' ) )->get_data()['id'];

		$this->sign_in( 'author' );
		$this->assertSame( 200, $this->call( 'GET', '/collections' )->get_status() );
		$this->assertSame( 403, $this->call( 'POST', '/collections', array( 'name' => 'X' ) )->get_status() );
		$this->assertSame( 403, $this->call( 'PATCH', "/collections/$id", array( 'name' => 'X' ) )->get_status() );
		$this->assertSame( 403, $this->call( 'DELETE', "/collections/$id" )->get_status() );
		$this->assertSame( 403, $this->call( 'PUT', "/collections/$id/items", array( 'items' => array() ) )->get_status() );
	}

	/**
	 * The zip holds every original.
	 *
	 * @covers TC-LIB-004e
	 */
	public function test_zip_download(): void {
		$user  = $this->sign_in( 'editor' );
		$files = array( $this->upload(), $this->upload() );
		$id    = (int) $this->call( 'POST', '/collections', array( 'name' => 'Zip me' ) )->get_data()['id'];
		$this->call( 'PUT', "/collections/$id/items", array( 'items' => $files ) );

		$response = $this->call( 'POST', "/collections/$id/download" );
		$this->assertSame( 202, $response->get_status() );
		$export_id = (int) $response->get_data()['export_id'];

		$this->get( CollectionService::class )->run_zip(
			array(
				'export_id'     => $export_id,
				'collection_id' => $id,
			)
		);

		$exports = $this->get( ExportService::class );
		$export  = $exports->find( $export_id );
		$this->assertSame( 'done', $export['status'] );
		$this->assertTrue( $exports->can_access( $user, $export ) );
		$zip = new ZipArchive();
		$this->assertTrue( $zip->open( (string) $exports->path( (string) $export['file_path'] ) ) );
		$this->assertSame( 2, $zip->numFiles ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive property.
		$zip->close();
	}

	/**
	 * A linked campaign's title, ID and link are for people who may view that campaign: others
	 * see a collection without one, in the list, alone and by filter, and can't link or unlink it.
	 *
	 * @covers TC-LIB-004j
	 */
	public function test_a_hidden_campaign_is_not_revealed(): void {
		global $wpdb;
		$plugin = \EditorialOrbit\Plugin::instance();
		if ( ! $plugin->container()->has( \EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository::class ) ) {
			$plugin->add_provider( new \EditorialOrbit\Modules\Plan\CampaignsServiceProvider() );
		}
		$owner = $this->sign_in( 'administrator' );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- test fixture.
			$wpdb->prefix . 'eorb_campaigns',
			array(
				'title'      => 'Secret acquisition',
				'members'    => '{"users":[],"roles":["administrator"]}',
				'path'       => '/',
				'owner_id'   => $owner,
				'created_at' => '2026-10-01 00:00:00',
				'updated_at' => '2026-10-01 00:00:00',
			)
		);
		$campaign = (int) $wpdb->insert_id;
		$wpdb->update( $wpdb->prefix . 'eorb_campaigns', array( 'path' => '/' . $campaign . '/' ), array( 'id' => $campaign ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- test fixture.
		$made = $this->call(
			'POST',
			'/collections',
			array(
				'name'        => 'Kit',
				'campaign_id' => $campaign,
			)
		);
		$this->assertSame( 201, $made->get_status(), (string) wp_json_encode( $made->get_data() ) );
		$id = (int) $made->get_data()['id'];
		$this->assertSame( 'Secret acquisition', $made->get_data()['campaign']['title'] );

		$author = $this->sign_in( 'author' );
		get_userdata( $author )->add_cap( 'eorb_manage_collections' );
		get_userdata( $author )->add_cap( 'eorb_manage_campaigns', false );
		wp_set_current_user( 0 );
		wp_set_current_user( $author );
		$this->assertFalse( current_user_can( 'eorb_view_campaign', $campaign ) );
		foreach ( array( $this->call( 'GET', "/collections/$id" )->get_data(), $this->call( 'GET', '/collections' )->get_data()[0] ) as $seen ) {
			$this->assertNull( $seen['campaign'] );
			$this->assertNull( $seen['campaign_id'] );
			$this->assertStringNotContainsString( 'Secret', (string) wp_json_encode( $seen ) );
		}
		$this->assertSame( array(), $this->call( 'GET', '/collections', array( 'campaign_id' => $campaign ) )->get_data(), 'The filter doesn\'t give the link away.' );
		$this->assertSame(
			400,
			$this->call(
				'POST',
				'/collections',
				array(
					'name'        => 'Mine',
					'campaign_id' => $campaign,
				)
			)->get_status()
		);
		$saved = $this->call(
			'PATCH',
			"/collections/$id",
			array(
				'name'        => 'Kit 2',
				'campaign_id' => null,
			)
		);
		$this->assertSame( 200, $saved->get_status() );

		wp_set_current_user( $owner );
		$this->assertSame( $campaign, $this->call( 'GET', "/collections/$id" )->get_data()['campaign_id'], 'Saving didn\'t unlink the campaign they can\'t see.' );
	}
}

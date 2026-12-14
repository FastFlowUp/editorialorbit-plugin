<?php
/**
 * Sub-campaigns inherit members and labels from their parent (M1-T102, EO-PLAN-024).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Integration\Modules\Plan;

use EditorialOrbit\Core\Labels\LabelType;
use EditorialOrbit\Core\Labels\LabelTypeRegistry;
use EditorialOrbit\Core\Labels\LabelTypeRepository;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;

/**
 * Members and labels are read through the parent chain while a sub-campaign inherits, so
 * parent changes and moves apply at once; switching off keeps a copy as the campaign's own.
 */
final class CampaignInheritanceTest extends CampaignsTestCase {

	/**
	 * `editor1` (a contributor here).
	 *
	 * @var int
	 */
	private int $editor1;

	/**
	 * `editor2` (a contributor here).
	 *
	 * @var int
	 */
	private int $editor2;

	/**
	 * Slug of the label type made for the test.
	 *
	 * @var string
	 */
	private string $slug;

	public function set_up(): void {
		parent::set_up();

		$this->sign_in( 'administrator' );
		// Contributors: not campaign managers (editors are) and not in the Author role members.
		$this->editor1 = self::factory()->user->create( array( 'role' => 'contributor' ) );
		$this->editor2 = self::factory()->user->create( array( 'role' => 'contributor' ) );

		$this->slug = 'inh' . substr( md5( uniqid( '', true ) ), 0, 12 );
		$type       = $this->container()->get( LabelTypeRegistry::class )->create(
			array(
				'name'         => 'Topic ' . $this->slug,
				'slug'         => $this->slug,
				'object_types' => array( 'task', 'campaign' ),
			)
		);
		wp_insert_term( 'Pricing', $type->taxonomy, array( 'slug' => 'pricing' ) );
		wp_insert_term( 'Security', $type->taxonomy, array( 'slug' => 'security' ) );
		wp_insert_term( 'Webinars', $type->taxonomy, array( 'slug' => 'webinars' ) );
	}

	public function tear_down(): void {
		foreach ( get_taxonomies() as $taxonomy ) {
			if ( str_starts_with( (string) $taxonomy, LabelType::TAXONOMY_PREFIX ) ) {
				unregister_taxonomy( (string) $taxonomy );
			}
		}
		$this->container()->get( LabelTypeRepository::class )->flush();
		parent::tear_down();
	}

	/**
	 * A parent with members `editor1` and role Author and the label "Pricing".
	 *
	 * @param string $title Title.
	 */
	private function parent_campaign( string $title = 'Q4 Product Launch' ): int {
		return $this->make_campaign(
			array(
				'title'   => $title,
				'members' => array(
					'users' => array( $this->editor1 ),
					'roles' => array( 'author' ),
				),
				'labels'  => array( $this->slug => array( 'pricing' ) ),
			)
		);
	}

	/**
	 * A campaign as the API shows it.
	 *
	 * @param int $id Campaign ID.
	 * @return array<string, mixed>
	 */
	private function read( int $id ): array {
		$this->container()->get( CampaignRepository::class )->forget();
		$response = $this->call( 'GET', '/campaigns/' . $id );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $response->get_data();
	}

	/**
	 * Label slugs of a campaign shape.
	 *
	 * @param array<string, mixed> $campaign Campaign shape.
	 * @return list<string>
	 */
	private function topics( array $campaign ): array {
		$labels = (array) $campaign['labels'];

		return array_values( array_map( static fn( array $term ): string => $term['slug'], $labels[ $this->slug ] ?? array() ) );
	}

	/**
	 * A new sub-campaign inherits: members and labels match the parent's.
	 *
	 * @covers TC-PLAN-024
	 */
	public function test_new_sub_campaign_inherits_members_and_labels(): void {
		$parent = $this->parent_campaign();
		$child  = $this->make_campaign(
			array(
				'title'     => 'Launch webinars',
				'parent_id' => $parent,
				// Ignored while it inherits.
				'labels'    => array( $this->slug => array( 'security' ) ),
			)
		);

		$data = $this->read( $child );
		$this->assertTrue( $data['inherit_from_parent'] );
		$this->assertSame( $parent, $data['inherited_from']['id'] );
		$this->assertSame(
			array(
				'users' => array( $this->editor1 ),
				'roles' => array( 'author' ),
			),
			$data['members']
		);
		$this->assertSame( array( 'pricing' ), $this->topics( $data ) );
		$this->assertNull( $this->read( $parent )['inherited_from'] );

		// Visibility follows: a member of the parent sees the child, others don't.
		wp_set_current_user( $this->editor1 );
		$this->assertSame( 200, $this->call( 'GET', '/campaigns/' . $child )->get_status() );
		wp_set_current_user( $this->editor2 );
		$this->assertSame( 404, $this->call( 'GET', '/campaigns/' . $child )->get_status() );
	}

	/**
	 * Changes to the parent apply to an inheriting child, also two levels down.
	 *
	 * @covers TC-PLAN-024b
	 */
	public function test_parent_changes_apply_to_inheriting_children(): void {
		$parent     = $this->parent_campaign();
		$child      = $this->make_campaign(
			array(
				'title'     => 'Launch webinars',
				'parent_id' => $parent,
			)
		);
		$grandchild = $this->make_campaign(
			array(
				'title'     => 'EMEA webinar',
				'parent_id' => $child,
			)
		);

		$response = $this->call(
			'PATCH',
			'/campaigns/' . $parent,
			array(
				'members' => array(
					'users' => array( $this->editor1, $this->editor2 ),
					'roles' => array( 'author' ),
				),
				'labels'  => array( $this->slug => array( 'pricing', 'webinars' ) ),
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		foreach ( array( $child, $grandchild ) as $id ) {
			$data = $this->read( $id );
			$this->assertContains( $this->editor2, $data['members']['users'] );
			$this->assertSame( array( 'pricing', 'webinars' ), $this->topics( $data ) );
			$this->assertSame( $parent, $data['inherited_from']['id'] );
		}

		wp_set_current_user( $this->editor2 );
		$this->assertSame( 200, $this->call( 'GET', '/campaigns/' . $grandchild )->get_status() );
	}

	/**
	 * Off: the child keeps a copy as its own, edits stay its own, parent changes no longer
	 * apply. On again: the parent's values are back. Own labels while inheriting are refused.
	 *
	 * @covers TC-PLAN-024c (API part)
	 * @covers TC-PLAN-024e
	 */
	public function test_switching_inheritance_off_and_on(): void {
		$parent = $this->parent_campaign();
		$child  = $this->make_campaign(
			array(
				'title'     => 'Launch webinars',
				'parent_id' => $parent,
			)
		);

		// Own members or labels while inheriting are refused.
		$refused = $this->call( 'PATCH', '/campaigns/' . $child, array( 'labels' => array( $this->slug => array( 'security' ) ) ) );
		$this->assertSame( 400, $refused->get_status() );
		$this->assertSame( 'rest_invalid_param', $refused->get_data()['code'] );
		$this->assertArrayHasKey( 'labels', $refused->get_data()['data']['params'] );

		// Switching off starts from the parent's values.
		$off = $this->call( 'PATCH', '/campaigns/' . $child, array( 'inherit_from_parent' => false ) );
		$this->assertSame( 200, $off->get_status(), (string) wp_json_encode( $off->get_data() ) );
		$this->assertFalse( $off->get_data()['inherit_from_parent'] );
		$this->assertNull( $off->get_data()['inherited_from'] );
		$this->assertSame( array( $this->editor1 ), $off->get_data()['members']['users'] );
		$this->assertSame( array( 'pricing' ), $this->topics( $off->get_data() ) );

		// Its own values change; parent changes no longer apply.
		$own = $this->call(
			'PATCH',
			'/campaigns/' . $child,
			array(
				'members' => array(
					'users' => array( $this->editor2 ),
					'roles' => array(),
				),
				'labels'  => array( $this->slug => array( 'webinars' ) ),
			)
		);
		$this->assertSame( 200, $own->get_status(), (string) wp_json_encode( $own->get_data() ) );
		$this->call( 'PATCH', '/campaigns/' . $parent, array( 'labels' => array( $this->slug => array( 'security' ) ) ) );

		$data = $this->read( $child );
		$this->assertSame( array( $this->editor2 ), $data['members']['users'] );
		$this->assertSame( array( 'webinars' ), $this->topics( $data ) );

		wp_set_current_user( $this->editor1 );
		$this->assertSame( 404, $this->call( 'GET', '/campaigns/' . $child )->get_status() );
		wp_set_current_user( $this->editor2 );
		$this->assertSame( 200, $this->call( 'GET', '/campaigns/' . $child )->get_status() );

		// On again: the parent's values apply.
		$this->sign_in( 'administrator' );
		$on = $this->call( 'PATCH', '/campaigns/' . $child, array( 'inherit_from_parent' => true ) );
		$this->assertSame( 200, $on->get_status() );
		$this->assertSame( $parent, $on->get_data()['inherited_from']['id'] );
		$this->assertSame( array( $this->editor1 ), $on->get_data()['members']['users'] );
		$this->assertSame( array( 'security' ), $this->topics( $on->get_data() ) );
	}

	/**
	 * Switching off and setting own members in one request keeps the request's members and
	 * the parent's labels.
	 *
	 * @covers TC-PLAN-024e
	 */
	public function test_switching_off_with_own_members_in_one_request(): void {
		$parent = $this->parent_campaign();
		$child  = $this->make_campaign(
			array(
				'title'     => 'Launch webinars',
				'parent_id' => $parent,
			)
		);

		$response = $this->call(
			'PATCH',
			'/campaigns/' . $child,
			array(
				'inherit_from_parent' => false,
				'members'             => array(
					'users' => array( $this->editor2 ),
					'roles' => array(),
				),
			)
		);
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( $this->editor2 ), $response->get_data()['members']['users'] );
		$this->assertSame( array( 'pricing' ), $this->topics( $response->get_data() ) );

		// Created with inheritance off: starts from the parent's values too.
		$own  = $this->make_campaign(
			array(
				'title'               => 'Partner webinars',
				'parent_id'           => $parent,
				'inherit_from_parent' => false,
			)
		);
		$data = $this->read( $own );
		$this->assertSame( array( $this->editor1 ), $data['members']['users'] );
		$this->assertSame( array( 'pricing' ), $this->topics( $data ) );
	}

	/**
	 * A move re-applies members and labels from the new parent; an overridden child keeps its
	 * own. Moving to the top level keeps what it had.
	 *
	 * @covers TC-PLAN-022c
	 * @covers TC-PLAN-024d
	 */
	public function test_move_reapplies_inherited_values_unless_overridden(): void {
		$old_parent = $this->parent_campaign();
		$new_parent = $this->make_campaign(
			array(
				'title'   => 'Brand 2026',
				'members' => array(
					'users' => array( $this->editor2 ),
					'roles' => array(),
				),
				'labels'  => array( $this->slug => array( 'security' ) ),
			)
		);
		$inheriting = $this->make_campaign(
			array(
				'title'     => 'Launch webinars',
				'parent_id' => $old_parent,
			)
		);
		$overridden = $this->make_campaign(
			array(
				'title'               => 'Press kit',
				'parent_id'           => $old_parent,
				'inherit_from_parent' => false,
				'members'             => array(
					'users' => array( $this->editor1 ),
					'roles' => array(),
				),
				'labels'              => array( $this->slug => array( 'webinars' ) ),
			)
		);

		foreach ( array( $inheriting, $overridden ) as $id ) {
			$moved = $this->call( 'POST', "/campaigns/$id/move", array( 'parent_id' => $new_parent ) );
			$this->assertSame( 200, $moved->get_status(), (string) wp_json_encode( $moved->get_data() ) );
		}

		$data = $this->read( $inheriting );
		$this->assertSame( $new_parent, $data['inherited_from']['id'] );
		$this->assertSame( array( $this->editor2 ), $data['members']['users'] );
		$this->assertSame( array( 'security' ), $this->topics( $data ) );

		$data = $this->read( $overridden );
		$this->assertNull( $data['inherited_from'] );
		$this->assertSame( array( $this->editor1 ), $data['members']['users'] );
		$this->assertSame( array( 'webinars' ), $this->topics( $data ) );

		// Visibility follows the move.
		wp_set_current_user( $this->editor2 );
		$this->assertSame( 200, $this->call( 'GET', '/campaigns/' . $inheriting )->get_status() );
		wp_set_current_user( $this->editor1 );
		$this->assertSame( 404, $this->call( 'GET', '/campaigns/' . $inheriting )->get_status() );

		// To the top level: it keeps what it had, so it doesn't open up.
		$this->sign_in( 'administrator' );
		$this->assertSame( 200, $this->call( 'POST', "/campaigns/$inheriting/move", array( 'parent_id' => 0 ) )->get_status() );
		$data = $this->read( $inheriting );
		$this->assertNull( $data['inherited_from'] );
		$this->assertSame( array( $this->editor2 ), $data['members']['users'] );
		$this->assertSame( array( 'security' ), $this->topics( $data ) );
	}

	/**
	 * Deleting a top-level parent with "Move sub-campaigns up a level": inheriting children
	 * keep the members they had.
	 *
	 * @covers TC-PLAN-024d
	 */
	public function test_children_moved_up_to_top_level_keep_their_members(): void {
		$parent = $this->parent_campaign();
		$child  = $this->make_campaign(
			array(
				'title'     => 'Launch webinars',
				'parent_id' => $parent,
			)
		);

		$this->assertSame( 200, $this->call( 'DELETE', '/campaigns/' . $parent, array( 'children' => 'move_up' ) )->get_status() );

		$data = $this->read( $child );
		$this->assertNull( $data['parent_id'] );
		$this->assertSame( array( $this->editor1 ), $data['members']['users'] );
		$this->assertSame( array( 'pricing' ), $this->topics( $data ) );

		wp_set_current_user( $this->editor2 );
		$this->assertSame( 404, $this->call( 'GET', '/campaigns/' . $child )->get_status() );
	}

	/**
	 * `eorb_campaign_members` filters the members after inheritance, and `eorb_view_campaign`
	 * reads the filtered list.
	 */
	public function test_members_filter_runs_after_inheritance(): void {
		$parent = $this->parent_campaign();
		$child  = $this->make_campaign(
			array(
				'title'     => 'Launch webinars',
				'parent_id' => $parent,
			)
		);
		$seen   = array();
		$add    = function ( array $members, $campaign ) use ( &$seen, $child ): array {
			$seen[] = $campaign->id;
			if ( $campaign->id === $child ) {
				$members['users'][] = $this->editor2;
			}

			return $members;
		};
		add_filter( 'eorb_campaign_members', $add, 10, 2 );

		$this->container()->get( CampaignRepository::class )->forget();
		wp_set_current_user( $this->editor2 );
		$this->assertSame( 200, $this->call( 'GET', '/campaigns/' . $child )->get_status() );
		$this->assertSame( 404, $this->call( 'GET', '/campaigns/' . $parent )->get_status() );
		$this->assertContains( $child, $seen );

		remove_filter( 'eorb_campaign_members', $add, 10 );
	}
}

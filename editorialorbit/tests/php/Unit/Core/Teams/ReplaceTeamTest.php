<?php
/**
 * Finding and replacing a team in a step's assignee lists.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Teams;

use EditorialOrbit\Core\Teams\TeamRepository;
use EditorialOrbit\Tests\Unit\TestCase;

/**
 * EO-SET-016: a team that is a step assignee is replaced before it is deleted.
 *
 * @covers TC-SET-016f
 */
final class ReplaceTeamTest extends TestCase {

	/**
	 * A step that uses team 3 as assignee, reviewer and escalation, and team 4 as a reviewer.
	 *
	 * @return array{id: int, name: string, workflow_id: int, workflow_name: string, assignees: array<mixed>|null, reviewers: array<mixed>|null, escalate_to: array<mixed>|null}
	 */
	private static function step(): array {
		return array(
			'id'            => 11,
			'name'          => 'Legal review',
			'workflow_id'   => 2,
			'workflow_name' => 'Blog — 3 steps',
			'assignees'     => array(
				array(
					'type'  => 'team',
					'value' => '3',
				),
			),
			'reviewers'     => array(
				array(
					'key'       => 'legal',
					'name'      => 'Legal',
					'assignee'  => array(
						'type'  => 'team',
						'value' => 3,
					),
					'condition' => null,
				),
				array(
					'key'       => 'brand',
					'name'      => 'Brand',
					'assignee'  => array(
						'type'  => 'team',
						'value' => 4,
					),
					'condition' => null,
				),
			),
			'escalate_to'   => array(
				array( 'type' => 'author' ),
				array(
					'type'  => 'team',
					'value' => 3,
				),
			),
		);
	}

	public function test_an_unused_team_leaves_the_step_unchanged(): void {
		$this->assertSame( self::step(), TeamRepository::replace_team( self::step(), 9, null ) );
	}

	public function test_a_used_team_changes_the_step(): void {
		$this->assertNotSame( self::step(), TeamRepository::replace_team( self::step(), 3, null ) );
	}

	public function test_every_reference_moves_to_the_replacement(): void {
		$replacement = array(
			'type'  => 'user',
			'value' => 12,
		);

		$step = TeamRepository::replace_team( self::step(), 3, $replacement );

		$this->assertSame( array( $replacement ), $step['assignees'] );
		$this->assertSame( $replacement, $step['reviewers'][0]['assignee'] );
		$this->assertSame(
			array(
				'type'  => 'team',
				'value' => 4,
			),
			$step['reviewers'][1]['assignee'],
			'other teams stay'
		);
		$this->assertSame( array( array( 'type' => 'author' ), $replacement ), $step['escalate_to'] );
	}

	public function test_null_lists_stay_null(): void {
		$step              = self::step();
		$step['reviewers'] = null;

		$this->assertNull( TeamRepository::replace_team( $step, 3, null )['reviewers'] );
	}
}

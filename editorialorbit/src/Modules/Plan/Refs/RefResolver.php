<?php
/**
 * Turns a `TSK-` or `CPN-` reference into the page that opens it (EO-PLAN-032).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Refs;

use EditorialOrbit\Core\Refs;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Support\Url;

defined( 'ABSPATH' ) || exit;

/**
 * Shared by `GET /refs/{ref}` and the reference search in the admin bar. A reference resolves
 * only when the object exists and the current user may see it: tasks through
 * `eorb_view_task`, campaigns through `eorb_view_campaign`, which reads the module's CampaignLookup
 * (a stand-in finds nothing, so `CPN-` references never resolve with that module off).
 */
final class RefResolver {

	/**
	 * Task storage.
	 *
	 * @var TaskRepository
	 */
	private TaskRepository $tasks;

	/**
	 * Build the resolver.
	 *
	 * @param TaskRepository $tasks Task storage.
	 */
	public function __construct( TaskRepository $tasks ) {
		$this->tasks = $tasks;
	}

	/**
	 * Resolve a reference for the current user.
	 *
	 * @param string $raw What was typed, e.g. `TSK-41` or ` cpn-3 `.
	 * @return array{type: 'task'|'campaign', id: int, url: string}|null Null when it isn't a reference, doesn't exist or is hidden.
	 */
	public function resolve( string $raw ): ?array {
		$ref = Refs::parse( $raw );
		if ( null === $ref || ! current_user_can( 'eorb_view_plan' ) ) {
			return null;
		}

		if ( 'task' === $ref['type'] ) {
			if ( null === $this->tasks->get( $ref['id'] ) || ! current_user_can( 'eorb_view_task', $ref['id'] ) ) {
				return null;
			}

			return array(
				'type' => 'task',
				'id'   => $ref['id'],
				'url'  => Url::task( $ref['id'] ),
			);
		}

		if ( ! current_user_can( 'eorb_view_campaign', $ref['id'] ) ) {
			return null;
		}

		return array(
			'type' => 'campaign',
			'id'   => $ref['id'],
			'url'  => Url::admin( 'eorb-campaigns', array( 'campaign' => $ref['id'] ) ),
		);
	}

	/**
	 * The "not found" sentence: "No task or campaign TSK-999".
	 *
	 * @param string $raw What was typed.
	 */
	public static function not_found_message( string $raw ): string {
		return sprintf(
			/* translators: %s: a reference such as TSK-999. */
			__( 'No task or campaign %s', 'editorialorbit' ),
			strtoupper( trim( $raw ) )
		);
	}
}

<?php
/**
 * Version 4: task custom field values move to post meta (EO-SET-019, R893).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Database\Migrations;

use EditorialOrbit\Core\Database\Migration;
use EditorialOrbit\Core\Fields\FieldValueMover;
use EditorialOrbit\Core\Fields\FieldValueRepository;
use EditorialOrbit\Core\Jobs\JobScheduler;

defined( 'ABSPATH' ) || exit;

/**
 * No table changes. up() only queues the move: the rows of tasks with a linked post are
 * moved in batches on Action Scheduler (FieldValueMover), so a large site never waits on an
 * admin request. Running it again queues nothing new once the move is done.
 */
final class Migration0004FieldValuesToPostMeta implements Migration {

	/**
	 * Schema version 4.
	 */
	public function version(): int {
		return 4;
	}

	/**
	 * Queue the move.
	 */
	public function up(): void {
		FieldValueMover::queue( new FieldValueRepository(), new JobScheduler() );
	}
}

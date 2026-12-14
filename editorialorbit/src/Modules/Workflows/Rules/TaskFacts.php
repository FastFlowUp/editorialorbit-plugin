<?php
/**
 * What a rule can test about a task, read at one moment (EO-WF-037).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Rules;

defined( 'ABSPATH' ) || exit;

/**
 * Plain values, so ConditionEvaluator stays pure. A null list means the source isn't
 * available here (campaigns without Plan Pro, custom fields without Fields, sites before the
 * Sites module, M2): conditions on it can't be checked and apply (fail closed).
 */
final class TaskFacts {

	/**
	 * Build the facts.
	 *
	 * @param string                      $post_type  The task's content type.
	 * @param array<string, list<string>> $labels     Label type slug → label slugs.
	 * @param int[]                       $categories WordPress category IDs of the linked post.
	 * @param int[]|null                  $campaigns  The task's campaigns (primary and linked) and every campaign above them.
	 * @param array<string, mixed>|null   $fields     Custom field key → value.
	 * @param int[]|null                  $sites      Sites in "Where to publish".
	 */
	public function __construct(
		public readonly string $post_type,
		public readonly array $labels = array(),
		public readonly array $categories = array(),
		public readonly ?array $campaigns = null,
		public readonly ?array $fields = null,
		public readonly ?array $sites = null
	) {}
}

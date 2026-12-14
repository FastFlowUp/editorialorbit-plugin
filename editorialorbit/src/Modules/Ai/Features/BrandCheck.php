<?php
/**
 * Brand and tone check (EO-AI-004, EO-AI-010, EO-AI-014).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Ai\Features;

use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Ai\AiRunner;
use EditorialOrbit\Modules\Ai\BrandVoice\BrandVoiceProfile;
use EditorialOrbit\Modules\Ai\Schemas;
use EditorialOrbit\Modules\Governance\BrandRules\BrandRulesService;
use EditorialOrbit\Modules\Governance\Checks\CheckResultsRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Blocked terms (Brand rules) and preferred terms (brand voice) are found locally first, with
 * no AI call, and listed first (TC-AI-004b, 004i, 010c). Then the AI reads the text against
 * the brand voice profile and lists issues with the quote, the rule broken and a rewrite.
 * `mode: local` stops after the local matches (AI test-cases open question 4, R473).
 *
 * With a task, the result is stored as a `brand_voice` check (trigger `manual`, `submit` or
 * `agent`); the checklist rule "Brand check run with no blocking issues" reads the latest one,
 * where a `high` issue is blocking.
 */
final class BrandCheck {

	/**
	 * Build it.
	 *
	 * @param AiRunner                    $runner Runner.
	 * @param BrandVoiceProfile           $voice  Brand voice.
	 * @param BrandRulesService           $rules  Brand rules.
	 * @param CheckResultsRepository|null $checks Check results.
	 */
	public function __construct( private AiRunner $runner, private BrandVoiceProfile $voice, private BrandRulesService $rules, private ?CheckResultsRepository $checks = null ) {
	}

	/**
	 * Check a text.
	 *
	 * @param string   $html    Content (HTML or text) or the selection.
	 * @param string   $mode    `full` or `local`.
	 * @param int|null $post_id Post.
	 * @param int|null $task_id Task.
	 * @param int|null $user_id User (the current one when null).
	 * @return array{issues: list<array{quote: string, rule: string, suggestion: string, source: string, severity: string}>, checked_at: string, local_only: bool}
	 * @throws RestError The runner's errors.
	 */
	public function run( string $html, string $mode = 'full', ?int $post_id = null, ?int $task_id = null, ?int $user_id = null ): array {
		$text   = Prompt::text( $html );
		$issues = array();
		foreach ( $this->rules->local_issues( array( 'body' => $text ) ) as $issue ) {
			unset( $issue['field'] );
			$issues[] = $issue;
		}

		if ( 'local' !== $mode && '' !== trim( $text ) ) {
			$result = $this->runner->run(
				'brand_check',
				Prompt::system(
					'Check the text against the brand voice. List up to 20 issues: quote the exact words from the text (short, enough to find them), name the rule broken, and give a rewrite of the quoted words. Use severity high for anything that must not be published, medium for clear tone problems, low for style nits. Return an empty list when it already sounds right.',
					$this->voice->prompt( 'brand_check' )
				),
				Prompt::document( Prompt::limit( $text, 'brand_check' ) ),
				Schemas::get( 'eorb_brand_issues' ),
				'eorb_brand_issues',
				array(
					'post_id'    => $post_id,
					'task_id'    => $task_id,
					'user_id'    => $user_id ?? get_current_user_id(),
					'max_tokens' => 4096,
				)
			);
			$seen   = array_map( static fn( array $issue ): string => mb_strtolower( $issue['quote'] ), $issues );
			foreach ( (array) ( $result->data['issues'] ?? array() ) as $issue ) {
				$quote = trim( (string) ( $issue['quote'] ?? '' ) );
				if ( '' === $quote || in_array( mb_strtolower( $quote ), $seen, true ) ) {
					continue;
				}
				$issues[] = array(
					'quote'      => $quote,
					'rule'       => (string) ( $issue['rule'] ?? '' ),
					'suggestion' => (string) ( $issue['suggestion'] ?? '' ),
					'source'     => 'ai',
					'severity'   => in_array( $issue['severity'] ?? '', array( 'high', 'medium', 'low' ), true ) ? (string) $issue['severity'] : 'medium',
				);
			}
		}

		return array(
			'issues'     => $issues,
			'checked_at' => gmdate( 'c' ),
			'local_only' => 'local' === $mode,
		);
	}

	/**
	 * Store a result as the task's latest `brand_voice` check.
	 *
	 * @param int                  $task_id Task.
	 * @param array<string, mixed> $result  run() result.
	 * @param string               $trigger `manual`, `submit`, `agent`.
	 * @param int                  $version Content version.
	 * @param string               $hash    Content hash.
	 * @param int                  $user_id Who.
	 */
	public function store( int $task_id, array $result, string $trigger, int $version, string $hash, int $user_id ): void {
		$issues = (array) ( $result['issues'] ?? array() );
		$this->checks?->record( $task_id, 'brand_voice', $trigger, array() === $issues ? 'ok' : 'issues', count( $issues ), array( 'issues' => $issues ), $version, $hash, $user_id );
	}
}

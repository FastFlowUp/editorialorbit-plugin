<?php
/**
 * Brand rules: blocked terms checked in a task's text, without AI (EO-SET-015, R45b).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\BrandRules;

use EditorialOrbit\Core\Settings\SettingsRepository;
use EditorialOrbit\Modules\Governance\Checks\CheckResultsRepository;
use EditorialOrbit\Modules\Governance\Disclosures\DocText;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Workflows\Editor\ContentRepository;

defined( 'ABSPATH' ) || exit;

/**
 * The text checked is the task's title, body, excerpt and search title and description
 * (EO-SET-015 AC2). `check()` reads the saved content, or the editor's unsaved state when the
 * Write tab sends it. Submit and approve store a `blocked_terms` row in `eorb_check_results`
 * so the approval record keeps what was found.
 *
 * @phpstan-import-type TermMatch from TermMatcher
 */
class BrandRulesService {

	/**
	 * Build it.
	 *
	 * @param BrandTermsRepository        $terms    Terms.
	 * @param ContentRepository|null      $contents Editor content.
	 * @param SettingsRepository|null     $settings Settings.
	 * @param CheckResultsRepository|null $checks   Check results.
	 */
	public function __construct(
		private BrandTermsRepository $terms,
		private ?ContentRepository $contents = null,
		private ?SettingsRepository $settings = null,
		private ?CheckResultsRepository $checks = null
	) {
	}

	/**
	 * The terms repository.
	 */
	public function terms(): BrandTermsRepository {
		return $this->terms;
	}

	/**
	 * Whether a trigger checks blocked terms (`submit` or `approve`).
	 *
	 * @param string $trigger Trigger.
	 */
	public function checks_on( string $trigger ): bool {
		$rules = null !== $this->settings ? $this->settings->get( 'general', 'brand_rules' ) : null;
		$key   = 'approve' === $trigger ? 'check_on_approve' : 'check_on_submit';

		return ! is_array( $rules ) || false !== ( $rules[ $key ] ?? true );
	}

	/**
	 * The fields of a task: field key => plain text.
	 *
	 * @param Task                      $task     Task.
	 * @param array<string, mixed>|null $override Unsaved editor state `{doc?, title?, excerpt?, seo?: {title?, description?}}`.
	 * @return array<string, string>
	 */
	public function fields( Task $task, ?array $override = null ): array {
		$content = null !== $this->contents ? $this->contents->find_by_task( $task->id ) : null;
		$doc     = is_array( $override['doc'] ?? null ) ? $override['doc'] : ( null !== $content ? $content->doc : array() );
		$seo     = null !== $content ? $content->seo : array();
		if ( is_array( $override['seo'] ?? null ) ) {
			$seo = array_merge( $seo, $override['seo'] );
		}
		$excerpt = is_string( $override['excerpt'] ?? null ) ? $override['excerpt'] : ( null !== $content ? $content->excerpt() : '' );

		return array(
			'title'           => is_string( $override['title'] ?? null ) ? $override['title'] : $task->title,
			'body'            => DocText::of( $doc ),
			'excerpt'         => $excerpt,
			'seo_title'       => is_string( $seo['title'] ?? null ) ? $seo['title'] : '',
			'seo_description' => is_string( $seo['description'] ?? null ) ? $seo['description'] : '',
		);
	}

	/**
	 * Blocked-term matches in a task.
	 *
	 * @param Task                      $task     Task.
	 * @param array<string, mixed>|null $override Unsaved editor state.
	 * @return list<TermMatch>
	 */
	public function check( Task $task, ?array $override = null ): array {
		$terms = $this->terms->all( BrandTermsRepository::BLOCKED );
		if ( array() === $terms ) {
			return array();
		}

		return TermMatcher::find( $this->fields( $task, $override ), $terms, 'blocked_term' );
	}

	/**
	 * Blocked and preferred-term issues in a text, blocked first (EO-AI-004, EO-AI-010).
	 *
	 * @param array<string, string> $fields Field key => text.
	 * @return list<array{quote: string, rule: string, suggestion: string, source: string, severity: string, field: string}>
	 */
	public function local_issues( array $fields ): array {
		$issues = array();
		foreach ( TermMatcher::find( $fields, $this->terms->all( BrandTermsRepository::BLOCKED ), 'blocked_term' ) as $match ) {
			$issues[] = array(
				'quote'      => $match['quote'],
				/* translators: %s: the blocked word. */
				'rule'       => '' !== $match['reason'] ? $match['reason'] : sprintf( __( '"%s" is on the Brand rules list.', 'editorialorbit' ), $match['term'] ),
				'suggestion' => $match['replacement'],
				'source'     => 'blocked_term',
				'severity'   => 'high',
				'field'      => $match['field'],
			);
		}
		foreach ( TermMatcher::find( $fields, $this->terms->all( BrandTermsRepository::PREFERRED ), 'preferred_term' ) as $match ) {
			if ( '' === $match['replacement'] || BrandTermsRepository::normalize( $match['replacement'] ) === BrandTermsRepository::normalize( $match['quote'] ) ) {
				continue;
			}
			$issues[] = array(
				'quote'      => $match['quote'],
				/* translators: %s: the preferred word. */
				'rule'       => sprintf( __( 'Use %s', 'editorialorbit' ), $match['replacement'] ),
				'suggestion' => $match['replacement'],
				'source'     => 'preferred_term',
				'severity'   => 'low',
				'field'      => $match['field'],
			);
		}

		return $issues;
	}

	/**
	 * Check a task at submit or approve and store the result. Returns the warning lines.
	 *
	 * @param Task   $task    Task.
	 * @param string $trigger `submit` or `approve`.
	 * @param int    $user_id Who.
	 * @return list<array{term: string, reason: string, replacement: string, count: int, fields: list<string>, quote: string}>
	 */
	public function check_at( Task $task, string $trigger, int $user_id ): array {
		$lines = TermMatcher::summarise( $this->check( $task ) );
		if ( null !== $this->checks ) {
			$content = null !== $this->contents ? $this->contents->find_by_task( $task->id ) : null;
			$this->checks->record(
				$task->id,
				'blocked_terms',
				$trigger,
				array() === $lines ? 'ok' : 'issues',
				count( $lines ),
				array( 'matches' => $lines ),
				null !== $content ? $content->version : 0,
				null !== $content ? $content->content_hash : '',
				$user_id
			);
		}

		return $lines;
	}
}

<?php
/**
 * Builds the approval record of a task (EO-WF-038).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance\ApprovalRecord;

use EditorialOrbit\Core\Refs;
use EditorialOrbit\Modules\Plan\Tasks\Task;

defined( 'ABSPATH' ) || exit;

/**
 * Pure apart from the reads: the same data and the same export time give the same record, so
 * a file can be reproduced byte for byte (TC-WF-038g). Each decision carries the content
 * version and its fingerprint (SHA-256 of the stored doc) as they were at that moment: the
 * newest version saved at or before the decision.
 *
 * @phpstan-import-type ActivityRow from ApprovalRecordRepository
 * @phpstan-import-type VersionRow from ApprovalRecordRepository
 * @phpstan-type Decision array{step: string, reviewer: string, decision: string, action: string, person: string, role: string, at_utc: string, at_site: string, version: int|null, sha256: string, reason: string}
 * @phpstan-type Record array{task: array{id: int, ref: string, title: string, site: string, site_url: string}, decisions: list<Decision>, published: array{at_utc: string, at_site: string, where: list<string>}, checks: list<array<string, mixed>>, ai_use: list<array<string, mixed>>, comments: list<array<string, string>>, changes: list<array<string, mixed>>, include: list<string>, exported_at_utc: string, exported_at_site: string, exported_by: string}
 */
final class ApprovalRecordBuilder {

	public const INCLUDES = array( 'comments', 'checks', 'ai_use', 'changes' );

	/**
	 * Build it.
	 *
	 * @param ApprovalRecordRepository $repository Reads.
	 */
	public function __construct( private ApprovalRecordRepository $repository ) {}

	/**
	 * Decision words by activity action.
	 *
	 * @return array<string, string>
	 */
	public static function decision_labels(): array {
		return array(
			'step.approved'                 => __( 'Approved', 'editorialorbit' ),
			'step.self_approved'            => __( 'Approved (own task)', 'editorialorbit' ),
			'step.review_approved'          => __( 'Approved', 'editorialorbit' ),
			'step.changes_requested'        => __( 'Asked for changes', 'editorialorbit' ),
			'step.review_changes_requested' => __( 'Asked for changes', 'editorialorbit' ),
			'step.review_not_needed'        => __( 'Not needed', 'editorialorbit' ),
			'step.completed'                => __( 'Completed', 'editorialorbit' ),
			'step.approval_undone'          => __( 'Approval undone', 'editorialorbit' ),
			'step.skipped'                  => __( 'Skipped', 'editorialorbit' ),
			'step.skipped_by_rule'          => __( 'Skipped by a rule', 'editorialorbit' ),
			'step.sent_back'                => __( 'Sent back', 'editorialorbit' ),
			'gate.overridden'               => __( 'Emergency override', 'editorialorbit' ),
		);
	}

	/**
	 * The record of one task.
	 *
	 * @param Task  $task        Task.
	 * @param array $parts     Parts beyond the decisions.
	 * @phpstan-param list<string> $parts
	 * @param int   $exporter_id Who exports.
	 * @param int   $now         Export time (Unix).
	 * @phpstan-return Record
	 */
	public function build( Task $task, array $parts, int $exporter_id, int $now ): array {
		$parts    = array_values( array_intersect( self::INCLUDES, $parts ) );
		$activity = $this->repository->activity( $task->id );
		$versions = $this->repository->versions( $task->id );
		$labels   = self::decision_labels();

		$decisions = array();
		$where     = array();
		foreach ( $activity as $entry ) {
			if ( 'target.synced' === $entry['action'] ) {
				$site = (string) ( $entry['meta']['site_name'] ?? $entry['meta']['site'] ?? '' );
				if ( '' !== $site && ! in_array( $site, $where, true ) ) {
					$where[] = $site;
				}
				continue;
			}
			if ( ! isset( $labels[ $entry['action'] ] ) ) {
				continue;
			}
			$version     = self::version_at( $versions, $entry['created_at'] );
			$decisions[] = array(
				'step'     => (string) ( $entry['after']['step'] ?? '' ),
				'reviewer' => (string) ( $entry['after']['reviewer'] ?? '' ),
				'decision' => $labels[ $entry['action'] ],
				'action'   => $entry['action'],
				'person'   => self::person( $entry['actor_id'], $entry['actor_label'] ),
				'role'     => self::role( $entry['actor_id'] ),
				'at_utc'   => self::utc( $entry['created_at'] ),
				'at_site'  => self::site_time( $entry['created_at'] ),
				'version'  => null === $version ? null : $version['version'],
				'sha256'   => null === $version ? '' : $version['sha256'],
				'reason'   => 'gate.overridden' === $entry['action'] ? (string) ( $entry['meta']['reason'] ?? '' ) : '',
			);
		}

		$published = array(
			'at_utc'  => null === $task->published_at ? '' : self::utc( $task->published_at ),
			'at_site' => null === $task->published_at ? '' : self::site_time( $task->published_at ),
			'where'   => $where,
		);
		if ( null !== $task->published_at ) {
			array_unshift( $published['where'], self::site_name() );
		}

		$exporter = get_userdata( $exporter_id );
		$stamp    = gmdate( 'Y-m-d H:i:s', $now );

		return array(
			'task'             => array(
				'id'       => $task->id,
				'ref'      => Refs::task( $task->id ),
				'title'    => $task->title,
				'site'     => self::site_name(),
				'site_url' => home_url( '/' ),
			),
			'decisions'        => $decisions,
			'published'        => $published,
			'checks'           => in_array( 'checks', $parts, true ) ? $this->checks( $task ) : array(),
			'ai_use'           => in_array( 'ai_use', $parts, true ) ? $this->ai_use( $task ) : array(),
			'comments'         => in_array( 'comments', $parts, true ) ? $this->comments( $task ) : array(),
			'changes'          => in_array( 'changes', $parts, true ) ? self::changes( $decisions, $versions ) : array(),
			'include'          => $parts,
			'exported_at_utc'  => self::utc( $stamp ),
			'exported_at_site' => self::site_time( $stamp ),
			'exported_by'      => false === $exporter ? '' : (string) $exporter->display_name,
		);
	}

	/**
	 * The newest version saved at or before a time.
	 *
	 * @param array  $versions Versions, oldest first.
	 * @phpstan-param list<VersionRow> $versions
	 * @param string $at       UTC.
	 * @phpstan-return VersionRow|null
	 */
	public static function version_at( array $versions, string $at ): ?array {
		$found = null;
		foreach ( $versions as $version ) {
			if ( $version['created_at'] <= $at ) {
				$found = $version;
			}
		}

		return $found;
	}

	/**
	 * Saves between consecutive approved versions.
	 *
	 * @param array $decisions Decisions.
	 * @phpstan-param list<Decision> $decisions
	 * @param array $versions  Versions.
	 * @phpstan-param list<VersionRow> $versions
	 * @return list<array{from_version: int, to_version: int, saves: int, sha256: string}>
	 */
	public static function changes( array $decisions, array $versions ): array {
		$approved = array();
		foreach ( $decisions as $decision ) {
			if ( in_array( $decision['action'], array( 'step.approved', 'step.self_approved', 'step.review_approved' ), true ) && null !== $decision['version'] && ! in_array( $decision['version'], $approved, true ) ) {
				$approved[] = $decision['version'];
			}
		}
		sort( $approved );

		$out   = array();
		$total = count( $approved );
		for ( $i = 1; $i < $total; $i++ ) {
			$from  = $approved[ $i - 1 ];
			$to    = $approved[ $i ];
			$saves = count( array_filter( $versions, static fn( array $v ): bool => $v['version'] > $from && $v['version'] <= $to ) );
			$hash  = '';
			foreach ( $versions as $version ) {
				if ( $version['version'] === $to ) {
					$hash = $version['sha256'];
				}
			}
			$out[] = array(
				'from_version' => $from,
				'to_version'   => $to,
				'saves'        => $saves,
				'sha256'       => $hash,
			);
		}

		return $out;
	}

	/**
	 * Check results.
	 *
	 * @param Task $task Task.
	 * @return list<array<string, mixed>>
	 */
	private function checks( Task $task ): array {
		$names = array(
			'blocked_terms' => __( 'Brand rules', 'editorialorbit' ),
			'disclosures'   => __( 'Disclosures', 'editorialorbit' ),
			'brand_voice'   => __( 'Brand voice', 'editorialorbit' ),
			'geo'           => __( 'AI search readiness', 'editorialorbit' ),
			'checklist'     => __( 'Approval check', 'editorialorbit' ),
		);
		$out   = array();
		foreach ( $this->repository->checks( $task->id ) as $check ) {
			$out[] = array(
				'check'   => $names[ $check['check_key'] ] ?? $check['check_key'],
				'result'  => 0 === $check['issues'] && in_array( $check['status'], array( 'ok', 'pass', 'passed' ), true )
					? __( 'No issues', 'editorialorbit' )
					: sprintf(
						/* translators: %d: number of issues. */
						_n( '%d issue', '%d issues', max( 1, $check['issues'] ), 'editorialorbit' ),
						max( 1, $check['issues'] )
					),
				'score'   => $check['score'],
				'trigger' => $check['run_trigger'],
				'version' => $check['content_version'],
				'at_utc'  => self::utc( $check['created_at'] ),
				'at_site' => self::site_time( $check['created_at'] ),
			);
		}

		return $out;
	}

	/**
	 * AI use records.
	 *
	 * @param Task $task Task.
	 * @return list<array<string, mixed>>
	 */
	private function ai_use( Task $task ): array {
		$out = array();
		foreach ( $this->repository->provenance( $task->id ) as $row ) {
			$out[] = array(
				'feature'  => $row['feature'],
				'part'     => $row['part'],
				'chars'    => $row['chars'],
				'person'   => self::person( $row['accepted_by'], null ),
				'provider' => $row['provider'],
				'model'    => $row['model'],
				'version'  => $row['content_version'],
				'at_utc'   => self::utc( $row['created_at'] ),
				'at_site'  => self::site_time( $row['created_at'] ),
			);
		}

		return $out;
	}

	/**
	 * Comments as plain text.
	 *
	 * @param Task $task Task.
	 * @return list<array<string, string>>
	 */
	private function comments( Task $task ): array {
		$out = array();
		foreach ( $this->repository->comments( $task->id ) as $row ) {
			$body  = (string) preg_replace( '/@\[user:(\d+)\]/', '@$1', $row['body'] );
			$out[] = array(
				'person'  => self::person( $row['author_id'], $row['author_label'] ),
				'text'    => trim( html_entity_decode( wp_strip_all_tags( $body ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ),
				'at_utc'  => self::utc( $row['created_at'] ),
				'at_site' => self::site_time( $row['created_at'] ),
			);
		}

		return $out;
	}

	/**
	 * A person's display name ("System" for 0).
	 *
	 * @param int         $user_id User.
	 * @param string|null $label   Stored label (agents, deleted users).
	 */
	private static function person( int $user_id, ?string $label ): string {
		if ( $user_id > 0 ) {
			$user = get_userdata( $user_id );
			if ( false !== $user ) {
				return (string) $user->display_name;
			}
		}
		if ( null !== $label && '' !== $label ) {
			return $label;
		}

		return 0 === $user_id ? __( 'System', 'editorialorbit' ) : __( 'Deleted user', 'editorialorbit' );
	}

	/**
	 * A user's role name.
	 *
	 * @param int $user_id User.
	 */
	private static function role( int $user_id ): string {
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;
		if ( false === $user || array() === $user->roles ) {
			return '';
		}
		$names = wp_roles()->role_names;
		$role  = (string) reset( $user->roles );

		return isset( $names[ $role ] ) ? translate_user_role( $names[ $role ] ) : $role;
	}

	/**
	 * The site's name.
	 */
	private static function site_name(): string {
		$name = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );

		return '' === $name ? (string) wp_parse_url( home_url(), PHP_URL_HOST ) : $name;
	}

	/**
	 * `2026-11-06 15:02 UTC`.
	 *
	 * @param string $utc Database UTC time.
	 */
	public static function utc( string $utc ): string {
		$time = strtotime( $utc . ' UTC' );

		return false === $time ? '' : gmdate( 'Y-m-d H:i', $time ) . ' UTC';
	}

	/**
	 * The time in the site's timezone, with its offset.
	 *
	 * @param string $utc Database UTC time.
	 */
	public static function site_time( string $utc ): string {
		$time = strtotime( $utc . ' UTC' );

		return false === $time ? '' : (string) wp_date( 'Y-m-d H:i T', $time );
	}
}

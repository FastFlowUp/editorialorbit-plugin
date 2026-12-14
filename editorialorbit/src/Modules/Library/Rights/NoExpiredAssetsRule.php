<?php
/**
 * Checklist rule "No expired assets" (EO-LIB-005, EO-LIB-010, EO-WF-015).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Library\Rights;

use EditorialOrbit\Modules\Workflows\Checklist\ChecklistOutcome;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistSubject;
use EditorialOrbit\Modules\Workflows\Checklist\Rules\BaseRule;
use EditorialOrbit\Modules\Workflows\Editor\DocSchema;
use EditorialOrbit\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Fails when the featured image, an image in the content or a file attached to the task has a
 * rights expiry date in the past, and lists them. Added by Library through
 * `eorb_checklist_rules`; the gate reason is `checklist:no_expired_assets` (TC-LIB-005f).
 */
final class NoExpiredAssetsRule extends BaseRule {

	/**
	 * Key.
	 */
	public function key(): string {
		return 'no_expired_assets';
	}

	/**
	 * Name.
	 */
	public function name(): string {
		return __( 'No expired files', 'editorialorbit' );
	}

	/**
	 * Only while Library is on.
	 */
	public function available(): bool {
		return Plugin::instance()->container()->has( RightsService::class );
	}

	/**
	 * How to fix it.
	 */
	public function fix(): string {
		return __( 'Replace the expired files, or update their license dates in the Library.', 'editorialorbit' );
	}

	/**
	 * Evaluate.
	 *
	 * @param ChecklistSubject     $subject Subject.
	 * @param array<string, mixed> $args    Arguments.
	 */
	public function evaluate( ChecklistSubject $subject, array $args ): ChecklistOutcome {
		unset( $args );
		$container = Plugin::instance()->container();
		if ( ! $container->has( RightsService::class ) ) {
			return ChecklistOutcome::skipped();
		}

		$expired = $container->get( RightsService::class )->expired_among( self::asset_ids( $subject ) );
		if ( array() === $expired ) {
			return ChecklistOutcome::pass();
		}

		$names = array_map( static fn( int $id ): string => (string) get_the_title( $id ), array_keys( $expired ) );

		return ChecklistOutcome::fail(
			/* translators: %s: file names. */
			sprintf( _n( 'This file’s license has expired: %s', 'These files’ licenses have expired: %s', count( $names ), 'editorialorbit' ), implode( ', ', $names ) )
		);
	}

	/**
	 * Attachments the subject uses: featured image, content images and task files.
	 *
	 * @param ChecklistSubject $subject Subject.
	 * @return list<int>
	 */
	public static function asset_ids( ChecklistSubject $subject ): array {
		$ids = array();
		if ( null !== $subject->featured_image_id ) {
			$ids[] = (int) $subject->featured_image_id;
		}

		if ( null !== $subject->doc ) {
			DocSchema::walk(
				$subject->doc,
				static function ( array $node ) use ( &$ids ): void {
					if ( 'image' === ( $node['type'] ?? '' ) && isset( $node['attrs']['id'] ) && is_numeric( $node['attrs']['id'] ) ) {
						$ids[] = (int) $node['attrs']['id'];
					}
				}
			);
		}

		if ( null !== $subject->html && preg_match_all( '/\bwp-image-(\d+)\b/', $subject->html, $m ) ) {
			foreach ( $m[1] as $id ) {
				$ids[] = (int) $id;
			}
		}

		foreach ( $subject->images() as $image ) {
			$id = '' === $image['src'] ? 0 : attachment_url_to_postid( $image['src'] );
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}

		$repository = 'EditorialOrbit\\Modules\\Plan\\Attachments\\AttachmentRepository';
		$container  = Plugin::instance()->container();
		if ( null !== $subject->task && $container->has( $repository ) ) {
			foreach ( $container->get( $repository )->for_object( 'task', (int) $subject->task->id ) as $row ) {
				$ids[] = (int) $row['attachment_id'];
			}
		}

		return array_values( array_unique( array_filter( $ids ) ) );
	}
}

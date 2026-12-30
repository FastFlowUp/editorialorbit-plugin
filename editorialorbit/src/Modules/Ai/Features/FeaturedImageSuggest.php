<?php
/**
 * AI-suggested featured image (EO-WF-041, R66).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Ai\Features;

use EditorialOrbit\Modules\Ai\AiRunner;
use EditorialOrbit\Modules\Ai\Schemas;
use EditorialOrbit\Modules\Plan\Tasks\Task;

defined( 'ABSPATH' ) || exit;

/**
 * Up to 40 candidate images chosen on the server from Library metadata (title, alt text,
 * caption, labels and words shared with the task); images with expired rights, archived images
 * and images the person can't read are left out (filter `eorb_featured_image_candidates`). The
 * model ranks up to 6 with a reason. Thumbnails (512 pixels, each labelled "Candidate {id}:") go
 * only when Settings › AI allows it and the model reads images (`sent_thumbnails: true`);
 * otherwise only titles and alt text go. With no candidate, no
 * call is made. Nothing is set until the person picks one (`PUT /tasks/{id}/featured-image`).
 */
final class FeaturedImageSuggest {

	public const MAX_CANDIDATES = 40;

	/**
	 * Longest side of a thumbnail sent to the provider, in pixels (EO-WF-041).
	 */
	public const THUMB_SIZE = 512;

	/**
	 * Largest thumbnail file sent, in bytes; a bigger one is left out.
	 */
	public const THUMB_MAX_BYTES = 262144;

	/**
	 * Build it.
	 *
	 * @param AiRunner $runner Runner.
	 */
	public function __construct( private AiRunner $runner ) {
	}

	/**
	 * Suggestions for a task.
	 *
	 * @param Task   $task Task.
	 * @param string $text The draft's text.
	 * @return array{suggestions: list<array{attachment_id: int, title: string, thumb_url: string, alt: string, reason: string}>, candidates: int, sent_thumbnails: bool, usage: array<string, mixed>|null}
	 */
	public function run( Task $task, string $text ): array {
		$candidates = $this->candidates( $task, $text );
		if ( array() === $candidates ) {
			return array(
				'suggestions'     => array(),
				'candidates'      => 0,
				'sent_thumbnails' => false,
				'usage'           => null,
			);
		}

		$list = array();
		foreach ( $candidates as $id => $row ) {
			$list[] = $id . ': ' . Prompt::line( $row['title'], 200 ) . ( '' !== $row['alt'] ? ' — ' . Prompt::line( $row['alt'], 250 ) : '' ) . ( '' !== $row['caption'] ? ' (' . Prompt::line( $row['caption'], 250 ) . ')' : '' );
		}

		// 512-pixel thumbnails only when Settings › AI allows it and the model reads images.
		$images = array();
		if ( $this->runner->settings()->send_image_thumbnails() && $this->runner->supports_images( 'seo' ) ) {
			foreach ( array_keys( $candidates ) as $id ) {
				$thumb = self::thumbnail( (int) $id );
				if ( null !== $thumb ) {
					$images[] = array( 'label' => 'Candidate ' . $id . ':' ) + $thumb;
				}
			}
		}
		$result = $this->runner->run(
			'featured_image',
			Prompt::system( 'Pick the best featured images for this post from the candidates listed (by id). Rank up to 6, best first, each with one short reason a person can check.' ),
			'Post title: ' . Prompt::line( $task->title ) . "\n\n" . Prompt::document( Prompt::limit( $text, 'featured_image' ) ) . "\n\nCandidates (id: title — alt text):\n" . implode( "\n", $list ),
			Schemas::get( 'eorb_featured_image' ),
			'eorb_featured_image',
			array(
				'task_id'       => $task->id,
				'post_id'       => $task->post_id,
				'max_tokens'    => 1024,
				'model_feature' => 'seo',
				'images'        => $images,
			)
		);

		$out = array();
		foreach ( (array) ( $result->data['suggestions'] ?? array() ) as $pick ) {
			$id = (int) ( $pick['attachment_id'] ?? 0 );
			if ( ! isset( $candidates[ $id ] ) ) {
				continue;
			}
			$out[ $id ] = array(
				'attachment_id' => $id,
				'title'         => $candidates[ $id ]['title'],
				'thumb_url'     => (string) wp_get_attachment_image_url( $id, 'medium' ),
				'alt'           => $candidates[ $id ]['alt'],
				'reason'        => (string) ( $pick['reason'] ?? '' ),
			);
		}

		return array(
			'suggestions'     => array_slice( array_values( $out ), 0, 6 ),
			'candidates'      => count( $candidates ),
			'sent_thumbnails' => array() !== $images,
			'usage'           => array(
				'input_tokens'  => $result->usage->input_tokens,
				'output_tokens' => $result->usage->output_tokens,
				'cost_usd'      => $result->usage->cost_usd,
			),
		);
	}

	/**
	 * A thumbnail of at most 512 × 512 pixels as `{media_type, base64}` (JPEG, or PNG for images
	 * with transparency kept as PNG), made in memory from the smallest stored size that is big
	 * enough; null when the file can't be read or edited, or the result is over 256 KB.
	 *
	 * @param int $attachment_id Attachment.
	 * @return array{media_type: string, base64: string}|null
	 */
	public static function thumbnail( int $attachment_id ): ?array {
		if ( ! wp_attachment_is_image( $attachment_id ) ) {
			return null;
		}
		$path = (string) get_attached_file( $attachment_id );
		$meta = wp_get_attachment_metadata( $attachment_id );
		$best = null;
		if ( is_array( $meta ) && is_array( $meta['sizes'] ?? null ) && '' !== $path ) { // @phpstan-ignore nullCoalesce.offset
			foreach ( $meta['sizes'] as $size ) {
				$long = max( (int) ( $size['width'] ?? 0 ), (int) ( $size['height'] ?? 0 ) );
				if ( $long >= self::THUMB_SIZE && ( null === $best || $long < $best[0] ) && is_string( $size['file'] ?? null ) ) {
					$best = array( $long, dirname( $path ) . '/' . $size['file'] );
				}
			}
		}
		$source = null !== $best && is_readable( $best[1] ) ? $best[1] : $path;
		if ( '' === $source || ! is_readable( $source ) ) {
			return null;
		}

		$editor = wp_get_image_editor( $source );
		if ( is_wp_error( $editor ) ) {
			return null;
		}
		$size = $editor->get_size();
		if ( max( (int) $size['width'], (int) $size['height'] ) > self::THUMB_SIZE ) {
			$resized = $editor->resize( self::THUMB_SIZE, self::THUMB_SIZE, false );
			if ( is_wp_error( $resized ) ) {
				return null;
			}
		}
		$type = 'image/png' === wp_check_filetype( $source )['type'] ? 'image/png' : 'image/jpeg';
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$temp = wp_tempnam( 'eorb-thumb' );
		$file = $temp . ( 'image/png' === $type ? '.png' : '.jpg' );
		$done = $editor->save( $file, $type );
		wp_delete_file( $temp );
		if ( is_wp_error( $done ) || ! is_readable( $done['path'] ) ) {
			return null;
		}
		$bytes = (string) file_get_contents( $done['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a temporary local file.
		wp_delete_file( $done['path'] );
		if ( '' === $bytes || strlen( $bytes ) > self::THUMB_MAX_BYTES ) {
			return null;
		}

		return array(
			'media_type' => $type,
			'base64'     => base64_encode( $bytes ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the image for the provider.
		);
	}

	/**
	 * The candidates: attachment ID => `{title, alt, caption}`.
	 *
	 * @param Task   $task Task.
	 * @param string $text Draft text.
	 * @return array<int, array{title: string, alt: string, caption: string}>
	 */
	public function candidates( Task $task, string $text ): array {
		$split  = preg_split( '/[^\p{L}\p{N}]+/u', mb_strtolower( $task->title . ' ' . mb_substr( $text, 0, 2000 ) ) );
		$words  = array_slice( array_unique( array_filter( is_array( $split ) ? $split : array(), static fn( string $w ): bool => mb_strlen( $w ) > 3 ) ), 0, 12 );
		$ids    = array();
		$search = static function ( string $term ) use ( &$ids ): void {
			$query = new \WP_Query(
				array(
					'post_type'      => 'attachment',
					'post_status'    => 'inherit',
					'post_mime_type' => 'image',
					's'              => $term,
					'posts_per_page' => 20,
					'fields'         => 'ids',
					'no_found_rows'  => true,
				)
			);
			foreach ( $query->posts as $id ) {
				$ids[ (int) ( is_object( $id ) ? $id->ID : $id ) ] = true;
			}
		};
		foreach ( $words as $word ) {
			$search( $word );
			if ( count( $ids ) >= self::MAX_CANDIDATES * 2 ) {
				break;
			}
		}

		$excluded = ( new ImageStateRepository() )->unusable( array_keys( $ids ) );
		$out      = array();
		foreach ( array_keys( $ids ) as $id ) {
			if ( isset( $excluded[ $id ] ) || ! current_user_can( 'read_post', $id ) || ! wp_attachment_is_image( $id ) ) {
				continue;
			}
			$post       = get_post( $id );
			$out[ $id ] = array(
				'title'   => wp_strip_all_tags( get_the_title( $id ) ),
				'alt'     => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
				'caption' => null !== $post ? wp_strip_all_tags( $post->post_excerpt ) : '',
			);
			if ( count( $out ) >= self::MAX_CANDIDATES ) {
				break;
			}
		}

		/**
		 * Filters the featured-image candidates sent for ranking (EO-WF-041).
		 *
		 * @param array<int, array{title: string, alt: string, caption: string}> $candidates ID => metadata.
		 * @param Task                                                           $task       Task.
		 */
		$filtered = apply_filters( 'eorb_featured_image_candidates', $out, $task );

		return is_array( $filtered ) ? array_slice( $filtered, 0, self::MAX_CANDIDATES, true ) : $out; // @phpstan-ignore-line -- a filter may return anything.
	}
}

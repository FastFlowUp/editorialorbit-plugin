<?php
/**
 * Alt text suggestions, single and bulk (EO-AI-005).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Ai\Features;

use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Ai\AiRunner;
use EditorialOrbit\Modules\Ai\Schemas;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON.

/**
 * The image goes as base64 (a downsized copy up to 1,024 pixels when one exists, else the
 * original up to 5 MB) with the post title. The suggestion is at most 125 characters. Nothing
 * is saved: the person edits and saves it (single), or reviews pending suggestions kept in the
 * attachment meta `_eorb_ai_alt_pending` (bulk, SCR-AI-02).
 */
final class AltText {

	public const MAX          = 125;
	public const PENDING_META = '_eorb_ai_alt_pending';
	public const MAX_BYTES    = 5242880;

	/**
	 * Build it.
	 *
	 * @param AiRunner $runner Runner.
	 */
	public function __construct( private AiRunner $runner ) {
	}

	/**
	 * The provider and model alt text uses now, for the provenance record of an accepted
	 * suggestion (EO-AI-015).
	 *
	 * @return array{provider: string, model: string}
	 */
	public function source(): array {
		$provider = $this->runner->settings()->provider();

		return array(
			'provider' => $provider,
			'model'    => $this->runner->settings()->model( 'alt_text', $provider ),
		);
	}

	/**
	 * Whether the chosen model reads images.
	 */
	public function available(): bool {
		return $this->runner->supports_images( 'alt_text' );
	}

	/**
	 * A suggestion for one image.
	 *
	 * @param int      $attachment_id Attachment.
	 * @param string   $post_title    Title of the post it's in.
	 * @param int|null $user_id       User.
	 * @return string
	 * @throws RestError `400 eorb_model_no_images`, `404`, and the runner's errors.
	 */
	public function suggest( int $attachment_id, string $post_title = '', ?int $user_id = null ): string {
		if ( ! $this->available() ) {
			throw new RestError( 'eorb_model_no_images', __( 'Your selected model can\'t read images.', 'editorialorbit' ), 400 );
		}
		$image = self::image( $attachment_id );
		if ( null === $image ) {
			throw new RestError( 'eorb_not_found', __( 'This image can\'t be read.', 'editorialorbit' ), 404 );
		}

		$result = $this->runner->run(
			'alt_text',
			Prompt::system( 'Write alt text for the image: what a person who can\'t see it needs to know, in at most 125 characters, without "image of" or "picture of".' ),
			( '' !== trim( $post_title ) ? 'The image is in a post titled: ' . Prompt::line( $post_title ) . "\n" : '' ) . 'File name: ' . Prompt::line( basename( (string) get_attached_file( $attachment_id ) ), 200 ),
			Schemas::get( 'eorb_alt_text' ),
			'eorb_alt_text',
			array(
				'user_id'    => $user_id ?? get_current_user_id(),
				'image'      => $image,
				'max_tokens' => 512,
			)
		);

		return Schemas::trim_to( (string) ( $result->data['alt_text'] ?? '' ), self::MAX );
	}

	/**
	 * The image as `{media_type, base64}`, or null.
	 *
	 * @param int $attachment_id Attachment.
	 * @return array{media_type: string, base64: string}|null
	 */
	public static function image( int $attachment_id ): ?array {
		if ( ! wp_attachment_is_image( $attachment_id ) ) {
			return null;
		}
		$path = (string) get_attached_file( $attachment_id );
		$meta = wp_get_attachment_metadata( $attachment_id );
		if ( is_array( $meta ) && is_array( $meta['sizes']['large'] ?? null ) && '' !== $path ) {
			$large = dirname( $path ) . '/' . $meta['sizes']['large']['file'];
			if ( is_readable( $large ) ) {
				$path = $large;
			}
		}
		if ( '' === $path || ! is_readable( $path ) || (int) filesize( $path ) > self::MAX_BYTES ) {
			return null;
		}
		$type = wp_check_filetype( $path )['type'];
		if ( ! in_array( $type, array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ), true ) ) {
			return null;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local upload.
		$bytes = file_get_contents( $path );

		return false === $bytes ? null : array(
			'media_type' => $type,
			'base64'     => base64_encode( $bytes ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the image for the provider.
		);
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

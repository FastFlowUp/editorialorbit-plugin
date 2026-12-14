<?php
/**
 * Post meta `_eorb_img`: one image's optimisation state and savings (images.md §7).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Images;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes `_eorb_img` (stored as JSON, data-model.md).
 *
 * @phpstan-type ImgError array{step: string, code: string, message: string}
 * @phpstan-type State array{v: int, state: string, settings_hash: string, preset: string, original: array{file: string, bytes: int}|null, before_bytes: int, after_bytes: int, saved_bytes: int, formats: list<string>, resized: bool, stripped: bool, kept_source: list<string>, errors: list<ImgError>, optimised_at: string, optimised_by: string}
 */
final class ImageState {

	public const META = '_eorb_img';

	public const OPTIMISED = 'optimised';
	public const RESTORED  = 'restored';
	public const SKIPPED   = 'skipped';
	public const FAILED    = 'failed';

	/**
	 * A blank state.
	 *
	 * @return State
	 */
	public static function blank(): array {
		return array(
			'v'             => 1,
			'state'         => self::OPTIMISED,
			'settings_hash' => '',
			'preset'        => 'balanced',
			'original'      => null,
			'before_bytes'  => 0,
			'after_bytes'   => 0,
			'saved_bytes'   => 0,
			'formats'       => array(),
			'resized'       => false,
			'stripped'      => false,
			'kept_source'   => array(),
			'errors'        => array(),
			'optimised_at'  => '',
			'optimised_by'  => 'upload',
		);
	}

	/**
	 * The state of an attachment, or null when it was never handled.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return State|null
	 */
	public static function get( int $attachment_id ): ?array {
		$raw = get_post_meta( $attachment_id, self::META, true );
		if ( is_string( $raw ) && '' !== $raw ) {
			$raw = json_decode( $raw, true );
		}
		if ( ! is_array( $raw ) || ! isset( $raw['state'] ) ) {
			return null;
		}

		$state = array_merge( self::blank(), $raw );

		$state['v']             = (int) $state['v'];
		$state['state']         = (string) $state['state'];
		$state['settings_hash'] = (string) $state['settings_hash'];
		$state['preset']        = (string) $state['preset'];
		$state['before_bytes']  = (int) $state['before_bytes'];
		$state['after_bytes']   = (int) $state['after_bytes'];
		$state['saved_bytes']   = (int) $state['saved_bytes'];
		$state['resized']       = (bool) $state['resized'];
		$state['stripped']      = (bool) $state['stripped'];
		$state['formats']       = array_values( array_map( 'strval', (array) $state['formats'] ) );
		$state['kept_source']   = array_values( array_map( 'strval', (array) $state['kept_source'] ) );
		$state['optimised_at']  = (string) $state['optimised_at'];
		$state['optimised_by']  = (string) $state['optimised_by'];
		$state['original']      = is_array( $state['original'] ) && isset( $state['original']['file'] )
			? array(
				'file'  => (string) $state['original']['file'],
				'bytes' => (int) ( $state['original']['bytes'] ?? 0 ),
			)
			: null;

		$errors = array();
		foreach ( (array) $state['errors'] as $error ) {
			if ( is_array( $error ) ) {
				$errors[] = array(
					'step'    => (string) ( $error['step'] ?? '' ),
					'code'    => (string) ( $error['code'] ?? '' ),
					'message' => (string) ( $error['message'] ?? '' ),
				);
			}
		}
		$state['errors'] = $errors;

		/**
		 * Normalised state.
		 *
		 * @var State $state
		 */
		return $state;
	}

	/**
	 * Save an attachment's state.
	 *
	 * @param int   $attachment_id Attachment ID.
	 * @param array $state         State.
	 * @phpstan-param State $state
	 */
	public static function save( int $attachment_id, array $state ): void {
		update_post_meta( $attachment_id, self::META, wp_slash( (string) wp_json_encode( $state ) ) );
	}

	/**
	 * Add one error to an attachment's state (a step that failed; the upload itself succeeded).
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $step          Step: `webp`, `avif`, `resize`, `strip` or `heic`.
	 * @param string $code          Machine code.
	 * @param string $message       Plain message.
	 */
	public static function add_error( int $attachment_id, string $step, string $code, string $message ): void {
		$state = self::get( $attachment_id ) ?? self::blank();

		$state['errors'][] = array(
			'step'    => $step,
			'code'    => $code,
			'message' => $message,
		);
		self::save( $attachment_id, $state );
	}
}

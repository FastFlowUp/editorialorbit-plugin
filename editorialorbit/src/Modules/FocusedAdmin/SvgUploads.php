<?php
/**
 * SVG logos and favicons through the Media Library (EO-ADM-006, EO-ADM-007).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\FocusedAdmin;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress refuses SVG uploads. While Focused admin's module is on, people who manage
 * settings may upload SVG files, and every SVG is rewritten by SvgSanitizer before WordPress
 * stores it (a file that can't be made safe is refused), so the served file never carries a
 * script or event handler (TC-ADM-006e).
 */
final class SvgUploads {

	/**
	 * Hook uploads.
	 */
	public function register(): void {
		add_filter( 'upload_mimes', array( $this, 'mimes' ), 20, 2 );
		add_filter( 'wp_handle_upload_prefilter', array( $this, 'prefilter' ) );
		add_filter( 'wp_handle_sideload_prefilter', array( $this, 'prefilter' ) );
		add_filter( 'wp_check_filetype_and_ext', array( $this, 'filetype' ), 20, 4 );
	}

	/**
	 * `upload_mimes`: SVG for people who manage settings.
	 *
	 * @param mixed $mimes Allowed types.
	 * @param mixed $user  User (ID or object) or null for the current one.
	 * @return mixed
	 */
	public function mimes( $mimes, $user = null ) {
		if ( ! is_array( $mimes ) ) {
			return $mimes;
		}

		$user_id = $user instanceof \WP_User ? $user->ID : ( is_numeric( $user ) ? (int) $user : get_current_user_id() );
		if ( $user_id > 0 && user_can( $user_id, 'eorb_manage_settings' ) ) {
			$mimes['svg'] = 'image/svg+xml';
		}

		return $mimes;
	}

	/**
	 * `wp_handle_upload_prefilter`: clean an SVG in place, or refuse it.
	 *
	 * @param mixed $file The `$_FILES` entry.
	 * @return mixed
	 */
	public function prefilter( $file ) {
		if ( ! is_array( $file ) || ! is_string( $file['name'] ?? null ) || ! is_string( $file['tmp_name'] ?? null ) ) {
			return $file;
		}
		if ( 'svg' !== strtolower( pathinfo( $file['name'], PATHINFO_EXTENSION ) ) ) {
			return $file;
		}

		$source = is_readable( $file['tmp_name'] ) ? (string) file_get_contents( $file['tmp_name'] ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local upload.
		$clean  = SvgSanitizer::sanitize( $source );
		if ( null === $clean || false === file_put_contents( $file['tmp_name'], $clean ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- rewriting the upload in place.
			$file['error'] = __( 'This SVG file can\'t be used. Save it again as a plain SVG, or use a PNG.', 'editorialorbit' );
			return $file;
		}

		$file['size'] = strlen( $clean );

		return $file;
	}

	/**
	 * `wp_check_filetype_and_ext`: a cleaned `.svg` is `image/svg+xml` whatever the server's file
	 * type guess says (it often answers `text/plain` or `text/xml`).
	 *
	 * @param mixed $data     `{ext, type, proper_filename}`.
	 * @param mixed $file     Path.
	 * @param mixed $filename File name.
	 * @param mixed $mimes    Allowed types.
	 * @return mixed
	 */
	public function filetype( $data, $file = '', $filename = '', $mimes = null ) {
		if ( ! is_array( $data ) || ! is_string( $filename ) || 'svg' !== strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) ) ) {
			return $data;
		}

		$allowed = is_array( $mimes ) ? $mimes : get_allowed_mime_types();
		if ( ! in_array( 'image/svg+xml', $allowed, true ) || ! is_string( $file ) || ! is_readable( $file ) ) {
			return $data;
		}

		$source = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local upload.
		if ( null === SvgSanitizer::sanitize( $source ) || SvgSanitizer::sanitize( $source ) !== $source ) {
			return $data; // Not cleaned yet: let WordPress decide.
		}

		$data['ext']  = 'svg';
		$data['type'] = 'image/svg+xml';

		return $data;
	}
}

<?php
/**
 * Rights and expiry of assets (EO-LIB-005, EO-LIB-010).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Library\Rights;

use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Library\Assets\AssetMetaRepository;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON.

/**
 * Validates and stores rights, and works out expiry badges in the site timezone. An expired
 * asset never changes what the front end serves (LIB rule 6).
 */
class RightsService {

	/**
	 * Days before expiry that count as "expires soon" on tasks and in the daily check.
	 */
	public const WARNING_DAYS = 14;

	/**
	 * Build it.
	 *
	 * @param AssetMetaRepository $assets Asset meta.
	 */
	public function __construct( private AssetMetaRepository $assets ) {}

	/**
	 * Save rights fields. Changing the expiry date lets the asset be notified again.
	 *
	 * @param int                  $attachment_id Attachment.
	 * @param array<string, mixed> $input         `rights_type`, `credit`, `source_url`, `license_notes`, `expires_on`.
	 * @throws RestError `400 rest_invalid_param` with every bad field.
	 */
	public function update( int $attachment_id, array $input ): void {
		$errors = array();
		$fields = array();

		if ( array_key_exists( 'rights_type', $input ) ) {
			$value = $input['rights_type'];
			if ( null === $value || '' === $value ) {
				$fields['rights_type'] = null;
			} elseif ( is_string( $value ) && in_array( $value, AssetMetaRepository::RIGHTS, true ) ) {
				$fields['rights_type'] = $value;
			} else {
				$errors['rights_type'] = __( 'Choose Owned, Licensed, Creative Commons, Editorial only or Unknown.', 'editorialorbit' );
			}
		}

		if ( array_key_exists( 'credit', $input ) ) {
			$value = is_string( $input['credit'] ) ? trim( sanitize_text_field( $input['credit'] ) ) : null;
			if ( null === $value || mb_strlen( $value ) > 191 ) {
				$errors['credit'] = __( 'Use up to 191 characters.', 'editorialorbit' );
			} else {
				$fields['credit'] = '' === $value ? null : $value;
			}
		}

		if ( array_key_exists( 'source_url', $input ) ) {
			$value = is_string( $input['source_url'] ) ? trim( $input['source_url'] ) : null;
			if ( '' === $value ) {
				$fields['source_url'] = null;
			} elseif ( null === $value || false === filter_var( $value, FILTER_VALIDATE_URL ) || ! in_array( wp_parse_url( $value, PHP_URL_SCHEME ), array( 'http', 'https' ), true ) ) { // A stored link, never fetched: no DNS look-up as wp_http_validate_url() does.
				$errors['source_url'] = __( 'Enter a web address starting with https://.', 'editorialorbit' );
			} else {
				$fields['source_url'] = esc_url_raw( $value );
			}
		}

		if ( array_key_exists( 'license_notes', $input ) ) {
			$value = is_string( $input['license_notes'] ) ? trim( sanitize_textarea_field( $input['license_notes'] ) ) : null;
			if ( null === $value || mb_strlen( $value ) > 5000 ) {
				$errors['license_notes'] = __( 'Use up to 5,000 characters.', 'editorialorbit' );
			} else {
				$fields['license_notes'] = '' === $value ? null : $value;
			}
		}

		if ( array_key_exists( 'expires_on', $input ) ) {
			$value = $input['expires_on'];
			if ( null === $value || '' === $value ) {
				$fields['expires_on'] = null;
			} elseif ( is_string( $value ) && self::is_date( $value ) ) {
				$fields['expires_on'] = $value;
			} else {
				$errors['expires_on'] = __( 'Enter a date like 2026-11-30.', 'editorialorbit' );
			}
			$fields['expiry_notified_at'] = null;
		}

		if ( array() !== $errors ) {
			throw new RestError( 'rest_invalid_param', __( 'Some rights fields aren\'t valid.', 'editorialorbit' ), 400, array( 'params' => $errors ) );
		}

		if ( array() !== $fields ) {
			$this->assets->upsert( $attachment_id, $fields );
		}
	}

	/**
	 * Rights for REST: `{type, credit, source_url, notes, expires_on, expired, expiry}`.
	 *
	 * @param array<string, mixed>|null $row Asset meta row.
	 * @return array<string, mixed>
	 */
	public function shape( ?array $row ): array {
		$expires = is_string( $row['expires_on'] ?? null ) ? (string) $row['expires_on'] : null;
		$badge   = self::badge( $expires );

		return array(
			'type'       => $row['rights_type'] ?? null,
			'credit'     => $row['credit'] ?? null,
			'source_url' => $row['source_url'] ?? null,
			'notes'      => $row['license_notes'] ?? null,
			'expires_on' => $expires,
			'expired'    => 'expired' === $badge['state'],
			'expiry'     => $badge,
		);
	}

	/**
	 * Expiry badge: `expired` after the date, `expiring` from 14 days before to the day itself,
	 * else null (TC-LIB-010d).
	 *
	 * @param string|null $expires_on Date (Y-m-d).
	 * @param string|null $today      Today (Y-m-d, site timezone); now when null.
	 * @return array{state: string|null, days: int|null}
	 */
	public static function badge( ?string $expires_on, ?string $today = null ): array {
		if ( null === $expires_on || ! self::is_date( $expires_on ) ) {
			return array(
				'state' => null,
				'days'  => null,
			);
		}
		$today = $today ?? current_datetime()->format( 'Y-m-d' );
		$days  = (int) round( ( strtotime( $expires_on . ' 00:00:00 UTC' ) - strtotime( $today . ' 00:00:00 UTC' ) ) / DAY_IN_SECONDS );

		$state = null;
		if ( $days < 0 ) {
			$state = 'expired';
		} elseif ( $days <= self::WARNING_DAYS ) {
			$state = 'expiring';
		}

		return array(
			'state' => $state,
			'days'  => $days,
		);
	}

	/**
	 * Whether a value is a real Y-m-d date.
	 *
	 * @param string $value Value.
	 */
	public static function is_date( string $value ): bool {
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) ) {
			return false;
		}

		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	/**
	 * The expiry of one file for the editors (`eorb_expiry` on the media modal's attachment JSON
	 * and on `/wp/v2/media`, EO-LIB-005 AC3, EO-LIB-010): `{expires_on, expired, state, days}`,
	 * or null when it has no expiry date.
	 *
	 * @param int $attachment_id Attachment.
	 * @return array{expires_on: string, expired: bool, state: string|null, days: int|null}|null
	 */
	public function editor_expiry( int $attachment_id ): ?array {
		$row     = $attachment_id > 0 ? $this->assets->find( $attachment_id ) : null;
		$expires = is_string( $row['expires_on'] ?? null ) ? (string) $row['expires_on'] : null;
		if ( null === $expires || ! self::is_date( $expires ) ) {
			return null;
		}
		$badge = self::badge( $expires );

		return array(
			'expires_on' => $expires,
			'expired'    => 'expired' === $badge['state'],
			'state'      => $badge['state'],
			'days'       => $badge['days'],
		);
	}

	/**
	 * Expired attachments among some IDs.
	 *
	 * @param array<int, int> $ids Attachments.
	 * @return array<int, string> Attachment ID => expiry date.
	 */
	public function expired_among( array $ids ): array {
		$out = array();
		foreach ( $this->assets->find_many( $ids ) as $id => $row ) {
			$expires = is_string( $row['expires_on'] ?? null ) ? (string) $row['expires_on'] : null;
			if ( 'expired' === self::badge( $expires )['state'] ) {
				$out[ $id ] = (string) $expires;
			}
		}

		return $out;
	}
}
// phpcs:enable

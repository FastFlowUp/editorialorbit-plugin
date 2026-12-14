<?php
/**
 * The feature output schemas (providers.md §3.1) and the check of what a provider returns.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Ai;

use EditorialOrbit\Providers\Contracts\ProviderException;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- provider errors become REST errors sent as JSON.

/**
 * Schemas live in `Schemas/{name}.json`. Every object has `additionalProperties: false` and lists
 * every property in `required`, as strict modes need.
 *
 * `wire()` is what goes to the provider: the schema without the length and count limits some
 * strict modes refuse. `conform()` is applied to every answer: unknown keys are dropped (an
 * answer can never carry `status` or `assignee` through, EO-AI-009), strings are trimmed at a
 * word boundary to their `maxLength`, lists are cut to `maxItems`, and a missing required key or
 * a wrong type throws `invalid_json` so the call is retried once.
 */
final class Schemas {

	/**
	 * Keywords sent to the provider; the rest are enforced here.
	 */
	private const WIRE_KEYS = array( 'type', 'properties', 'required', 'additionalProperties', 'items', 'enum', 'description' );

	/**
	 * A schema by name.
	 *
	 * @param string $name E.g. `eorb_seo_suggestions`.
	 * @return array<string, mixed>
	 */
	public static function get( string $name ): array {
		static $cache = array();
		if ( isset( $cache[ $name ] ) ) {
			return $cache[ $name ];
		}
		$file = __DIR__ . '/Schemas/' . basename( $name ) . '.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a bundled file.
		$json   = is_readable( $file ) ? file_get_contents( $file ) : false;
		$schema = is_string( $json ) ? json_decode( $json, true ) : null;

		$cache[ $name ] = is_array( $schema ) ? $schema : array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(),
			'required'             => array(),
		);

		return $cache[ $name ];
	}

	/**
	 * The brief schema for these section keys (only the empty ones are asked for).
	 *
	 * @param array $keys Section keys.
	 * @phpstan-param list<string> $keys
	 * @return array<string, mixed>
	 */
	public static function brief( array $keys ): array {
		$schema     = self::get( 'eorb_brief_draft' );
		$properties = array();
		foreach ( $keys as $key ) {
			$properties[ $key ] = array(
				'type'      => 'string',
				'maxLength' => 2000,
			);
		}
		$schema['properties']['sections']['properties'] = (object) $properties;
		$schema['properties']['sections']['required']   = array_values( $keys );
		// A section the model leaves out stays empty: the draft is still useful.
		$schema['properties']['sections']['x-lenient'] = true;

		return $schema;
	}

	/**
	 * The schema as sent to a provider.
	 *
	 * @param array<string, mixed> $schema Schema.
	 * @return array<string, mixed>
	 */
	public static function wire( array $schema ): array {
		$out = array();
		foreach ( $schema as $key => $value ) {
			if ( ! in_array( $key, self::WIRE_KEYS, true ) ) {
				continue;
			}
			if ( 'properties' === $key ) {
				$properties = array();
				foreach ( (array) $value as $name => $child ) {
					$properties[ $name ] = is_array( $child ) ? self::wire( $child ) : $child;
				}
				$out[ $key ] = (object) $properties;
				continue;
			}
			$out[ $key ] = 'items' === $key && is_array( $value ) ? self::wire( $value ) : $value;
		}

		return $out;
	}

	/**
	 * Check and clean decoded data against a schema.
	 *
	 * @param array<string, mixed> $schema Schema.
	 * @param mixed                $data   Decoded JSON.
	 * @return array<string, mixed>
	 * @throws ProviderException `invalid_json` when the data doesn't match.
	 */
	public static function conform( array $schema, $data ): array {
		$clean = self::value( $schema, $data, '' );

		return is_array( $clean ) ? $clean : array();
	}

	/**
	 * Decode a JSON text answer and conform it.
	 *
	 * @param array<string, mixed> $schema Schema.
	 * @param string               $text   Text.
	 * @return array<string, mixed>
	 * @throws ProviderException `invalid_json`.
	 */
	public static function decode( array $schema, string $text ): array {
		$text = trim( $text );
		// A model that wraps the JSON in a code fence still gives usable JSON.
		if ( 1 === preg_match( '/^```(?:json)?\s*(.*?)\s*```$/s', $text, $fence ) ) {
			$text = $fence[1];
		}
		$data = json_decode( $text, true );
		if ( ! is_array( $data ) ) {
			throw self::invalid( 'not JSON' );
		}

		return self::conform( $schema, $data );
	}

	/**
	 * Trim to a length at a word boundary (never silently exceed).
	 *
	 * @param string $text Text.
	 * @param int    $max  Characters.
	 */
	public static function trim_to( string $text, int $max ): string {
		$text = trim( $text );
		if ( mb_strlen( $text ) <= $max ) {
			return $text;
		}
		$cut   = mb_substr( $text, 0, $max );
		$space = mb_strrpos( $cut, ' ' );
		if ( false !== $space && $space > (int) ( $max * 0.6 ) ) {
			$cut = mb_substr( $cut, 0, $space );
		}

		return rtrim( $cut, " \t\n\r\0\x0B,;:-" );
	}

	/**
	 * One value.
	 *
	 * @param array<string, mixed> $schema Schema.
	 * @param mixed                $value  Value.
	 * @param string               $path   Where (for the message).
	 * @return mixed
	 * @throws ProviderException `invalid_json`.
	 */
	private static function value( array $schema, $value, string $path ) {
		$type = $schema['type'] ?? 'string';
		switch ( $type ) {
			case 'object':
				if ( ! is_array( $value ) || ( array() !== $value && array_is_list( $value ) ) ) {
					throw self::invalid( $path . ' is not an object' );
				}
				$out        = array();
				$properties = (array) ( $schema['properties'] ?? array() );
				foreach ( ! empty( $schema['x-lenient'] ) ? array() : (array) ( $schema['required'] ?? array() ) as $required ) {
					if ( ! array_key_exists( $required, $value ) ) {
						throw self::invalid( $path . '.' . $required . ' is missing' );
					}
				}
				foreach ( $properties as $name => $child ) {
					if ( array_key_exists( $name, $value ) && is_array( $child ) ) {
						$out[ $name ] = self::value( $child, $value[ $name ], $path . '.' . $name );
					}
				}
				return $out;

			case 'array':
				if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
					throw self::invalid( $path . ' is not a list' );
				}
				$items = is_array( $schema['items'] ?? null ) ? $schema['items'] : array( 'type' => 'string' );
				$out   = array();
				foreach ( $value as $index => $item ) {
					$out[] = self::value( $items, $item, $path . '[' . $index . ']' );
				}
				if ( isset( $schema['maxItems'] ) ) {
					$out = array_slice( $out, 0, (int) $schema['maxItems'] );
				}
				if ( isset( $schema['minItems'] ) && count( $out ) < (int) $schema['minItems'] ) {
					throw self::invalid( $path . ' has too few items' );
				}
				return $out;

			case 'integer':
				if ( is_string( $value ) && 1 === preg_match( '/^\d+$/', $value ) ) {
					$value = (int) $value;
				}
				if ( ! is_int( $value ) ) {
					throw self::invalid( $path . ' is not an integer' );
				}
				return $value;

			case 'boolean':
				if ( ! is_bool( $value ) ) {
					throw self::invalid( $path . ' is not a boolean' );
				}
				return $value;

			default:
				if ( ! is_string( $value ) ) {
					throw self::invalid( $path . ' is not text' );
				}
				$value = sanitize_textarea_field( $value );
				if ( isset( $schema['enum'] ) && ! in_array( $value, (array) $schema['enum'], true ) ) {
					throw self::invalid( $path . ' is not an allowed value' );
				}
				return isset( $schema['maxLength'] ) ? self::trim_to( $value, (int) $schema['maxLength'] ) : $value;
		}
	}

	/**
	 * The `invalid_json` error.
	 *
	 * @param string $why Detail.
	 */
	private static function invalid( string $why ): ProviderException {
		return new ProviderException( 'The AI answer didn\'t match the expected format (' . $why . ').', 'invalid_json', null, true );
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

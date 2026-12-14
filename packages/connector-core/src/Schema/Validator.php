<?php
/**
 * A small JSON Schema validator for the connector's own schemas.
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Validates decoded JSON (PHP arrays) against the subset of JSON Schema 2020-12 that
 * `schemas/v1/*.json` use: `type` (one or a list; `integer` accepts whole floats), `const`,
 * `enum`, `required`, `properties`, `additionalProperties` (false or a schema), `items`,
 * `minItems`, `maxItems`, `minLength`, `maxLength` (characters), `pattern`, `minimum`,
 * `maximum`, `format` (`date-time`, `uri`), `anyOf` and local `$ref` (`#/$defs/…`).
 * Unknown keywords are ignored. Without a library dependency it ships the same in Pro and in the
 * Connector, and runs in the shared contract tests.
 */
final class Validator {

	/**
	 * Most errors collected before stopping.
	 */
	public const MAX_ERRORS = 50;

	/**
	 * The root schema (for `$ref`).
	 *
	 * @var array<string, mixed>
	 */
	private array $root = array();

	/**
	 * Errors so far.
	 *
	 * @var list<array{path: string, message: string}>
	 */
	private array $errors = array();

	/**
	 * Validate a value.
	 *
	 * @param mixed                $value  Decoded JSON.
	 * @param array<string, mixed> $schema Schema.
	 * @return list<array{path: string, message: string}> Errors; empty when valid.
	 */
	public function validate( mixed $value, array $schema ): array {
		$this->root   = $schema;
		$this->errors = array();
		$this->check( $value, $schema, '' );

		return $this->errors;
	}

	/**
	 * Check one value against one schema.
	 *
	 * @param mixed                $value  Value.
	 * @param array<string, mixed> $schema Schema.
	 * @param string               $path   JSON pointer-ish path for messages.
	 */
	private function check( mixed $value, array $schema, string $path ): void {
		if ( count( $this->errors ) >= self::MAX_ERRORS ) {
			return;
		}

		if ( isset( $schema['$ref'] ) && is_string( $schema['$ref'] ) ) {
			$target = $this->resolve( $schema['$ref'] );
			if ( null === $target ) {
				$this->fail( $path, 'Unknown reference ' . $schema['$ref'] . '.' );
				return;
			}
			$this->check( $value, $target, $path );
		}

		if ( isset( $schema['anyOf'] ) && is_array( $schema['anyOf'] ) ) {
			$matched = false;
			foreach ( $schema['anyOf'] as $option ) {
				if ( is_array( $option ) && array() === ( new self() )->validate_with_root( $value, $option, $this->root ) ) {
					$matched = true;
					break;
				}
			}
			if ( ! $matched ) {
				$this->fail( $path, 'Does not match any allowed form.' );
				return;
			}
		}

		if ( array_key_exists( 'const', $schema ) && $value !== $schema['const'] ) {
			$this->fail( $path, 'Must be ' . self::show( $schema['const'] ) . '.' );
			return;
		}

		if ( isset( $schema['enum'] ) && is_array( $schema['enum'] ) && ! in_array( $value, $schema['enum'], true ) ) {
			$this->fail( $path, 'Must be one of ' . implode( ', ', array_map( array( self::class, 'show' ), $schema['enum'] ) ) . '.' );
			return;
		}

		if ( isset( $schema['type'] ) ) {
			$types = is_array( $schema['type'] ) ? $schema['type'] : array( $schema['type'] );
			if ( ! $this->is_any_type( $value, $types ) ) {
				$this->fail( $path, 'Must be of type ' . implode( ' or ', array_map( 'strval', $types ) ) . '.' );
				return;
			}
		}

		if ( is_string( $value ) ) {
			$this->check_string( $value, $schema, $path );
		} elseif ( is_int( $value ) || is_float( $value ) ) {
			if ( isset( $schema['minimum'] ) && is_numeric( $schema['minimum'] ) && $value < $schema['minimum'] ) {
				$this->fail( $path, 'Must be at least ' . $schema['minimum'] . '.' );
			}
			if ( isset( $schema['maximum'] ) && is_numeric( $schema['maximum'] ) && $value > $schema['maximum'] ) {
				$this->fail( $path, 'Must be at most ' . $schema['maximum'] . '.' );
			}
		} elseif ( is_array( $value ) ) {
			if ( array_is_list( $value ) && ( array() !== $value || $this->wants_array( $schema ) ) ) {
				$this->check_array( $value, $schema, $path );
			} else {
				$this->check_object( $value, $schema, $path );
			}
		}
	}

	/**
	 * Validate with a given root (for `anyOf` branches).
	 *
	 * @param mixed                $value  Value.
	 * @param array<string, mixed> $schema Schema.
	 * @param array<string, mixed> $root   Root schema.
	 * @return list<array{path: string, message: string}>
	 */
	private function validate_with_root( mixed $value, array $schema, array $root ): array {
		$this->root   = $root;
		$this->errors = array();
		$this->check( $value, $schema, '' );

		return $this->errors;
	}

	/**
	 * String keywords.
	 *
	 * @param string               $value  Value.
	 * @param array<string, mixed> $schema Schema.
	 * @param string               $path   Path.
	 */
	private function check_string( string $value, array $schema, string $path ): void {
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );
		if ( isset( $schema['minLength'] ) && is_int( $schema['minLength'] ) && $length < $schema['minLength'] ) {
			$this->fail( $path, 'Must not be empty.' );
		}
		if ( isset( $schema['maxLength'] ) && is_int( $schema['maxLength'] ) && $length > $schema['maxLength'] ) {
			$this->fail( $path, 'Must be at most ' . $schema['maxLength'] . ' characters.' );
		}
		if ( isset( $schema['pattern'] ) && is_string( $schema['pattern'] ) && 1 !== preg_match( '/' . str_replace( '/', '\/', $schema['pattern'] ) . '/u', $value ) ) {
			$this->fail( $path, 'Has the wrong format.' );
		}
		$format = $schema['format'] ?? null;
		if ( 'date-time' === $format && 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/', $value ) ) {
			$this->fail( $path, 'Must be an RFC 3339 date and time.' );
		}
		if ( 'uri' === $format && 1 !== preg_match( '#^https?://[^\s/?\#]+[^\s]*$#i', $value ) ) {
			$this->fail( $path, 'Must be an http or https address.' );
		}
	}

	/**
	 * Array keywords.
	 *
	 * @param array<mixed>         $value  Value (a list).
	 * @param array<string, mixed> $schema Schema.
	 * @param string               $path   Path.
	 */
	private function check_array( array $value, array $schema, string $path ): void {
		if ( isset( $schema['minItems'] ) && is_int( $schema['minItems'] ) && count( $value ) < $schema['minItems'] ) {
			$this->fail( $path, 'Must have at least ' . $schema['minItems'] . ' items.' );
		}
		if ( isset( $schema['maxItems'] ) && is_int( $schema['maxItems'] ) && count( $value ) > $schema['maxItems'] ) {
			$this->fail( $path, 'Must have at most ' . $schema['maxItems'] . ' items.' );
		}
		if ( isset( $schema['items'] ) && is_array( $schema['items'] ) ) {
			foreach ( $value as $index => $item ) {
				$this->check( $item, $schema['items'], $path . '/' . $index );
			}
		}
	}

	/**
	 * Object keywords.
	 *
	 * @param array<mixed>         $value  Value.
	 * @param array<string, mixed> $schema Schema.
	 * @param string               $path   Path.
	 */
	private function check_object( array $value, array $schema, string $path ): void {
		foreach ( (array) ( $schema['required'] ?? array() ) as $key ) {
			if ( is_string( $key ) && ! array_key_exists( $key, $value ) ) {
				$this->fail( $path . '/' . $key, 'Is required.' );
			}
		}

		$properties = is_array( $schema['properties'] ?? null ) ? $schema['properties'] : array();
		$additional = $schema['additionalProperties'] ?? true;
		foreach ( $value as $key => $item ) {
			$key = (string) $key;
			if ( isset( $properties[ $key ] ) && is_array( $properties[ $key ] ) ) {
				$this->check( $item, $properties[ $key ], $path . '/' . $key );
			} elseif ( false === $additional ) {
				$this->fail( $path . '/' . $key, 'Is not allowed.' );
			} elseif ( is_array( $additional ) ) {
				$this->check( $item, $additional, $path . '/' . $key );
			}
		}
	}

	/**
	 * Whether a value has one of the types.
	 *
	 * @param mixed        $value Value.
	 * @param array<mixed> $types Type names.
	 */
	private function is_any_type( mixed $value, array $types ): bool {
		foreach ( $types as $type ) {
			$ok = match ( $type ) {
				'string'  => is_string( $value ),
				'integer' => is_int( $value ) || ( is_float( $value ) && floor( $value ) === $value ),
				'number'  => is_int( $value ) || is_float( $value ),
				'boolean' => is_bool( $value ),
				'null'    => null === $value,
				'array'   => is_array( $value ) && array_is_list( $value ),
				'object'  => is_array( $value ) && ( array() === $value || ! array_is_list( $value ) ),
				default   => false,
			};
			if ( $ok ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a schema describes an array (so `[]` is checked as one).
	 *
	 * @param array<string, mixed> $schema Schema.
	 */
	private function wants_array( array $schema ): bool {
		$types = $schema['type'] ?? null;
		$types = is_array( $types ) ? $types : array( $types );

		return in_array( 'array', $types, true ) && ! in_array( 'object', $types, true );
	}

	/**
	 * Resolve `#/$defs/name`.
	 *
	 * @param string $ref Reference.
	 * @return array<string, mixed>|null
	 */
	private function resolve( string $ref ): ?array {
		if ( 1 !== preg_match( '#^\#/\$defs/([A-Za-z0-9_-]+)$#', $ref, $match ) ) {
			return null;
		}
		$defs = $this->root['$defs'] ?? null;

		return is_array( $defs ) && is_array( $defs[ $match[1] ] ?? null ) ? $defs[ $match[1] ] : null;
	}

	/**
	 * Record an error.
	 *
	 * @param string $path    Path.
	 * @param string $message Message.
	 */
	private function fail( string $path, string $message ): void {
		$this->errors[] = array(
			'path'    => '' === $path ? '/' : $path,
			'message' => $message,
		);
	}

	/**
	 * A value for a message.
	 *
	 * @param mixed $value Value.
	 */
	private static function show( mixed $value ): string {
		return null === $value ? 'null' : ( is_scalar( $value ) ? (string) $value : 'a value' );
	}
}

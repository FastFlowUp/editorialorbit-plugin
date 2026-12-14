<?php
/**
 * An unpacked bundle (importer-bundle.md §1).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import\Bundle;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go to the report and REST JSON; screens escape them where they show them.

/**
 * Reads `manifest.json` and the entity files (split files such as `tasks.0001.json` are read
 * in order). Records are decoded once per request.
 */
class Bundle {

	/**
	 * Decoded manifest.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $manifest = null;

	/**
	 * Records per entity, each with its file: `[{file, record}]`.
	 *
	 * @var array<string, list<array{file: string, record: array<string, mixed>}>>
	 */
	private array $records = array();

	/**
	 * Open an unpacked bundle.
	 *
	 * @param string $dir Folder holding `manifest.json`.
	 */
	public function __construct( private string $dir ) {
		$this->dir = rtrim( $dir, '/\\' );
	}

	/**
	 * The folder.
	 */
	public function dir(): string {
		return $this->dir;
	}

	/**
	 * Absolute path of a file in the bundle (a safe relative name), or null when it is outside.
	 *
	 * @param string $relative Name in the bundle.
	 */
	public function path( string $relative ): ?string {
		if ( null !== BundleReader::unsafe_name( $relative ) ) {
			return null;
		}

		return $this->dir . '/' . $relative;
	}

	/**
	 * The manifest.
	 *
	 * @return array<string, mixed>
	 * @throws BundleException When it is missing or not JSON.
	 */
	public function manifest(): array {
		if ( null === $this->manifest ) {
			$path = $this->dir . '/manifest.json';
			if ( ! is_readable( $path ) ) {
				throw new BundleException( 'missing_file', __( 'The bundle has no manifest.json.', 'editorialorbit' ) );
			}
			$data = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
			if ( ! is_array( $data ) ) {
				throw new BundleException( 'invalid_json', __( 'manifest.json is not valid JSON.', 'editorialorbit' ) );
			}
			$this->manifest = $data;
		}

		return $this->manifest;
	}

	/**
	 * The source platform (`optimizely_cmp`, `csv`…).
	 */
	public function platform(): string {
		$source = $this->manifest()['source'] ?? array();

		return is_array( $source ) && isset( $source['platform'] ) && is_string( $source['platform'] ) ? substr( $source['platform'], 0, 32 ) : 'unknown';
	}

	/**
	 * Manifest option.
	 *
	 * @param string $key     Option key.
	 * @param mixed  $fallback Value when missing.
	 * @return mixed
	 */
	public function option( string $key, $fallback = null ) {
		$options = $this->manifest()['options'] ?? array();

		return is_array( $options ) && array_key_exists( $key, $options ) ? $options[ $key ] : $fallback;
	}

	/**
	 * The entity files listed in the manifest, in order.
	 *
	 * @param string $entity Entity.
	 * @return list<string>
	 */
	public function files( string $entity ): array {
		$files = array();
		foreach ( (array) ( $this->manifest()['files'] ?? array() ) as $file ) {
			if ( is_array( $file ) && ( $file['entity'] ?? null ) === $entity && isset( $file['path'] ) ) {
				$files[] = (string) $file['path'];
			}
		}
		sort( $files, SORT_STRING );

		return $files;
	}

	/**
	 * Records of an entity with their file names.
	 *
	 * @param string $entity Entity.
	 * @return list<array{file: string, record: array<string, mixed>}>
	 */
	public function items( string $entity ): array {
		if ( ! isset( $this->records[ $entity ] ) ) {
			$items = array();
			foreach ( $this->files( $entity ) as $name ) {
				$path = $this->path( $name );
				if ( null === $path || ! is_readable( $path ) ) {
					continue;
				}
				$data = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
				foreach ( is_array( $data ) && is_array( $data['records'] ?? null ) ? $data['records'] : array() as $record ) {
					if ( is_array( $record ) ) {
						$items[] = array(
							'file'   => $name,
							'record' => $record,
						);
					}
				}
			}
			$this->records[ $entity ] = $items;
		}

		return $this->records[ $entity ];
	}

	/**
	 * Records of an entity.
	 *
	 * @param string $entity Entity.
	 * @return list<array<string, mixed>>
	 */
	public function records( string $entity ): array {
		return array_map( static fn( array $item ): array => $item['record'], $this->items( $entity ) );
	}
}

<?php
/**
 * Offload one attachment, delete its objects, bring a local copy back (providers.md §2.5,
 * EO-STO-005, EO-STO-008, EO-STO-009).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Storage\Offload;

use EditorialOrbit\Core\Jobs\JobScheduler;
use EditorialOrbit\Core\Notifications\Notifier;
use EditorialOrbit\Modules\Images\ImageState;
use EditorialOrbit\Modules\Library\Assets\AssetMetaRepository;
use EditorialOrbit\Modules\Storage\S3\S3CompatibleProvider;
use EditorialOrbit\Modules\Storage\StorageService;
use EditorialOrbit\Providers\Contracts\ProviderException;
use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * States in `eorb_assets_meta.offload_state`: `none`, `queued`, `offloaded`, `failed`,
 * `paused`, `copying_back`. Local files are deleted only after `HEAD` confirms every size
 * (STO rule 3). A failed upload keeps local files and retries after 1 min, 5 min, 30 min, 2 h
 * and 12 h; after 5 failures it is listed under Errors.
 *
 * @phpstan-type AssetRow array<string, string|int|null>
 */
class OffloadService {

	public const JOB_OFFLOAD = 'eorb_offload_attachment';
	public const JOB_DELETE  = 'eorb_delete_remote_objects';
	public const MODULE      = 'storage';

	/**
	 * Image optimisation's background versions job (slow AVIF), which the offload waits for.
	 */
	public const JOB_IMG_VERSIONS = 'eorb_img_versions';

	/**
	 * Retry delays in seconds after attempts 1…5.
	 */
	public const BACKOFF = array( 60, 300, 1800, 7200, 43200 );

	/**
	 * Attempts after which an attachment is listed under Errors.
	 */
	public const MAX_ATTEMPTS = 5;

	/**
	 * Seconds to wait before checking again while image versions are still being made.
	 */
	public const VERSIONS_WAIT = 300;

	/**
	 * Build it.
	 *
	 * @param StorageService      $storage  Settings and state.
	 * @param AssetMetaRepository $assets   Asset meta.
	 * @param JobScheduler        $jobs     Jobs.
	 * @param Notifier|null       $notifier Notifications.
	 */
	public function __construct( private StorageService $storage, private AssetMetaRepository $assets, private JobScheduler $jobs, private ?Notifier $notifier = null ) {}

	/**
	 * Queue an attachment (never in the upload request itself, STO rule 7).
	 *
	 * @param int $attachment_id Attachment.
	 * @param int $attempt       Attempt number.
	 * @param int $delay         Seconds from now.
	 */
	public function queue( int $attachment_id, int $attempt = 1, int $delay = 0 ): void {
		/**
		 * Whether an attachment is offloaded (EO-STO-005).
		 *
		 * @param bool $yes           Offload it.
		 * @param int  $attachment_id Attachment.
		 */
		if ( ! apply_filters( 'eorb_offload_should_offload', true, $attachment_id ) ) {
			return;
		}

		$row = $this->assets->find( $attachment_id );
		if ( null === $row || 'failed' !== $row['offload_state'] || 1 === $attempt ) {
			$this->assets->upsert( $attachment_id, array( 'offload_state' => null !== $row && 'failed' === $row['offload_state'] && $attempt > 1 ? 'failed' : 'queued' ) );
		}

		$this->jobs->unschedule_matching( self::JOB_OFFLOAD, array( 'attachment_id' => $attachment_id ), self::MODULE );
		$this->jobs->schedule_single(
			time() + $delay,
			self::JOB_OFFLOAD,
			array(
				'attachment_id' => $attachment_id,
				'attempt'       => $attempt,
			),
			self::MODULE,
			false
		);
	}

	/**
	 * `eorb_offload_attachment`.
	 *
	 * @param mixed $payload `{attachment_id, attempt}`.
	 */
	public function run( $payload ): void {
		$id      = is_array( $payload ) ? (int) ( $payload['attachment_id'] ?? 0 ) : 0;
		$attempt = is_array( $payload ) ? max( 1, (int) ( $payload['attempt'] ?? 1 ) ) : 1;
		if ( $id <= 0 || 'attachment' !== get_post_type( $id ) ) {
			return;
		}
		// Versions still being made in the background: wait for them (EO-IMG-009). The versions
		// job queues the offload again when it is done; this re-check is the safety net.
		if ( $this->versions_pending( $id ) ) {
			$this->queue( $id, $attempt, self::VERSIONS_WAIT );
			return;
		}

		$this->offload( $id, $attempt );
	}

	/**
	 * Offload now. Returns the new state.
	 *
	 * @param int $attachment_id Attachment.
	 * @param int $attempt       Attempt number.
	 */
	public function offload( int $attachment_id, int $attempt = 1 ): string {
		if ( ! $this->storage->offload_active() ) {
			$this->assets->upsert( $attachment_id, array( 'offload_state' => 'paused' ) );
			return 'paused';
		}

		$config = $this->storage->config();
		if ( $config->secret_unavailable ) {
			$this->storage->pause( 'keys' );
			$this->assets->upsert( $attachment_id, array( 'offload_state' => 'paused' ) );
			return 'paused';
		}

		$provider = $this->storage->provider( $config );
		$row      = $this->assets->find( $attachment_id );
		$sizes    = self::decode_sizes( $row );
		$files    = $this->files( $attachment_id, $config->path_prefix );
		if ( array() === $files ) {
			return (string) ( $row['offload_state'] ?? 'none' );
		}

		// Objects already in another bucket stay there until copied back (EO-STO-009).
		if ( null !== $row && 'offloaded' === $row['offload_state'] && null !== $row['bucket'] && $row['bucket'] !== $config->bucket ) {
			$provider = $this->storage->provider( $this->storage->config( array(), (string) $row['bucket'] ) );
		}

		$original = $files['full'] ?? reset( $files );
		if ( ! is_file( $original['path'] ) && empty( $sizes['full']['offloaded'] ) ) {
			$this->fail( $attachment_id, $sizes, new ProviderException( __( 'The file is missing on this server.', 'editorialorbit' ), 'local_missing' ), self::MAX_ATTEMPTS + 1 );
			return 'failed';
		}

		try {
			foreach ( $files as $size => $file ) {
				if ( isset( $sizes[ $size ] ) && $sizes[ $size ]['key'] === $file['key'] && ! empty( $sizes[ $size ]['offloaded'] ) ) {
					continue;
				}
				if ( ! is_file( $file['path'] ) ) {
					continue;
				}
				$provider->put( $file['key'], $file['path'] );
				$sizes[ $size ] = array(
					'key'       => $file['key'],
					'offloaded' => true,
				);
			}
		} catch ( ProviderException $e ) {
			$this->fail( $attachment_id, $sizes, $e, $attempt );
			return 'failed';
		}

		$this->storage->auth_ok();
		$local_present = 1;
		if ( 'remove_local' === $this->storage->setting( 'offload_mode' ) ) {
			$local_present = $this->remove_local( $attachment_id, $provider, $files ) ? 0 : 1;
		}

		$this->assets->upsert(
			$attachment_id,
			array(
				'provider'        => S3CompatibleProvider::ID,
				'bucket'          => null !== $row && null !== $row['bucket'] && 'offloaded' === $row['offload_state'] ? (string) $row['bucket'] : $config->bucket,
				'object_key'      => $files['full']['key'] ?? reset( $files )['key'],
				'sizes'           => Json::encode( $sizes ),
				'offload_state'   => 'offloaded',
				'local_present'   => $local_present,
				'attempts'        => 0,
				'last_error_code' => null,
				'last_error'      => null,
				'error_at'        => null,
				'offloaded_at'    => gmdate( 'Y-m-d H:i:s' ),
			)
		);

		/**
		 * Fires after an attachment's files are in the bucket (EO-STO-005, EO-STO-006).
		 *
		 * @param int   $attachment_id Attachment.
		 * @param array $objects       Size name => `{key, offloaded}`.
		 */
		do_action( 'eorb_attachment_offloaded', $attachment_id, $sizes );

		return 'offloaded';
	}

	/**
	 * Local files of an attachment with their object keys: size name => `{path, key}`.
	 *
	 * @param int    $attachment_id Attachment.
	 * @param string $prefix        Path prefix.
	 * @return array<string, array{path: string, key: string}>
	 */
	public function files( int $attachment_id, string $prefix ): array {
		$relative = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		if ( '' === $relative || ! self::safe_relative( $relative ) ) {
			return array();
		}
		$uploads = wp_upload_dir( null, false );
		$basedir = trailingslashit( (string) $uploads['basedir'] );
		$dir     = dirname( $relative );
		$dir     = '.' === $dir ? '' : trailingslashit( $dir );

		$files = array( 'full' => $relative );
		$meta  = wp_get_attachment_metadata( $attachment_id );
		if ( is_array( $meta ) ) {
			if ( isset( $meta['original_image'] ) && is_string( $meta['original_image'] ) ) { // @phpstan-ignore isset.offset, booleanAnd.alwaysFalse
				$files['original_image'] = $dir . wp_basename( $meta['original_image'] );
			}
			foreach ( is_array( $meta['sizes'] ?? null ) ? $meta['sizes'] : array() as $size => $data ) { // @phpstan-ignore ternary.elseUnreachable, nullCoalesce.offset
				if ( is_array( $data ) && isset( $data['file'] ) && is_string( $data['file'] ) ) {
					$files[ (string) $size ] = $dir . wp_basename( $data['file'] );
				}
			}
			// WebP, AVIF and JPEG versions of the main file and every size (EO-IMG-009), recorded
			// as `{size}.{ext}` (`full.webp`, `medium.avif`).
			$own = array_map( 'wp_basename', $files );
			foreach ( self::version_files( $meta ) as $name => $file ) {
				if ( ! in_array( $file, $own, true ) ) {
					$files[ $name ] = $dir . wp_basename( $file );
				}
			}
		}
		// The original kept by Image optimisation for Restore original (EO-IMG-009, EO-IMG-015).
		$kept = self::kept_original( $attachment_id );
		if ( null !== $kept ) {
			$files['eorb_original'] = $dir . wp_basename( $kept );
		}

		$out = array();
		foreach ( $files as $size => $file ) {
			/**
			 * The object key of one file (EO-STO-005).
			 *
			 * @param string $key           Object key.
			 * @param int    $attachment_id Attachment.
			 * @param string $size          Size name (`full`, `original_image`, `thumbnail`, …).
			 */
			$key          = (string) apply_filters( 'eorb_offload_object_key', $prefix . ltrim( $file, '/' ), $attachment_id, (string) $size );
			$out[ $size ] = array(
				'path' => $basedir . $file,
				'key'  => $key,
			);
		}

		return $out;
	}

	/**
	 * Whether `_wp_attached_file` stays inside the uploads folder: relative, no `..` segment, no
	 * NUL byte (R976). Metadata another plugin or an import wrote could otherwise make offload
	 * upload, delete or overwrite a file outside uploads.
	 *
	 * @param string $relative Path relative to the uploads folder.
	 */
	public static function safe_relative( string $relative ): bool {
		if ( str_contains( $relative, "\0" ) || str_starts_with( $relative, '/' ) || str_starts_with( $relative, '\\' ) || 1 === preg_match( '#^[a-z][a-z0-9+.-]*:#i', $relative ) ) {
			return false;
		}

		$parts = preg_split( '#[/\\\\]#', $relative );

		return is_array( $parts ) && ! in_array( '..', $parts, true );
	}

	/**
	 * Version files from `sources` metadata: `{size}.{ext}` => file name.
	 *
	 * @param array<string, mixed> $meta Attachment metadata.
	 * @return array<string, string>
	 */
	public static function version_files( array $meta ): array {
		$lists = array( 'full' => array( wp_basename( (string) ( $meta['file'] ?? '' ) ), $meta['sources'] ?? array() ) );
		foreach ( (array) ( $meta['sizes'] ?? array() ) as $size => $data ) {
			if ( is_array( $data ) ) {
				$lists[ (string) $size ] = array( (string) ( $data['file'] ?? '' ), $data['sources'] ?? array() );
			}
		}

		$out = array();
		foreach ( $lists as $size => $list ) {
			list( $own, $sources ) = $list;
			foreach ( (array) $sources as $source ) {
				if ( is_array( $source ) && isset( $source['file'] ) && is_string( $source['file'] ) && '' !== $source['file'] && wp_basename( $source['file'] ) !== $own ) {
					$file                      = wp_basename( $source['file'] );
					$ext                       = strtolower( (string) pathinfo( $file, PATHINFO_EXTENSION ) );
					$out[ $size . '.' . $ext ] = $file;
				}
			}
		}

		return $out;
	}

	/**
	 * The original Image optimisation keeps for Restore original (`_eorb_img.original`), if any.
	 *
	 * @param int $attachment_id Attachment.
	 */
	private static function kept_original( int $attachment_id ): ?string {
		if ( ! class_exists( ImageState::class ) ) {
			return null;
		}
		$state = ImageState::get( $attachment_id );

		return null !== $state && null !== $state['original'] && '' !== $state['original']['file'] ? wp_basename( $state['original']['file'] ) : null;
	}

	/**
	 * Whether Image optimisation still has versions to make for an attachment (`eorb_img_versions`
	 * pending): the offload waits for them (EO-IMG-009).
	 *
	 * @param int $attachment_id Attachment.
	 */
	public function versions_pending( int $attachment_id ): bool {
		return array() !== $this->jobs->pending( self::JOB_IMG_VERSIONS, array( 'attachment_id' => $attachment_id ), 'images' );
	}

	/**
	 * Object keys of local paths of an attachment (versions, replaced files), by the same rule as
	 * `files()`.
	 *
	 * @param int   $attachment_id Attachment.
	 * @param array $paths         Absolute paths under uploads.
	 * @phpstan-param list<string> $paths
	 * @return list<string>
	 */
	public function keys_for_paths( int $attachment_id, array $paths ): array {
		$row = $this->assets->find( $attachment_id );
		if ( null === $row || null === $row['object_key'] ) {
			return array();
		}
		// Every file of an attachment sits in one folder, so its objects share the main object's
		// folder (the main file's name may have changed since, e.g. `-scaled` after a restore).
		$object  = (string) $row['object_key'];
		$folder  = false === strrpos( $object, '/' ) ? '' : substr( $object, 0, strrpos( $object, '/' ) + 1 );
		$basedir = trailingslashit( (string) wp_upload_dir( null, false )['basedir'] );

		$keys = array();
		foreach ( $paths as $path ) {
			if ( ! str_starts_with( $path, $basedir ) ) {
				continue;
			}
			$keys[] = $folder . wp_basename( $path );
		}

		return array_values( array_unique( $keys ) );
	}

	/**
	 * Files were replaced (re-optimise, restore, regenerate) or versions deleted: delete their
	 * objects and forget them, so storage never keeps stale versions (EO-IMG-009). Keys a current
	 * file still uses are kept.
	 *
	 * @param int   $attachment_id Attachment.
	 * @param array $paths         Local paths that are gone.
	 * @phpstan-param list<string> $paths
	 * @return list<string> Keys queued for deleting.
	 */
	public function forget_paths( int $attachment_id, array $paths ): array {
		$row = $this->assets->find( $attachment_id );
		if ( null === $row || null === $row['provider'] ) {
			return array();
		}
		$current = 'attachment' === get_post_type( $attachment_id ) ? array_column( $this->files( $attachment_id, '' ), 'path' ) : array();
		$gone    = array_values( array_diff( $paths, $current ) );
		$keys    = $this->keys_for_paths( $attachment_id, $gone );
		if ( array() === $keys ) {
			return array();
		}

		$sizes = self::decode_sizes( $row );
		foreach ( $sizes as $name => $size ) {
			if ( in_array( $size['key'], $keys, true ) ) {
				unset( $sizes[ $name ] );
			}
		}
		$this->assets->upsert( $attachment_id, array( 'sizes' => Json::encode( $sizes ) ) );

		$this->jobs->schedule_single(
			time(),
			self::JOB_DELETE,
			array(
				'attachment_id' => $attachment_id,
				'bucket'        => (string) $row['bucket'],
				'keys'          => $keys,
			),
			self::MODULE,
			false
		);

		return $keys;
	}

	/**
	 * Every version exists again (upload, re-optimise, restore, regenerate): files on disk may have
	 * new contents under their old names, so each local file is uploaded again on the next run.
	 *
	 * @param int $attachment_id Attachment.
	 */
	public function mark_local_stale( int $attachment_id ): void {
		$row = $this->assets->find( $attachment_id );
		if ( null === $row || null === $row['sizes'] ) {
			return;
		}
		$sizes = self::decode_sizes( $row );
		$paths = array();
		foreach ( $this->files( $attachment_id, '' ) as $name => $file ) {
			$paths[ $name ] = $file['path'];
		}
		foreach ( $sizes as $name => $size ) {
			if ( isset( $paths[ $name ] ) && is_file( $paths[ $name ] ) ) {
				$sizes[ $name ]['offloaded'] = false;
			}
		}
		$this->assets->upsert( $attachment_id, array( 'sizes' => Json::encode( $sizes ) ) );
	}

	/**
	 * Whether a version file of an offloaded attachment is in storage (for `<picture>` when the
	 * local copy was removed, EO-IMG-009).
	 *
	 * @param int    $attachment_id Attachment.
	 * @param string $file          Version file name.
	 */
	public function version_in_storage( int $attachment_id, string $file ): bool {
		$row = $this->assets->find( $attachment_id );
		if ( null === $row || 'offloaded' !== $row['offload_state'] ) {
			return false;
		}
		foreach ( self::decode_sizes( $row ) as $size ) {
			if ( $size['offloaded'] && wp_basename( $size['key'] ) === $file ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Queue deleting an attachment's objects (`delete_attachment`).
	 *
	 * @param int $attachment_id Attachment.
	 */
	public function queue_delete( int $attachment_id ): void {
		$row = $this->assets->find( $attachment_id );
		if ( null === $row || null === $row['provider'] ) {
			return;
		}
		$keys = array_values( array_unique( array_merge( array( (string) $row['object_key'] ), array_map( static fn( array $size ): string => $size['key'], self::decode_sizes( $row ) ) ) ) );
		$keys = array_values( array_filter( $keys ) );
		if ( array() === $keys ) {
			return;
		}

		$this->jobs->schedule_single(
			time(),
			self::JOB_DELETE,
			array(
				'attachment_id' => $attachment_id,
				'bucket'        => (string) $row['bucket'],
				'keys'          => $keys,
			),
			self::MODULE,
			false
		);
	}

	/**
	 * `eorb_delete_remote_objects`: idempotent.
	 *
	 * @param mixed $payload `{attachment_id, bucket, keys}`.
	 */
	public function run_delete( $payload ): void {
		$keys   = is_array( $payload ) && is_array( $payload['keys'] ?? null ) ? array_map( 'strval', $payload['keys'] ) : array();
		$bucket = is_array( $payload ) && is_string( $payload['bucket'] ?? null ) ? $payload['bucket'] : null;
		if ( array() === $keys ) {
			return;
		}

		$provider = $this->storage->provider( $this->storage->config( array(), '' === (string) $bucket ? null : $bucket ) );
		try {
			$provider->delete_many( $keys );
		} catch ( ProviderException $e ) {
			foreach ( $keys as $key ) {
				$provider->delete( $key );
			}
		}
	}

	/**
	 * Bring every file of an attachment back to its local path (copy back, EO-STO-009).
	 *
	 * @param int $attachment_id Attachment.
	 * @return bool Whether every file is now local.
	 * @throws ProviderException When a download fails.
	 */
	public function copy_back( int $attachment_id ): bool {
		$row = $this->assets->find( $attachment_id );
		if ( null === $row || null === $row['provider'] ) {
			return false;
		}
		$config   = $this->storage->config( array(), null === $row['bucket'] ? null : (string) $row['bucket'] );
		$provider = $this->storage->provider( $config );
		$sizes    = self::decode_sizes( $row );

		foreach ( $this->files( $attachment_id, (string) substr( (string) $row['object_key'], 0, max( 0, strlen( (string) $row['object_key'] ) - strlen( (string) get_post_meta( $attachment_id, '_wp_attached_file', true ) ) ) ) ) as $size => $file ) {
			$key = isset( $sizes[ $size ] ) ? $sizes[ $size ]['key'] : $file['key'];
			if ( is_file( $file['path'] ) && $this->same_size( $provider, $key, $file['path'] ) ) {
				continue;
			}
			$provider->get( $key, $file['path'] );
		}

		$this->assets->upsert( $attachment_id, array( 'local_present' => 1 ) );

		/**
		 * Fires after an attachment's local files are back (EO-STO-009).
		 *
		 * @param int $attachment_id Attachment.
		 */
		do_action( 'eorb_local_copy_restored', $attachment_id );

		return true;
	}

	/**
	 * Download the original when an editor needs it and only the bucket has it.
	 *
	 * @param int $attachment_id Attachment.
	 */
	public function ensure_local_original( int $attachment_id ): void {
		$row = $this->assets->find( $attachment_id );
		if ( null === $row || 0 !== (int) $row['local_present'] || null === $row['object_key'] ) {
			return;
		}
		$path = get_attached_file( $attachment_id, true );
		if ( ! is_string( $path ) || is_file( $path ) ) {
			return;
		}
		try {
			$this->storage->provider( $this->storage->config( array(), null === $row['bucket'] ? null : (string) $row['bucket'] ) )->get( (string) $row['object_key'], $path );
		} catch ( ProviderException $e ) {
			unset( $e );
		}
	}

	/**
	 * Offload details for `GET /assets/{id}`.
	 *
	 * @param array<string, mixed>|null $row Asset row.
	 * @return array{state: string, provider: string|null, key: string|null, local_present: bool, error: array{code: string|null, message: string|null}|null}
	 */
	public function shape( ?array $row ): array {
		$state = null === $row ? 'none' : (string) $row['offload_state'];

		return array(
			'state'         => $state,
			'provider'      => null === $row ? null : ( null === $row['provider'] ? null : (string) $row['provider'] ),
			'key'           => null === $row ? null : ( null === $row['object_key'] ? null : (string) $row['object_key'] ),
			'local_present' => null === $row || 1 === (int) $row['local_present'],
			'error'         => null !== $row && 'failed' === $state ? array(
				'code'    => null === $row['last_error_code'] ? null : (string) $row['last_error_code'],
				'message' => null === $row['last_error'] ? null : (string) $row['last_error'],
			) : null,
		);
	}

	/**
	 * Size map from a row.
	 *
	 * @param array<string, mixed>|null $row Row.
	 * @return array<string, array{key: string, offloaded: bool}>
	 */
	public static function decode_sizes( ?array $row ): array {
		$sizes = Json::decode_or( null === $row || null === $row['sizes'] ? null : (string) $row['sizes'], array() );
		$out   = array();
		foreach ( is_array( $sizes ) ? $sizes : array() as $name => $size ) {
			if ( is_array( $size ) && isset( $size['key'] ) ) {
				$out[ (string) $name ] = array(
					'key'       => (string) $size['key'],
					'offloaded' => ! empty( $size['offloaded'] ),
				);
			}
		}

		return $out;
	}

	/**
	 * Record a failure: keep local files, retry with backoff, count auth errors.
	 *
	 * @param int                                                $attachment_id Attachment.
	 * @param array<string, array{key: string, offloaded: bool}> $sizes        Sizes done so far.
	 * @param ProviderException                                  $e             Error.
	 * @param int                                                $attempt       Attempt.
	 */
	private function fail( int $attachment_id, array $sizes, ProviderException $e, int $attempt ): void {
		$this->assets->upsert(
			$attachment_id,
			array(
				'sizes'             => Json::encode( $sizes ),
				'offload_state'     => 'failed',
				'attempts'          => min( 255, $attempt - 1 ),
				'last_error_code'   => substr( $e->provider_code, 0, 64 ),
				'last_error'        => $e->getMessage(),
				'error_at'          => gmdate( 'Y-m-d H:i:s' ),
				'error_notified_at' => null,
			)
		);

		/**
		 * Fires when an offload attempt fails (EO-STO-008).
		 *
		 * @param int               $attachment_id Attachment.
		 * @param ProviderException $e             Error.
		 * @param int               $attempt       Attempt.
		 */
		do_action( 'eorb_offload_failed', $attachment_id, $e, $attempt );

		if ( $e->is_auth_error() && $this->storage->auth_error() && null !== $this->notifier ) {
			$this->notifier->notify(
				'storage_paused',
				$this->notifier->users_with_capability( 'eorb_manage_integrations' ),
				array(
					'actor_id'   => 0,
					'capability' => 'eorb_manage_integrations',
					'link'       => 'admin.php?page=eorb-settings&tab=storage',
				)
			);
		}

		// The first run plus 5 retries; `attempts` counts the retries, so 5 lists it under Errors.
		if ( $attempt <= self::MAX_ATTEMPTS ) {
			$this->queue( $attachment_id, $attempt + 1, self::BACKOFF[ $attempt - 1 ] );
		}
	}

	/**
	 * Delete local files once `HEAD` confirms every object.
	 *
	 * @param int                                             $attachment_id Attachment.
	 * @param S3CompatibleProvider                            $provider      Provider.
	 * @param array<string, array{path: string, key: string}> $files         Files.
	 */
	private function remove_local( int $attachment_id, S3CompatibleProvider $provider, array $files ): bool {
		try {
			foreach ( $files as $file ) {
				if ( is_file( $file['path'] ) && ! $provider->exists( $file['key'] ) ) {
					return false;
				}
			}
		} catch ( ProviderException $e ) {
			return false;
		}

		foreach ( $files as $file ) {
			if ( is_file( $file['path'] ) ) {
				wp_delete_file( $file['path'] );
			}
		}
		unset( $attachment_id );

		return true;
	}

	/**
	 * Whether a local file has the object's size.
	 *
	 * @param S3CompatibleProvider $provider Provider.
	 * @param string               $key      Key.
	 * @param string               $path     Path.
	 */
	private function same_size( S3CompatibleProvider $provider, string $key, string $path ): bool {
		try {
			$size = $provider->object_size( $key );
		} catch ( ProviderException $e ) {
			return false;
		}

		return null !== $size && (int) filesize( $path ) === $size;
	}
}

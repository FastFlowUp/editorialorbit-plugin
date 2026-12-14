<?php
/**
 * WordPress media hooks that drive offloading (providers.md §2.5, EO-STO-005).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Storage\Offload;

use EditorialOrbit\Modules\Storage\StorageService;

defined( 'ABSPATH' ) || exit;

/**
 * New and edited images queue `eorb_offload_attachment`; deleting an attachment queues
 * `eorb_delete_remote_objects`; the image editor gets the original back when only the bucket
 * has it.
 */
class AttachmentHooks {

	/**
	 * Attachments queued this request.
	 *
	 * @var array<int, true>
	 */
	private array $queued = array();

	/**
	 * Build it.
	 *
	 * @param OffloadService $offload Offload.
	 * @param StorageService $storage Settings.
	 */
	public function __construct( private OffloadService $offload, private StorageService $storage ) {}

	/**
	 * Hook in.
	 */
	public function boot(): void {
		add_filter( 'wp_generate_attachment_metadata', array( $this, 'metadata_changed' ), 20, 2 );
		add_filter( 'wp_update_attachment_metadata', array( $this, 'metadata_changed' ), 20, 2 );
		add_action( 'add_attachment', array( $this, 'added' ), 30 );
		add_action( 'delete_attachment', array( $this, 'deleting' ), 5 );
		add_filter( 'load_image_to_edit_path', array( $this, 'image_to_edit' ), 5, 3 );
		add_action( OffloadService::JOB_OFFLOAD, array( $this->offload, 'run' ) );
		add_action( OffloadService::JOB_DELETE, array( $this->offload, 'run_delete' ) );

		// Image optimisation (EO-IMG-009): every version goes to storage too.
		add_action( 'eorb_img_versions_complete', array( $this, 'versions_complete' ) );
		add_action( 'eorb_img_files_replaced', array( $this, 'files_gone' ), 10, 2 );
		add_action( 'eorb_img_versions_deleted', array( $this, 'files_gone' ), 10, 2 );
		add_filter( 'eorb_img_version_exists', array( $this, 'version_exists' ), 10, 3 );
		add_filter( 'eorb_img_storage_name', array( $this, 'storage_name' ) );
	}

	/**
	 * `eorb_img_versions_complete`: every version exists, so move them all (again, after a
	 * re-optimise, restore or regenerate).
	 *
	 * @param mixed $attachment_id Attachment.
	 */
	public function versions_complete( $attachment_id ): void {
		if ( ! is_numeric( $attachment_id ) ) {
			return;
		}
		$this->offload->mark_local_stale( (int) $attachment_id );
		unset( $this->queued[ (int) $attachment_id ] );
		$this->maybe_queue( (int) $attachment_id );
	}

	/**
	 * `eorb_img_files_replaced` and `eorb_img_versions_deleted`: delete those files from storage.
	 *
	 * @param mixed $attachment_id Attachment.
	 * @param mixed $paths         Local paths.
	 */
	public function files_gone( $attachment_id, $paths ): void {
		if ( is_numeric( $attachment_id ) && is_array( $paths ) && array() !== $paths ) {
			$this->offload->forget_paths( (int) $attachment_id, array_values( array_map( 'strval', $paths ) ) );
		}
	}

	/**
	 * `eorb_img_version_exists`: a version moved to storage exists even without its local copy.
	 *
	 * @param mixed $exists        Whether the local file exists.
	 * @param mixed $file          Version file name.
	 * @param mixed $attachment_id Attachment.
	 * @return mixed
	 */
	public function version_exists( $exists, $file, $attachment_id ) {
		if ( true === $exists || ! is_string( $file ) || ! is_numeric( $attachment_id ) || ! $this->storage->rewrite_active() ) {
			return $exists;
		}

		return $this->offload->version_in_storage( (int) $attachment_id, $file );
	}

	/**
	 * `eorb_img_storage_name`: the provider new versions move to, while offloading is on.
	 *
	 * @param mixed $name Name.
	 * @return mixed
	 */
	public function storage_name( $name ) {
		if ( ! (bool) $this->storage->setting( 'offload_enabled' ) ) {
			return $name;
		}
		$names  = array(
			'aws'    => 'Amazon S3',
			'r2'     => 'Cloudflare R2',
			'wasabi' => 'Wasabi',
			'b2'     => 'Backblaze B2',
			'spaces' => 'DigitalOcean Spaces',
			'cloud'  => 'EditorialOrbit Cloud',
		);
		$choice = (string) $this->storage->setting( 'provider' );

		return $names[ $choice ] ?? __( 'your storage', 'editorialorbit' );
	}

	/**
	 * Metadata saved (upload, crop, rotate, regenerate): queue the attachment.
	 *
	 * @param mixed $metadata      Metadata.
	 * @param mixed $attachment_id Attachment.
	 * @return mixed
	 */
	public function metadata_changed( $metadata, $attachment_id ) {
		if ( is_numeric( $attachment_id ) ) {
			$this->maybe_queue( (int) $attachment_id );
		}

		return $metadata;
	}

	/**
	 * Files without metadata (PDFs, audio) are queued when added.
	 *
	 * @param mixed $attachment_id Attachment.
	 */
	public function added( $attachment_id ): void {
		if ( is_numeric( $attachment_id ) && ! wp_attachment_is_image( (int) $attachment_id ) ) {
			$this->maybe_queue( (int) $attachment_id );
		}
	}

	/**
	 * `delete_attachment`: queue deleting the objects.
	 *
	 * @param mixed $attachment_id Attachment.
	 */
	public function deleting( $attachment_id ): void {
		if ( is_numeric( $attachment_id ) ) {
			$this->offload->queue_delete( (int) $attachment_id );
		}
	}

	/**
	 * `load_image_to_edit_path`: download the original first when the local copy was removed.
	 *
	 * @param mixed $path          Path.
	 * @param mixed $attachment_id Attachment.
	 * @param mixed $size          Size.
	 * @return mixed
	 */
	public function image_to_edit( $path, $attachment_id, $size ) {
		unset( $size );
		if ( is_numeric( $attachment_id ) ) {
			$this->offload->ensure_local_original( (int) $attachment_id );
		}

		return $path;
	}

	/**
	 * Queue once per request, only while "Move new uploads to storage" is on.
	 *
	 * @param int $attachment_id Attachment.
	 */
	private function maybe_queue( int $attachment_id ): void {
		if ( isset( $this->queued[ $attachment_id ] ) || ! (bool) $this->storage->setting( 'offload_enabled' ) ) {
			return;
		}
		$this->queued[ $attachment_id ] = true;
		$this->offload->queue( $attachment_id );
	}
}

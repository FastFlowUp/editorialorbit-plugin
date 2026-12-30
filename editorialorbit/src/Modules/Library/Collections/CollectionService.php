<?php
/**
 * Collections and their zip download (EO-LIB-004).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Library\Collections;

use EditorialOrbit\Core\Exports\ExportRepository;
use EditorialOrbit\Core\Exports\ExportService;
use EditorialOrbit\Core\Exports\ExportType;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Library\Assets\AssetMetaRepository;
use EditorialOrbit\Plugin;
use EditorialOrbit\Providers\ProviderRegistry;
use EditorialOrbit\Support\Dates;
use ZipArchive;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON.

/**
 * Also the `collection_zip` export type (data-model.md §3.28): the zip is written by the
 * `eorb_collection_zip` job into the exports folder and streamed by `GET /exports/{id}/file`.
 *
 * @phpstan-import-type CollectionRow from CollectionRepository
 */
class CollectionService implements ExportType {

	public const ZIP_JOB   = 'eorb_collection_zip';
	public const MODULE    = 'library';
	public const MAX_ITEMS = 1000;

	/**
	 * Build it.
	 *
	 * @param CollectionRepository $collections Collections.
	 * @param ExportService        $exports     Exports.
	 * @param ExportRepository     $export_rows Export rows.
	 * @param AssetMetaRepository  $assets      Asset meta.
	 * @param ProviderRegistry     $providers   Storage providers (offloaded originals).
	 */
	public function __construct(
		private CollectionRepository $collections,
		private ExportService $exports,
		private ExportRepository $export_rows,
		private AssetMetaRepository $assets,
		private ProviderRegistry $providers
	) {}

	/**
	 * Hook in.
	 */
	public function boot(): void {
		$this->exports->register_type( 'collection_zip', $this );
		add_action( self::ZIP_JOB, array( $this, 'run_zip' ) );
	}

	/**
	 * Validate collection input.
	 *
	 * @param array<string, mixed> $input    Input.
	 * @param bool                 $creating Whether `name` is required.
	 * @return array<string, string|int|null>
	 * @throws RestError `400 rest_invalid_param`.
	 */
	public function clean( array $input, bool $creating ): array {
		$errors = array();
		$fields = array();

		if ( $creating || array_key_exists( 'name', $input ) ) {
			$name = is_string( $input['name'] ?? null ) ? trim( sanitize_text_field( $input['name'] ) ) : '';
			if ( '' === $name || mb_strlen( $name ) > 191 ) {
				$errors['name'] = __( 'Enter a name of up to 191 characters.', 'editorialorbit' );
			}
			$fields['name'] = $name;
		}
		if ( array_key_exists( 'description', $input ) ) {
			$description           = is_string( $input['description'] ) ? trim( sanitize_textarea_field( $input['description'] ) ) : '';
			$fields['description'] = '' === $description ? null : mb_substr( $description, 0, 2000 );
		}
		if ( array_key_exists( 'campaign_id', $input ) ) {
			$campaign = $input['campaign_id'];
			if ( null === $campaign || '' === $campaign || 0 === $campaign ) {
				$fields['campaign_id'] = null;
			} elseif ( is_numeric( $campaign ) && (int) $campaign > 0 && current_user_can( 'eorb_view_campaign', (int) $campaign ) ) {
				$fields['campaign_id'] = (int) $campaign;
			} else {
				$errors['campaign_id'] = __( 'Choose a campaign.', 'editorialorbit' );
			}
		}

		if ( array() !== $errors ) {
			throw new RestError( 'rest_invalid_param', __( 'Some fields aren\'t valid.', 'editorialorbit' ), 400, array( 'params' => $errors ) );
		}

		return $fields;
	}

	/**
	 * Create.
	 *
	 * @param array<string, mixed> $input   Input.
	 * @param int                  $user_id Owner.
	 * @return CollectionRow
	 */
	public function create( array $input, int $user_id ): array {
		$fields = $this->clean( $input, true );
		$id     = $this->collections->create(
			(string) $fields['name'],
			isset( $fields['description'] ) ? (string) $fields['description'] : null,
			isset( $fields['campaign_id'] ) ? (int) $fields['campaign_id'] : null,
			$user_id
		);

		return $this->row( $id );
	}

	/**
	 * One collection, or `404 eorb_not_found` (for example when it was deleted meanwhile).
	 *
	 * @param int $id Collection.
	 * @return CollectionRow
	 * @throws RestError When it doesn't exist.
	 */
	public function row( int $id ): array {
		$row = $this->collections->find( $id );
		if ( null === $row ) {
			throw new RestError( 'eorb_not_found', __( 'We couldn\'t find that.', 'editorialorbit' ), 404 );
		}

		return $row;
	}

	/**
	 * Replace items.
	 *
	 * @param int                 $id      Collection.
	 * @param array<mixed, mixed> $items  Ordered attachment IDs.
	 * @param int                 $user_id Who.
	 * @throws RestError `400` when an item isn't a Media Library file.
	 */
	public function set_items( int $id, array $items, int $user_id ): void {
		$ids = array();
		foreach ( $items as $item ) {
			if ( ! is_numeric( $item ) || 'attachment' !== get_post_type( (int) $item ) ) {
				throw new RestError( 'rest_invalid_param', __( 'Add files from the Media Library only.', 'editorialorbit' ), 400, array( 'params' => array( 'items' => __( 'Add files from the Media Library only.', 'editorialorbit' ) ) ) );
			}
			$ids[] = (int) $item;
		}
		$ids = array_values( array_unique( $ids ) );
		if ( count( $ids ) > self::MAX_ITEMS ) {
			/* translators: %d: most files. */
			$message = sprintf( __( 'A collection holds up to %d files.', 'editorialorbit' ), self::MAX_ITEMS );
			throw new RestError( 'rest_invalid_param', $message, 400, array( 'params' => array( 'items' => $message ) ) );
		}

		$this->collections->set_items( $id, $ids, $user_id );
	}

	/**
	 * Whether the current user may know about a linked campaign.
	 *
	 * @param int|null $campaign_id Campaign.
	 */
	public static function campaign_visible( ?int $campaign_id ): bool {
		return null === $campaign_id || current_user_can( 'eorb_view_campaign', $campaign_id );
	}

	/**
	 * Public shape. A campaign the current user can't see is left out, like one that isn't linked.
	 *
	 * @param array $row       Collection.
	 * @param bool  $with_items Whether to add `items`.
	 * @phpstan-param CollectionRow $row
	 * @return array<string, mixed>
	 */
	public function shape( array $row, bool $with_items = false ): array {
		$owner     = $row['owner_id'] > 0 ? get_userdata( $row['owner_id'] ) : false;
		$campaign  = null;
		$campaigns = 'EditorialOrbit\\Modules\\Plan\\Campaigns\\CampaignRepository';
		$container = Plugin::instance()->container();
		$visible   = self::campaign_visible( $row['campaign_id'] );
		if ( null !== $row['campaign_id'] && $visible && $container->has( $campaigns ) ) {
			$found    = $container->get( $campaigns )->get( $row['campaign_id'] );
			$campaign = null === $found ? null : array(
				'id'    => $found->id,
				'title' => $found->title,
			);
		}

		$shape = array(
			'id'          => $row['id'],
			'name'        => $row['name'],
			'description' => $row['description'],
			'campaign'    => $campaign,
			'campaign_id' => $visible ? $row['campaign_id'] : null,
			'owner'       => false === $owner ? null : array(
				'id'   => $owner->ID,
				'name' => $owner->display_name,
			),
			'count'       => $row['count'],
			'updated_at'  => Dates::to_iso( $row['updated_at'] ),
		);

		if ( $with_items ) {
			$shape['items'] = array();
			foreach ( $this->collections->items( $row['id'] ) as $position => $attachment_id ) {
				if ( 'attachment' !== get_post_type( $attachment_id ) ) {
					continue;
				}
				$thumb            = wp_attachment_is_image( $attachment_id ) ? wp_get_attachment_image_url( $attachment_id, 'medium' ) : wp_mime_type_icon( $attachment_id );
				$shape['items'][] = array(
					'attachment_id' => $attachment_id,
					'position'      => $position,
					'thumb'         => is_string( $thumb ) ? $thumb : '',
					'title'         => (string) get_the_title( $attachment_id ),
					'mime'          => (string) get_post_mime_type( $attachment_id ),
				);
			}
		}

		return $shape;
	}

	/**
	 * Queue the zip.
	 *
	 * @param int $id      Collection.
	 * @param int $user_id Who asks.
	 * @return int Export ID.
	 */
	public function request_zip( int $id, int $user_id ): int {
		$row = $this->collections->find( $id );

		return $this->exports->request(
			$user_id,
			'collection_zip',
			array(
				'collection_id' => $id,
				'name'          => null === $row ? '' : $row['name'],
			),
			null === $row ? 'collection.zip' : $row['name'],
			self::ZIP_JOB,
			array( 'collection_id' => $id ),
			self::MODULE
		);
	}

	/**
	 * `eorb_collection_zip`: build the zip with every original.
	 *
	 * @param mixed $payload `{export_id, collection_id}`.
	 */
	public function run_zip( $payload ): void {
		$export_id     = is_array( $payload ) ? (int) ( $payload['export_id'] ?? 0 ) : 0;
		$collection_id = is_array( $payload ) ? (int) ( $payload['collection_id'] ?? 0 ) : 0;
		$export        = $this->exports->find( $export_id );
		if ( null === $export || ExportRepository::STATUS_QUEUED !== $export['status'] ) {
			return;
		}

		$folder = $this->exports->folder();
		if ( null === $folder || ! class_exists( ZipArchive::class ) ) {
			$this->export_rows->fail( $export_id, __( 'This server can\'t build zip files.', 'editorialorbit' ) );
			return;
		}

		$name = wp_generate_password( 32, false ) . '.zip';
		$zip  = new ZipArchive();
		if ( true !== $zip->open( $folder . $name, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			$this->export_rows->fail( $export_id, __( 'The zip file couldn\'t be created.', 'editorialorbit' ) );
			return;
		}

		$temps = array();
		$added = 0;
		$used  = array();
		foreach ( $this->collections->items( $collection_id ) as $attachment_id ) {
			$path = $this->original( $attachment_id, $temps );
			if ( null === $path ) {
				continue;
			}
			$entry = wp_basename( (string) get_attached_file( $attachment_id, true ) );
			$entry = '' === $entry ? wp_basename( $path ) : $entry;
			while ( isset( $used[ strtolower( $entry ) ] ) ) {
				$entry = $attachment_id . '-' . $entry;
			}
			$used[ strtolower( $entry ) ] = true;
			$zip->addFile( $path, $entry );
			++$added;
		}
		$zip->close();
		foreach ( $temps as $temp ) {
			wp_delete_file( $temp );
		}

		if ( 0 === $added ) {
			wp_delete_file( $folder . $name );
			$this->export_rows->fail( $export_id, __( 'This collection has no files to download.', 'editorialorbit' ) );
			return;
		}

		$this->export_rows->finish( $export_id, $name, $added, $this->exports->expires_at( 'collection_zip' ) );
	}

	/**
	 * The original file: local, or fetched through the storage provider (offloaded without a
	 * local copy, TC-LIB-004e).
	 *
	 * @param int                $attachment_id Attachment.
	 * @param array<int, string> $temps         Temporary files to delete afterwards.
	 */
	private function original( int $attachment_id, array &$temps ): ?string {
		$path = get_attached_file( $attachment_id, true );
		if ( is_string( $path ) && is_file( $path ) ) {
			return $path;
		}

		$row = $this->assets->find( $attachment_id );
		if ( null === $row || null === $row['provider'] || null === $row['object_key'] ) {
			return null;
		}
		$provider = $this->providers->storage( (string) $row['provider'] );
		if ( null === $provider ) {
			return null;
		}

		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$temp = wp_tempnam( 'eorb-zip' );
		try {
			$provider->get( (string) $row['object_key'], $temp );
		} catch ( \Throwable $e ) {
			wp_delete_file( $temp );
			return null;
		}
		$temps[] = $temp;

		return $temp;
	}

	/**
	 * Export type: who may download (any Library reader).
	 */
	public function capability(): string {
		return 'upload_files';
	}

	/**
	 * Export type: no CSV columns.
	 *
	 * @return array<int, string>
	 */
	public function columns(): array {
		return array();
	}

	/**
	 * Export type: download name.
	 *
	 * @param array<string, mixed> $params Export params.
	 */
	public function file_name( array $params ): string {
		$name = is_string( $params['name'] ?? null ) && '' !== $params['name'] ? $params['name'] : 'collection';

		return sanitize_file_name( $name ) . '.zip';
	}

	/**
	 * Export type: no CSV rows (the zip job writes the file).
	 *
	 * @param array<string, mixed> $params  Params.
	 * @param string|null          $cursor  Cursor.
	 * @param int                  $limit   Limit.
	 * @param int                  $user_id User.
	 * @return array{rows: array<int, array<int, mixed>>, cursor: string|null}
	 */
	public function rows( array $params, ?string $cursor, int $limit, int $user_id ): array {
		unset( $params, $cursor, $limit, $user_id );

		return array(
			'rows'   => array(),
			'cursor' => null,
		);
	}
}
// phpcs:enable

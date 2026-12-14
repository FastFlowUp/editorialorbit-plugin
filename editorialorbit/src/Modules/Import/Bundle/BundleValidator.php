<?php
/**
 * Validate an unpacked bundle before anything is written (EO-IMP-001).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import\Bundle;

use EditorialOrbit\Modules\Import\IdMap;
use EditorialOrbit\Vendor\Opis\JsonSchema\Errors\ErrorFormatter;
use EditorialOrbit\Vendor\Opis\JsonSchema\Validator;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * The same checks as `editorialorbit-importer validate` (R411, R412), plus the site:
 * supported schema version (major 1, `required_features` known), every listed file's size and
 * sha256, nothing unlisted, every entity file against its JSON Schema (opis/json-schema,
 * draft 2020-12), unique source IDs, references that resolve inside the bundle or to an
 * existing `eorb_import_map` row, and counts. References a partial bundle (`options.partial`)
 * can't resolve are warnings ("must already be on the site").
 *
 * @phpstan-type Item array{file: string, record: array<string, mixed>}
 */
class BundleValidator {

	public const SUPPORTED_MAJOR = 1;

	/**
	 * Schema `$id` prefix.
	 */
	public const SCHEMA_PREFIX = 'https://editorialorbit.com/schemas/import/v1/';

	/**
	 * Features this version understands in `options.required_features`.
	 *
	 * @var list<string>
	 */
	public const KNOWN_FEATURES = array();

	/**
	 * Map entity of each reference kind (for references to records already on the site).
	 */
	private const SITE_KINDS = array(
		'campaigns'   => 'campaigns',
		'tasks'       => 'tasks',
		'workflows'   => 'workflows',
		'teams'       => 'teams',
		'assets'      => 'assets',
		'steps'       => 'steps',
		'comments'    => 'comments',
		'label_terms' => 'label_terms',
	);

	/**
	 * Errors.
	 *
	 * @var list<Issue>
	 */
	private array $errors = array();

	/**
	 * Warnings.
	 *
	 * @var list<Issue>
	 */
	private array $warnings = array();

	/**
	 * IDs per kind (entities plus `steps`, `label_terms`, `label_types`, `field_keys`).
	 *
	 * @var array<string, array<string, string>>
	 */
	private array $ids = array();

	/**
	 * Unresolved references are warnings.
	 *
	 * @var bool
	 */
	private bool $partial = false;

	/**
	 * Source platform.
	 *
	 * @var string
	 */
	private string $platform = '';

	/**
	 * Counts per entity.
	 *
	 * @var array<string, int>
	 */
	private array $counts = array();

	/**
	 * Build the validator.
	 *
	 * @param string     $schema_dir Folder of the v1 schemas.
	 * @param IdMap|null $map        Site lookups for references outside the bundle.
	 */
	public function __construct( private string $schema_dir, private ?IdMap $map = null ) {
	}

	/**
	 * The schema folder shipped with the plugin.
	 */
	public static function default_schema_dir(): string {
		return dirname( __DIR__ ) . '/Schema/v1';
	}

	/**
	 * Validate. Errors mean nothing may be written.
	 *
	 * @param Bundle $bundle Unpacked bundle.
	 * @return array{errors: list<Issue>, warnings: list<Issue>, counts: array<string, int>, manifest: array<string, mixed>|null}
	 */
	public function validate( Bundle $bundle ): array {
		$this->errors   = array();
		$this->warnings = array();
		$this->ids      = array();
		$this->counts   = array();

		$manifest = $this->check_manifest( $bundle );
		if ( null === $manifest ) {
			return $this->result( null );
		}

		$this->partial  = ! empty( $manifest['options']['partial'] );
		$this->platform = $bundle->platform();

		$failed = $this->check_files( $bundle, $manifest );
		foreach ( Entities::ALL as $entity ) {
			if ( isset( $failed[ $entity ] ) ) {
				continue;
			}
			if ( array() === $bundle->files( $entity ) ) {
				/* translators: %s: entity name, e.g. tasks. */
				$this->error( $entity . '.json', null, sprintf( __( 'No %s file in the bundle', 'editorialorbit' ), $entity ), 'missing_file' );
				$failed[ $entity ] = true;
				continue;
			}
			foreach ( $bundle->files( $entity ) as $name ) {
				if ( ! $this->check_schema( $bundle, $entity, $name ) ) {
					$failed[ $entity ] = true;
				}
			}
		}
		if ( array() !== $failed ) {
			return $this->result( $manifest );
		}

		$records = array();
		foreach ( Entities::ALL as $entity ) {
			$records[ $entity ]      = $bundle->items( $entity );
			$this->counts[ $entity ] = count( $records[ $entity ] );
		}

		$this->collect_ids( $records );
		$this->check_references( $records, $manifest );
		$this->check_counts( $records, $manifest );

		return $this->result( $manifest );
	}

	/**
	 * The result.
	 *
	 * @param array<string, mixed>|null $manifest Manifest.
	 * @return array{errors: list<Issue>, warnings: list<Issue>, counts: array<string, int>, manifest: array<string, mixed>|null}
	 */
	private function result( ?array $manifest ): array {
		return array(
			'errors'   => $this->errors,
			'warnings' => $this->warnings,
			'counts'   => $this->counts,
			'manifest' => $manifest,
		);
	}

	/**
	 * Read and check `manifest.json`: version first, so a newer bundle gets the update message.
	 *
	 * @param Bundle $bundle Bundle.
	 * @return array<string, mixed>|null
	 */
	private function check_manifest( Bundle $bundle ): ?array {
		try {
			$manifest = $bundle->manifest();
		} catch ( BundleException $error ) {
			$this->error( 'manifest.json', null, $error->getMessage(), $error->error_code );
			return null;
		}

		$version = isset( $manifest['bundle_schema_version'] ) && is_scalar( $manifest['bundle_schema_version'] ) ? (string) $manifest['bundle_schema_version'] : '';
		$major   = (int) explode( '.', $version )[0];
		if ( $major > self::SUPPORTED_MAJOR ) {
			$this->error( 'manifest.json', null, self::newer_message(), 'newer_schema' );
			return null;
		}

		if ( ! $this->check_schema( $bundle, 'manifest', 'manifest.json' ) ) {
			return null;
		}

		if ( $major < self::SUPPORTED_MAJOR ) {
			/* translators: %s: bundle schema version. */
			$this->error( 'manifest.json', null, sprintf( __( 'Bundle schema %s is not supported', 'editorialorbit' ), $version ), 'unsupported_schema' );
			return null;
		}

		foreach ( (array) ( $manifest['options']['required_features'] ?? array() ) as $feature ) {
			if ( ! in_array( $feature, self::known_features(), true ) ) {
				$this->error( 'manifest.json', null, self::newer_message(), 'newer_schema' );
				return null;
			}
		}

		return $manifest;
	}

	/**
	 * Features this version understands.
	 *
	 * @return list<string>
	 */
	private static function known_features(): array {
		return array_values( self::KNOWN_FEATURES );
	}

	/**
	 * "Update EditorialOrbit to import this bundle" (EO-IMP-001).
	 */
	public static function newer_message(): string {
		return __( 'Update EditorialOrbit to import this bundle', 'editorialorbit' );
	}

	/**
	 * Check every listed file's size and sha256, and that nothing unlisted is present.
	 *
	 * @param Bundle               $bundle   Bundle.
	 * @param array<string, mixed> $manifest Manifest.
	 * @return array<string, true> Entities with a failed file.
	 */
	private function check_files( Bundle $bundle, array $manifest ): array {
		$listed = array( 'manifest.json' => true );
		$failed = array();

		foreach ( (array) $manifest['files'] as $file ) {
			$name   = (string) ( $file['path'] ?? '' );
			$entity = (string) ( $file['entity'] ?? '' );
			if ( isset( $listed[ $name ] ) ) {
				$this->error( $name, null, __( 'Listed twice in the manifest', 'editorialorbit' ), 'duplicate_file' );
				continue;
			}
			$listed[ $name ] = true;

			$path = $bundle->path( $name );
			if ( null === $path || ! is_file( $path ) ) {
				$this->error( $name, null, __( 'Listed in the manifest but missing from the bundle', 'editorialorbit' ), 'missing_file' );
				$failed[ $entity ] = true;
				continue;
			}
			if ( 'asset_file' !== $entity && 1 !== preg_match( '/^' . preg_quote( $entity, '/' ) . '(\.\d{4})?\.json$/', $name ) ) {
				/* translators: %s: entity name. */
				$this->error( $name, null, sprintf( __( 'File name does not match entity "%s"', 'editorialorbit' ), $entity ), 'invalid' );
				$failed[ $entity ] = true;
				continue;
			}

			$hash = hash_file( 'sha256', $path );
			if ( false === $hash || ! hash_equals( strtolower( (string) ( $file['sha256'] ?? '' ) ), $hash ) || filesize( $path ) !== (int) ( $file['bytes'] ?? -1 ) ) {
				if ( 'asset_file' === $entity ) {
					// A damaged file fails alone when it is copied (EO-IMP-007, R443).
					$this->warnings[] = new Issue( $name, null, __( 'checksum mismatch', 'editorialorbit' ), 'checksum_mismatch' );
				} else {
					$this->error( $name, null, __( 'checksum mismatch', 'editorialorbit' ), 'checksum_mismatch' );
					$failed[ $entity ] = true;
				}
			}
		}

		foreach ( $this->unpacked_files( $bundle->dir() ) as $name ) {
			if ( ! isset( $listed[ $name ] ) ) {
				$this->error( $name, null, __( 'File not listed in the manifest', 'editorialorbit' ), 'unlisted_file' );
			}
		}

		return $failed;
	}

	/**
	 * Every file under a folder, as relative names.
	 *
	 * @param string $dir Folder.
	 * @return list<string>
	 */
	private function unpacked_files( string $dir ): array {
		$out = array();
		if ( ! is_dir( $dir ) ) {
			return $out;
		}
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iterator as $file ) {
			if ( $file instanceof \SplFileInfo && $file->isFile() ) {
				$out[] = ltrim( str_replace( '\\', '/', substr( $file->getPathname(), strlen( $dir ) ) ), '/' );
			}
		}
		sort( $out, SORT_STRING );

		return $out;
	}

	/**
	 * Check one JSON file against its schema; each error names the file, record and field.
	 *
	 * @param Bundle $bundle Bundle.
	 * @param string $entity Entity, or `manifest`.
	 * @param string $name   File name.
	 */
	private function check_schema( Bundle $bundle, string $entity, string $name ): bool {
		$path = $bundle->path( $name );
		$json = null === $path || ! is_readable( $path ) ? '' : (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
		$data = json_decode( $json );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_object( $data ) ) {
			$this->error( $name, null, __( 'Not valid JSON', 'editorialorbit' ), 'invalid_json' );
			return false;
		}

		try {
			$result = $this->validator()->validate( $data, self::SCHEMA_PREFIX . $entity . '.schema.json' );
		} catch ( Throwable $error ) {
			/* translators: %s: error message. */
			$this->error( $name, null, sprintf( __( 'The schema check failed: %s', 'editorialorbit' ), $error->getMessage() ), 'schema' );
			return false;
		}
		if ( $result->isValid() ) {
			return true;
		}

		$error = $result->error();
		if ( null === $error ) {
			return true;
		}

		$records = isset( $data->records ) && is_array( $data->records ) ? $data->records : array();
		foreach ( ( new ErrorFormatter() )->format( $error, true ) as $pointer => $messages ) {
			$pointer   = (string) $pointer;
			$source_id = null;
			$field     = ltrim( $pointer, '/' );
			if ( 1 === preg_match( '#^/records/(\d+)(/.*)?$#', $pointer, $match ) ) {
				$record    = $records[ (int) $match[1] ] ?? null;
				$source_id = is_object( $record ) && isset( $record->source_id ) && is_scalar( $record->source_id ) ? (string) $record->source_id : 'record #' . ( (int) $match[1] + 1 );
				$field     = ltrim( $match[2] ?? '', '/' );
			}
			foreach ( (array) $messages as $message ) {
				$this->error( $name, $source_id, trim( $field . ': ' . (string) $message, ': ' ), 'schema' );
			}
		}

		return false;
	}

	/**
	 * The opis validator with our schemas.
	 */
	private function validator(): Validator {
		static $validators = array();
		if ( ! isset( $validators[ $this->schema_dir ] ) ) {
			$validator = new Validator();
			$validator->setMaxErrors( 20 );
			$validator->resolver()?->registerPrefix( self::SCHEMA_PREFIX, rtrim( $this->schema_dir, '/' ) . '/' );
			$validators[ $this->schema_dir ] = $validator;
		}

		return $validators[ $this->schema_dir ];
	}

	/**
	 * Index IDs and report duplicates.
	 *
	 * @param array<string, list<Item>> $records Records.
	 */
	private function collect_ids( array $records ): void {
		foreach ( array_merge( Entities::ALL, array( 'steps', 'label_terms', 'field_keys', 'label_types' ) ) as $kind ) {
			$this->ids[ $kind ] = array();
		}
		foreach ( $records as $entity => $items ) {
			foreach ( $items as $item ) {
				$id = (string) $item['record']['source_id'];
				if ( isset( $this->ids[ $entity ][ $id ] ) ) {
					/* translators: %s: entity name. */
					$this->error( $item['file'], $id, sprintf( __( 'Duplicate source_id in %s', 'editorialorbit' ), $entity ), 'duplicate_source_id' );
				}
				$this->ids[ $entity ][ $id ] = $id;
			}
		}
		foreach ( $records['workflows'] as $item ) {
			foreach ( (array) ( $item['record']['steps'] ?? array() ) as $step ) {
				$step_id = (string) ( $step['source_id'] ?? '' );
				if ( isset( $this->ids['steps'][ $step_id ] ) ) {
					/* translators: %s: step source ID. */
					$this->error( $item['file'], (string) $item['record']['source_id'], sprintf( __( 'Step %s is used twice', 'editorialorbit' ), $step_id ), 'duplicate_source_id' );
				}
				$this->ids['steps'][ $step_id ] = (string) $item['record']['source_id'];
			}
		}
		foreach ( $records['labels'] as $item ) {
			$slug                              = (string) ( $item['record']['slug'] ?? '' );
			$this->ids['label_types'][ $slug ] = $slug;
			foreach ( (array) ( $item['record']['terms'] ?? array() ) as $term ) {
				$this->ids['label_terms'][ (string) ( $term['source_id'] ?? '' ) ] = $slug;
			}
		}
		foreach ( $records['fields'] as $item ) {
			$key                             = (string) ( $item['record']['key'] ?? '' );
			$this->ids['field_keys'][ $key ] = $key;
		}
	}

	/**
	 * Check references between records.
	 *
	 * @param array<string, list<Item>> $records  Records.
	 * @param array<string, mixed>      $manifest Manifest.
	 */
	private function check_references( array $records, array $manifest ): void {
		$assets_included = (bool) ( $manifest['options']['includes_assets'] ?? true );
		$asset_files     = array();
		foreach ( (array) $manifest['files'] as $file ) {
			if ( 'asset_file' === ( $file['entity'] ?? null ) ) {
				$asset_files[ (string) $file['path'] ] = strtolower( (string) $file['sha256'] );
			}
		}

		foreach ( $records['labels'] as $item ) {
			foreach ( (array) ( $item['record']['terms'] ?? array() ) as $term ) {
				$this->ref( $item, 'label_terms', $term['parent_source_id'] ?? null, __( 'parent label', 'editorialorbit' ) );
			}
		}
		foreach ( $records['teams'] as $item ) {
			foreach ( (array) ( $item['record']['member_user_source_ids'] ?? array() ) as $user ) {
				$this->ref( $item, 'users', $user, __( 'user', 'editorialorbit' ) );
			}
		}
		foreach ( $records['workflows'] as $item ) {
			foreach ( (array) ( $item['record']['steps'] ?? array() ) as $step ) {
				foreach ( (array) ( $step['assignees'] ?? array() ) as $assignee ) {
					$this->ref( $item, 'users', $assignee['user_source_id'] ?? null, __( 'user', 'editorialorbit' ) );
					$this->ref( $item, 'teams', $assignee['team_source_id'] ?? null, __( 'team', 'editorialorbit' ) );
				}
			}
		}
		foreach ( $records['campaigns'] as $item ) {
			$record = $item['record'];
			$this->ref( $item, 'campaigns', $record['parent_source_id'] ?? null, __( 'parent campaign', 'editorialorbit' ) );
			$this->ref( $item, 'users', $record['owner_user_source_id'] ?? null, __( 'user', 'editorialorbit' ) );
			$this->check_labels_and_fields( $item );
			foreach ( (array) ( $record['attachment_asset_source_ids'] ?? array() ) as $asset ) {
				$this->ref( $item, 'assets', $asset, __( 'asset', 'editorialorbit' ), ! $assets_included );
			}
		}
		foreach ( $records['tasks'] as $item ) {
			$this->check_task( $item, $assets_included );
		}
		foreach ( $records['history'] as $item ) {
			$record = $item['record'];
			$this->ref( $item, 'tasks', $record['task_source_id'] ?? null, __( 'task', 'editorialorbit' ) );
			$this->ref( $item, 'steps', $record['step_source_id'] ?? null, __( 'step', 'editorialorbit' ) );
			$this->ref( $item, 'steps', $record['to_step_source_id'] ?? null, __( 'step', 'editorialorbit' ) );
			$this->ref( $item, 'users', $record['actor_user_source_id'] ?? null, __( 'user', 'editorialorbit' ) );
		}
		foreach ( $records['briefs'] as $item ) {
			$this->ref( $item, 'tasks', $item['record']['task_source_id'] ?? null, __( 'task', 'editorialorbit' ) );
			$this->ref( $item, 'users', $item['record']['author_user_source_id'] ?? null, __( 'user', 'editorialorbit' ) );
		}
		foreach ( $records['comments'] as $item ) {
			$record = $item['record'];
			$this->ref( $item, 'tasks', $record['task_source_id'] ?? null, __( 'task', 'editorialorbit' ) );
			$this->ref( $item, 'comments', $record['parent_source_id'] ?? null, __( 'parent comment', 'editorialorbit' ) );
			$this->ref( $item, 'users', $record['author_user_source_id'] ?? null, __( 'user', 'editorialorbit' ) );
			foreach ( (array) ( $record['mentions'] ?? array() ) as $user ) {
				$this->ref( $item, 'users', $user, __( 'user', 'editorialorbit' ) );
			}
		}
		foreach ( $records['assets'] as $item ) {
			$file = (array) ( $item['record']['file'] ?? array() );
			$path = (string) ( $file['path'] ?? '' );
			if ( ! isset( $asset_files[ $path ] ) ) {
				/* translators: %s: file path inside the bundle. */
				$this->error( $item['file'], (string) $item['record']['source_id'], sprintf( __( 'Asset file %s is not in the bundle', 'editorialorbit' ), $path ), 'missing_reference' );
			} elseif ( strtolower( (string) ( $file['sha256'] ?? '' ) ) !== $asset_files[ $path ] ) {
				$this->error( $item['file'], (string) $item['record']['source_id'], __( 'checksum mismatch', 'editorialorbit' ), 'checksum_mismatch' );
			}
			$this->check_labels_and_fields( $item );
		}
	}

	/**
	 * Task references.
	 *
	 * @param array<string, mixed> $item            Task.
	 * @param bool                 $assets_included Whether assets are in the bundle.
	 */
	private function check_task( array $item, bool $assets_included ): void {
		$record = $item['record'];
		$this->ref( $item, 'campaigns', $record['campaign_source_id'] ?? null, __( 'campaign', 'editorialorbit' ) );
		foreach ( (array) ( $record['linked_campaign_source_ids'] ?? array() ) as $campaign ) {
			$this->ref( $item, 'campaigns', $campaign, __( 'campaign', 'editorialorbit' ) );
		}
		foreach ( (array) ( $record['links'] ?? array() ) as $link ) {
			$this->ref( $item, 'tasks', $link['task_source_id'] ?? null, __( 'linked task', 'editorialorbit' ) );
		}
		foreach ( array( 'assignee_user_source_id', 'created_by_user_source_id' ) as $key ) {
			$this->ref( $item, 'users', $record[ $key ] ?? null, __( 'user', 'editorialorbit' ) );
		}
		foreach ( (array) ( $record['watcher_user_source_ids'] ?? array() ) as $user ) {
			$this->ref( $item, 'users', $user, __( 'user', 'editorialorbit' ) );
		}
		$content = is_array( $record['content'] ?? null ) ? $record['content'] : array();
		$this->ref( $item, 'assets', $content['featured_asset_source_id'] ?? null, __( 'featured image', 'editorialorbit' ), ! $assets_included );
		$this->check_labels_and_fields( $item );

		$run = $record['run'] ?? null;
		if ( ! is_array( $run ) ) {
			return;
		}
		$workflow = (string) ( $run['workflow_source_id'] ?? '' );
		if ( ! $this->ref( $item, 'workflows', $workflow, __( 'workflow', 'editorialorbit' ) ) || ! isset( $this->ids['workflows'][ $workflow ] ) ) {
			return;
		}
		$steps = array( $run['current_step_source_id'] ?? null );
		foreach ( (array) ( $run['step_states'] ?? array() ) as $state ) {
			$steps[] = $state['step_source_id'] ?? null;
		}
		foreach ( $steps as $step ) {
			if ( null === $step || '' === $step ) {
				continue;
			}
			if ( ( $this->ids['steps'][ (string) $step ] ?? null ) !== $workflow ) {
				/* translators: 1: step source ID, 2: workflow source ID. */
				$this->error( $item['file'], (string) $record['source_id'], sprintf( __( 'Step %1$s is not in workflow %2$s', 'editorialorbit' ), $step, $workflow ), 'missing_reference' );
			}
		}
	}

	/**
	 * Label term and field key references.
	 *
	 * @param array<string, mixed> $item Record.
	 */
	private function check_labels_and_fields( array $item ): void {
		$record = $item['record'];
		foreach ( (array) ( $record['labels'] ?? array() ) as $type => $terms ) {
			if ( ! isset( $this->ids['label_types'][ (string) $type ] ) ) {
				/* translators: %s: label type slug. */
				$this->missing( $item, sprintf( __( 'Missing label type reference (%s)', 'editorialorbit' ), $type ) );
				continue;
			}
			foreach ( (array) $terms as $term ) {
				if ( ( $this->ids['label_terms'][ (string) $term ] ?? null ) !== (string) $type && ! $this->on_site( 'label_terms', (string) $term ) ) {
					/* translators: 1: label type slug, 2: label source ID. */
					$this->missing( $item, sprintf( __( 'Missing label reference (%1$s %2$s)', 'editorialorbit' ), $type, $term ) );
				}
			}
		}
		foreach ( array_keys( (array) ( $record['fields'] ?? array() ) ) as $key ) {
			if ( ! isset( $this->ids['field_keys'][ (string) $key ] ) ) {
				/* translators: %s: field key. */
				$this->missing( $item, sprintf( __( 'Missing field reference (%s)', 'editorialorbit' ), $key ) );
			}
		}
	}

	/**
	 * Check one reference: inside the bundle, else on the site.
	 *
	 * @param array<string, mixed> $item  Record.
	 * @param string               $kind  Target kind.
	 * @param mixed                $id    Referenced ID (null means none).
	 * @param string               $label Plain name of the target.
	 * @param bool                 $soft  Only warn.
	 * @return bool Whether it resolved (or was empty).
	 */
	private function ref( array $item, string $kind, $id, string $label, bool $soft = false ): bool {
		if ( null === $id || '' === $id || ! is_scalar( $id ) ) {
			return true;
		}
		if ( isset( $this->ids[ $kind ][ (string) $id ] ) || $this->on_site( $kind, (string) $id ) ) {
			return true;
		}
		/* translators: 1: what is referenced (campaign, task…), 2: its source ID. */
		$this->missing( $item, sprintf( __( 'Missing %1$s reference (%2$s)', 'editorialorbit' ), $label, $id ), $soft );

		return false;
	}

	/**
	 * Whether a record of a kind was imported to this site before.
	 *
	 * @param string $kind Kind.
	 * @param string $id   Source ID.
	 */
	private function on_site( string $kind, string $id ): bool {
		if ( null === $this->map || ! isset( self::SITE_KINDS[ $kind ] ) ) {
			return false;
		}

		try {
			return null !== $this->map->find( $this->platform, self::SITE_KINDS[ $kind ], $id );
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/**
	 * Report an unresolved reference.
	 *
	 * @param array<string, mixed> $item   Record.
	 * @param string               $reason Reason.
	 * @param bool                 $soft   Only warn.
	 */
	private function missing( array $item, string $reason, bool $soft = false ): void {
		$id = (string) $item['record']['source_id'];
		if ( $soft || $this->partial ) {
			/* translators: %s: why a reference is missing. */
			$this->warnings[] = new Issue( $item['file'], $id, sprintf( __( '%s: it must already be on the site', 'editorialorbit' ), $reason ), 'missing_reference' );
			return;
		}
		$this->error( $item['file'], $id, $reason, 'missing_reference' );
	}

	/**
	 * Check the manifest counts.
	 *
	 * @param array<string, list<Item>> $records  Records.
	 * @param array<string, mixed>      $manifest Manifest.
	 */
	private function check_counts( array $records, array $manifest ): void {
		$counts = (array) ( $manifest['counts'] ?? array() );
		foreach ( Entities::ALL as $entity ) {
			$actual = count( $records[ $entity ] );
			if ( ! array_key_exists( $entity, $counts ) || (int) $counts[ $entity ] !== $actual ) {
				/* translators: 1: entity, 2: count in the manifest, 3: records in the bundle. */
				$this->error( 'manifest.json', null, sprintf( __( 'Count mismatch for %1$s: manifest says %2$s, bundle has %3$d', 'editorialorbit' ), $entity, (string) ( $counts[ $entity ] ?? '-' ), $actual ), 'count_mismatch' );
			}
		}
		$terms = count( $this->ids['label_terms'] );
		if ( isset( $counts['label_terms'] ) && (int) $counts['label_terms'] !== $terms ) {
			/* translators: 1: count in the manifest, 2: labels in the bundle. */
			$this->error( 'manifest.json', null, sprintf( __( 'Count mismatch for label_terms: manifest says %1$d, bundle has %2$d', 'editorialorbit' ), (int) $counts['label_terms'], $terms ), 'count_mismatch' );
		}
	}

	/**
	 * Add an error.
	 *
	 * @param string      $file      File.
	 * @param string|null $source_id Source ID.
	 * @param string      $reason    Reason.
	 * @param string      $code      Code.
	 */
	private function error( string $file, ?string $source_id, string $reason, string $code ): void {
		$this->errors[] = new Issue( $file, $source_id, $reason, $code );
	}
}

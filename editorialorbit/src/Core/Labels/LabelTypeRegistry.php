<?php
/**
 * Label types mapped to taxonomies (EO-SET-006, M1-T20).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Labels;

use EditorialOrbit\Core\Rest\RestError;
use WP_Taxonomy;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; the screens escape them where they show them.

defined( 'ABSPATH' ) || exit;

/**
 * Registers a taxonomy `eorb_lbl_<slug>` for every live label type on `init` (non-public by
 * default, `show_in_rest`, no core UI), or uses an existing taxonomy as-is when the type maps
 * one (`is_mapped`). Holds the rules for adding, changing and deleting types; deleting
 * unregisters the taxonomy and keeps its terms (data-model.md §3.13).
 */
class LabelTypeRegistry {

	/**
	 * Slug rule. 23 characters keeps `eorb_lbl_<slug>` within WordPress's 32-character
	 * taxonomy limit (R70; rest-api.md still says 25).
	 */
	public const SLUG_PATTERN = '/^[a-z0-9_]{1,23}$/';

	/**
	 * Longest name and helper text (data-model.md §3.13).
	 */
	public const NAME_MAX   = 100;
	public const HELPER_MAX = 255;

	/**
	 * Fields PATCH may change (rest-api.md: any POST field except `slug`, `map_taxonomy`).
	 *
	 * @var list<string>
	 */
	public const PATCHABLE = array(
		'name',
		'single_value',
		'required',
		'required_at_upload',
		'helper_text',
		'object_types',
		'is_public',
		'include_in_feeds',
		'show_by_default',
	);

	/**
	 * Boolean fields.
	 *
	 * @var list<string>
	 */
	private const FLAGS = array( 'single_value', 'required', 'required_at_upload', 'is_public', 'include_in_feeds', 'show_by_default' );

	/**
	 * Storage.
	 *
	 * @var LabelTypeRepository
	 */
	private LabelTypeRepository $types;

	/**
	 * Build the registry.
	 *
	 * @param LabelTypeRepository $types Storage.
	 */
	public function __construct( LabelTypeRepository $types ) {
		$this->types = $types;
	}

	/**
	 * Register the taxonomies on `init` (hooks.md), or now when `init` has already run.
	 */
	public function register(): void {
		if ( did_action( 'init' ) ) {
			$this->register_taxonomies();
			return;
		}

		add_action( 'init', array( $this, 'register_taxonomies' ), 10 );
	}

	/**
	 * `init`: register the taxonomy of every live, non-mapped label type.
	 */
	public function register_taxonomies(): void {
		foreach ( $this->types->all() as $type ) {
			if ( ! $type->is_mapped ) {
				$this->register_taxonomy( $type );
			}
		}
	}

	/**
	 * Register one type's taxonomy for its post types. `task` and `campaign` labels are
	 * stored in `eorb_object_terms`, so they aren't object types of the taxonomy.
	 *
	 * @param LabelType $type Label type.
	 */
	public function register_taxonomy( LabelType $type ): void {
		if ( $type->is_mapped ) {
			return;
		}

		register_taxonomy( $type->taxonomy, $type->post_types(), $this->taxonomy_args( $type ) );
	}

	/**
	 * `register_taxonomy()` arguments, filtered by `eorb_label_type_args` (hooks.md).
	 *
	 * @param LabelType $type Label type.
	 * @return array<string, mixed>
	 */
	public function taxonomy_args( LabelType $type ): array {
		$args = array(
			'labels'             => array(
				'name'          => $type->name,
				'singular_name' => $type->name,
			),
			'description'        => $type->helper_text,
			'public'             => $type->is_public,
			'publicly_queryable' => $type->is_public,
			'hierarchical'       => false,
			'show_ui'            => false,
			'show_in_menu'       => false,
			'show_in_nav_menus'  => false,
			'show_tagcloud'      => false,
			'show_in_quick_edit' => false,
			'show_admin_column'  => false,
			'show_in_rest'       => true,
			'query_var'          => $type->is_public ? $type->taxonomy : false,
			'rewrite'            => false,
		);

		/**
		 * Filters the arguments a label type's taxonomy is registered with.
		 *
		 * @param array<string, mixed> $args register_taxonomy() arguments.
		 * @param LabelType            $type The label type.
		 */
		return (array) apply_filters( 'eorb_label_type_args', $args, $type );
	}

	/**
	 * Live types, optionally only those that apply to an object type.
	 *
	 * @param string $object_type Post type, `task` or `campaign`; '' for all.
	 * @return list<LabelType>
	 */
	public function all( string $object_type = '' ): array {
		$types = $this->types->all();

		if ( '' === $object_type ) {
			return $types;
		}

		return array_values( array_filter( $types, static fn( LabelType $type ): bool => $type->applies_to( $object_type ) ) );
	}

	/**
	 * One live type.
	 *
	 * @param int $id ID.
	 */
	public function find( int $id ): ?LabelType {
		return $this->types->find( $id );
	}

	/**
	 * The taxonomy's REST base (`categories` for Categories), for the UI's term pickers.
	 *
	 * @param LabelType $type Label type.
	 */
	public function rest_base( LabelType $type ): string {
		$taxonomy = get_taxonomy( $type->taxonomy );

		if ( $taxonomy instanceof WP_Taxonomy && is_string( $taxonomy->rest_base ) && '' !== $taxonomy->rest_base ) {
			return $taxonomy->rest_base;
		}

		return $type->taxonomy;
	}

	/**
	 * Add a label type and register its taxonomy (or map an existing one).
	 *
	 * @param array<string, mixed> $input Request fields (rest-api.md `POST /label-types`).
	 * @throws RestError `400 rest_invalid_param` with per-field messages.
	 */
	public function create( array $input ): LabelType {
		$errors = array();
		$fields = $this->clean( $input, $errors, true );

		$slug = isset( $input['slug'] ) && is_string( $input['slug'] ) ? $input['slug'] : '';
		if ( 1 !== preg_match( self::SLUG_PATTERN, $slug ) ) {
			$errors['slug'] = __( 'Use 1 to 23 lower-case letters, numbers or underscores.', 'editorialorbit' );
		} elseif ( $this->types->slug_taken( $slug ) ) {
			$errors['slug'] = __( 'Another label type already uses this slug.', 'editorialorbit' );
		}

		$map = isset( $input['map_taxonomy'] ) && is_string( $input['map_taxonomy'] ) ? trim( $input['map_taxonomy'] ) : '';
		if ( '' !== $map ) {
			$problem = $this->mapping_problem( $map );
			if ( null !== $problem ) {
				$errors['map_taxonomy'] = $problem;
			}
			$taxonomy = $map;
		} else {
			$taxonomy = LabelType::taxonomy_for( $slug );
			if ( ! isset( $errors['slug'] ) && taxonomy_exists( $taxonomy ) ) {
				$errors['slug'] = __( 'Another label type already uses this slug.', 'editorialorbit' );
			}
		}

		if ( array() !== $errors ) {
			self::fail( $errors );
		}

		$fields['slug']      = $slug;
		$fields['taxonomy']  = $taxonomy;
		$fields['is_mapped'] = '' !== $map;
		$fields['position']  = $this->types->max_position() + 1;

		$id   = $this->types->insert( $fields );
		$type = $this->types->find( $id );

		if ( null === $type ) {
			throw new RestError( 'eorb_not_found', __( 'We couldn\'t find that.', 'editorialorbit' ), 404 );
		}

		$this->register_taxonomy( $type );

		return $type;
	}

	/**
	 * Change a label type. `slug` and `map_taxonomy` can't change; sending the same values
	 * back is fine.
	 *
	 * @param int                  $id    ID.
	 * @param array<string, mixed> $input Request fields.
	 * @throws RestError `404 eorb_not_found`, `400 rest_invalid_param`.
	 */
	public function update( int $id, array $input ): LabelType {
		$type = $this->types->find( $id );
		if ( null === $type ) {
			throw new RestError( 'eorb_not_found', __( 'We couldn\'t find that.', 'editorialorbit' ), 404 );
		}

		$errors = array();

		if ( isset( $input['slug'] ) && $input['slug'] !== $type->slug ) {
			$errors['slug'] = __( 'The slug can\'t be changed.', 'editorialorbit' );
		}

		if ( isset( $input['map_taxonomy'] ) && '' !== $input['map_taxonomy'] && ( ! $type->is_mapped || $input['map_taxonomy'] !== $type->taxonomy ) ) {
			$errors['map_taxonomy'] = __( 'The taxonomy can\'t be changed. Add a new label type instead.', 'editorialorbit' );
		}

		$fields = $this->clean( array_intersect_key( $input, array_flip( self::PATCHABLE ) ), $errors, false );

		if ( array() !== $errors ) {
			self::fail( $errors );
		}

		if ( array() !== $fields ) {
			$this->types->update( $id, $fields );
		}

		$updated = $this->types->find( $id ) ?? $type;

		if ( ! $updated->is_mapped ) {
			unregister_taxonomy( $updated->taxonomy );
			$this->register_taxonomy( $updated );
		}

		return $updated;
	}

	/**
	 * Delete a label type: unregister its taxonomy (never a mapped one) and keep every term.
	 *
	 * @param int $id ID.
	 * @return int How many terms the taxonomy keeps.
	 * @throws RestError `404 eorb_not_found`.
	 */
	public function delete( int $id ): int {
		$type = $this->types->find( $id );
		if ( null === $type ) {
			throw new RestError( 'eorb_not_found', __( 'We couldn\'t find that.', 'editorialorbit' ), 404 );
		}

		if ( ! $type->is_mapped && ! taxonomy_exists( $type->taxonomy ) ) {
			$this->register_taxonomy( $type );
		}

		$kept = self::term_count( $type->taxonomy );

		$this->types->soft_delete( $id );

		if ( ! $type->is_mapped && taxonomy_exists( $type->taxonomy ) ) {
			unregister_taxonomy( $type->taxonomy );
		}

		return $kept;
	}

	/**
	 * Object types a label type may target: post types with a UI (Media included, EO-LIB-003)
	 * plus `task` and `campaign`.
	 *
	 * @return list<string>
	 */
	public static function allowed_object_types(): array {
		$post_types = get_post_types( array( 'show_ui' => true ), 'names' );
		$post_types = array_map( 'strval', array_values( $post_types ) );

		return array_values( array_unique( array_merge( $post_types, array( 'attachment' ), LabelType::OWN_OBJECT_TYPES ) ) );
	}

	/**
	 * Why a taxonomy can't be mapped, or null when it can.
	 *
	 * @param string $taxonomy Taxonomy name.
	 */
	public function mapping_problem( string $taxonomy ): ?string {
		$object = get_taxonomy( $taxonomy );

		if ( ! $object instanceof WP_Taxonomy || str_starts_with( $taxonomy, LabelType::TAXONOMY_PREFIX ) || ( ! $object->public && ! $object->show_ui ) ) {
			return __( 'Choose a taxonomy that exists on this site.', 'editorialorbit' );
		}

		if ( null !== $this->types->find_by_taxonomy( $taxonomy ) ) {
			return __( 'Another label type already uses this taxonomy.', 'editorialorbit' );
		}

		return null;
	}

	/**
	 * Validate and normalise the shared fields.
	 *
	 * @param array<string, mixed>  $input    Request fields.
	 * @param array<string, string> $errors   Field => message, added to.
	 * @param bool                  $creating Whether `name` is required and defaults apply.
	 * @return array<string, mixed> Column => value.
	 */
	private function clean( array $input, array &$errors, bool $creating ): array {
		$fields = array();

		if ( $creating || array_key_exists( 'name', $input ) ) {
			$name = isset( $input['name'] ) && is_string( $input['name'] ) ? sanitize_text_field( $input['name'] ) : '';
			if ( '' === $name || mb_strlen( $name ) > self::NAME_MAX ) {
				$errors['name'] = __( 'Enter a name of up to 100 characters.', 'editorialorbit' );
			}
			$fields['name'] = $name;
		}

		if ( $creating || array_key_exists( 'helper_text', $input ) ) {
			$helper = isset( $input['helper_text'] ) && is_string( $input['helper_text'] ) ? sanitize_text_field( $input['helper_text'] ) : '';
			if ( mb_strlen( $helper ) > self::HELPER_MAX ) {
				$errors['helper_text'] = __( 'Keep the helper text to 255 characters.', 'editorialorbit' );
			}
			$fields['helper_text'] = $helper;
		}

		if ( $creating || array_key_exists( 'object_types', $input ) ) {
			$raw     = $input['object_types'] ?? array();
			$types   = is_array( $raw ) ? array_values( array_unique( array_map( 'strval', array_filter( $raw, 'is_scalar' ) ) ) ) : null;
			$allowed = self::allowed_object_types();

			if ( null === $types || array() !== array_diff( $types, $allowed ) ) {
				$errors['object_types'] = __( 'Choose post types that exist on this site, tasks or campaigns.', 'editorialorbit' );
			}
			$fields['object_types'] = $types ?? array();
		}

		foreach ( self::FLAGS as $flag ) {
			if ( array_key_exists( $flag, $input ) ) {
				$fields[ $flag ] = (bool) rest_sanitize_boolean( is_scalar( $input[ $flag ] ) ? (string) $input[ $flag ] : '' );
			} elseif ( $creating ) {
				$fields[ $flag ] = false;
			}
		}

		return $fields;
	}

	/**
	 * Terms in a taxonomy, empty ones included.
	 *
	 * @param string $taxonomy Taxonomy name.
	 */
	private static function term_count( string $taxonomy ): int {
		if ( ! taxonomy_exists( $taxonomy ) ) {
			return 0;
		}

		$count = wp_count_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
			)
		);

		return is_numeric( $count ) ? (int) $count : 0;
	}

	/**
	 * Stop with `400 rest_invalid_param` and per-field messages in `data.params`.
	 *
	 * @param array<string, string> $errors Field => message.
	 * @throws RestError Always.
	 */
	private static function fail( array $errors ): never {
		throw new RestError(
			'rest_invalid_param',
			/* translators: %s: comma-separated field names. */
			sprintf( __( 'Invalid parameter(s): %s', 'editorialorbit' ), implode( ', ', array_keys( $errors ) ) ),
			400,
			array( 'params' => $errors )
		);
	}
}

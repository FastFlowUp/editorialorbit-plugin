<?php
/**
 * Custom fields as native WordPress custom fields: registration with `register_post_meta`
 * and the existing custom fields a field can adopt (EO-SET-019).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Fields;

defined( 'ABSPATH' ) || exit;

/**
 * - register(): on `init`, every active field is registered for each of its post types with
 *   the type and schema of its values, `single`, `show_in_rest` (so `wp/v2` reads and writes
 *   it), an `auth_callback` of `edit_post`, and revisions when the post type keeps them. A key
 *   some other code already registered is left as it is. A post type without
 *   `custom-fields` support gets it, because `wp/v2` only shows meta for those (R890).
 * - candidates(): the custom fields already in use on the post types that a field can adopt
 *   (`a-z0-9_`, a leading underscore allowed, WordPress's and EditorialOrbit's own keys and
 *   keys already used by a field left out), and the ACF field groups when ACF is on (R891).
 */
class PostMetaFields {

	/**
	 * Keys no field may use: WordPress's own and EditorialOrbit's.
	 *
	 * @var list<string>
	 */
	public const RESERVED_KEYS = array( '_edit_lock', '_edit_last', '_thumbnail_id', '_pingme', '_encloseme', 'enclosure', 'footnotes', '_format', '_menu_order' );

	/**
	 * Key prefixes no field may use.
	 *
	 * @var list<string>
	 */
	public const RESERVED_PREFIXES = array( '_wp_', 'wp_', '_eorb_', 'eorb_', '_oembed_', '_menu_item_', '_customize_', '_transient_', '_site_transient_' );

	/**
	 * Adoptable key: `a-z0-9_`, may start with an underscore (R890).
	 */
	public const ADOPT_PATTERN = '/^_?[a-z0-9][a-z0-9_]{0,62}$/';

	/**
	 * The keys this class registered, by post type: meta key => field ID.
	 *
	 * @var array<string, array<string, int>>
	 */
	private static array $registered = array();

	/**
	 * Build the service.
	 *
	 * @param FieldRepository     $fields Definitions.
	 * @param FieldValues         $values Meta keys.
	 * @param FieldMetaRepository $meta   Keys in use.
	 * @param AcfBridge           $acf    ACF.
	 */
	public function __construct( private FieldRepository $fields, private FieldValues $values, private FieldMetaRepository $meta, private AcfBridge $acf ) {}

	/**
	 * Whether a key belongs to WordPress or EditorialOrbit.
	 *
	 * @param string $key Meta key.
	 */
	public static function is_reserved( string $key ): bool {
		if ( in_array( $key, self::RESERVED_KEYS, true ) ) {
			return true;
		}
		foreach ( self::RESERVED_PREFIXES as $prefix ) {
			if ( str_starts_with( $key, $prefix ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * `init`: register every active field's custom field on its post types.
	 */
	public function register(): void {
		foreach ( $this->registrations() as $item ) {
			foreach ( $item['post_types'] as $post_type ) {
				if ( ! post_type_exists( $post_type ) || registered_meta_key_exists( 'post', $item['key'], $post_type ) ) {
					continue;
				}
				if ( ! post_type_supports( $post_type, 'custom-fields' ) ) {
					add_post_type_support( $post_type, 'custom-fields' );
				}
				register_post_meta( $post_type, $item['key'], self::args_for( $item['type'], $item['label'], $post_type ) );
				self::$registered[ $post_type ][ $item['key'] ] = $item['id'];
				add_filter( 'rest_prepare_' . $post_type, array( self::class, 'hide_from_readers' ), 10, 2 );
			}
		}
	}

	/**
	 * What register() needs for every active field with post types: `{id, key (meta key),
	 * post_types, type, label}`. Kept in the autoloaded `eorb_field_meta_map` (rebuilt when a
	 * field is saved or deleted, an ACF field is saved, or ACF is switched on or off), so a
	 * front-end request registers the fields without reading the fields table or ACF.
	 *
	 * @return list<array{id: int, key: string, post_types: list<string>, type: string, label: string}>
	 */
	public function registrations(): array {
		$acf    = $this->acf->is_active();
		$stored = get_option( FieldRepository::META_MAP_OPTION );
		if ( is_array( $stored ) && ( $stored['acf'] ?? null ) === $acf && is_array( $stored['fields'] ?? null ) ) {
			$list = array();
			foreach ( $stored['fields'] as $item ) {
				if ( is_array( $item ) && is_string( $item['key'] ?? null ) && is_array( $item['post_types'] ?? null ) ) {
					$list[] = array(
						'id'         => (int) ( $item['id'] ?? 0 ),
						'key'        => $item['key'],
						'post_types' => array_values( array_map( 'strval', $item['post_types'] ) ),
						'type'       => (string) ( $item['type'] ?? Field::TEXT ),
						'label'      => (string) ( $item['label'] ?? '' ),
					);
				}
			}
			return $list;
		}

		$list = array();
		foreach ( $this->fields->all() as $field ) {
			if ( ! $field->is_active || array() === $field->post_types ) {
				continue;
			}
			$list[] = array(
				'id'         => $field->id,
				'key'        => $this->values->meta_key( $field ),
				'post_types' => array_values( $field->post_types ),
				'type'       => $field->type,
				'label'      => $field->label,
			);
		}
		update_option(
			FieldRepository::META_MAP_OPTION,
			array(
				'acf'    => $acf,
				'fields' => $list,
			),
			true
		);

		return $list;
	}

	/**
	 * `rest_prepare_{post_type}`: field values are editorial data, so `wp/v2` shows them only to
	 * people who can edit the post (any context); visitors and people who can only read the post
	 * don't see them, unless `eorb_field_public_in_rest` makes a field public (R921).
	 *
	 * @param mixed $response Response.
	 * @param mixed $post     Post.
	 * @return mixed
	 */
	public static function hide_from_readers( $response, $post ) {
		if ( ! $response instanceof \WP_REST_Response || ! $post instanceof \WP_Post || current_user_can( 'edit_post', $post->ID ) ) {
			return $response;
		}
		$data = $response->get_data();
		if ( ! is_array( $data ) || ! is_array( $data['meta'] ?? null ) ) {
			return $response;
		}
		$fields = null;
		foreach ( self::$registered[ $post->post_type ] ?? array() as $key => $field_id ) {
			$fields ??= \EditorialOrbit\Plugin::instance()->container()->get( FieldRepository::class );
			$field    = $fields->find( $field_id );
			if ( null === $field ) {
				unset( $data['meta'][ $key ] );
				continue;
			}
			/**
			 * Filters whether visitors see a field's value in `wp/v2` (M9 security review, R921).
			 *
			 * @param bool   $public Default false: only people who can edit the post see it.
			 * @param string $key    Meta key.
			 * @param Field  $field  Field.
			 * @param \WP_Post $post Post.
			 */
			if ( ! (bool) apply_filters( 'eorb_field_public_in_rest', false, $key, $field, $post ) ) {
				unset( $data['meta'][ $key ] );
			}
		}
		$response->set_data( $data );

		return $response;
	}

	/**
	 * `register_post_meta()` arguments for a field.
	 *
	 * @param Field  $field     Field.
	 * @param string $post_type Post type.
	 * @return array<string, mixed>
	 */
	public static function args( Field $field, string $post_type ): array {
		return self::args_for( $field->type, $field->label, $post_type );
	}

	/**
	 * `register_post_meta()` arguments for a field type and label.
	 *
	 * @param string $type      Field type.
	 * @param string $label     Field label.
	 * @param string $post_type Post type.
	 * @return array<string, mixed>
	 */
	public static function args_for( string $type, string $label, string $post_type ): array {
		$schema = self::schema_for( $type );

		return array(
			'type'              => $schema['type'],
			'description'       => $label,
			'single'            => true,
			'show_in_rest'      => array( 'schema' => $schema ),
			'auth_callback'     => static function ( $allowed, $meta_key, $post_id, $user_id ): bool {
				unset( $allowed, $meta_key );
				return user_can( (int) $user_id, 'edit_post', (int) $post_id );
			},
			'revisions_enabled' => post_type_supports( $post_type, 'revisions' ),
		);
	}

	/**
	 * The REST schema of a field's value.
	 *
	 * @param Field $field Field.
	 * @return array<string, mixed>
	 */
	public static function schema( Field $field ): array {
		return self::schema_for( $field->type );
	}

	/**
	 * The REST schema of a field type's values.
	 *
	 * @param string $type Field type.
	 * @return array<string, mixed>
	 */
	public static function schema_for( string $type ): array {
		switch ( $type ) {
			case Field::NUMBER:
				return array( 'type' => 'number' );
			case Field::CHECKBOX:
				return array( 'type' => 'boolean' );
			case Field::IMAGE:
				return array( 'type' => 'integer' );
			case Field::MULTI_SELECT:
				return array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				);
			default:
				return array( 'type' => 'string' );
		}
	}

	/**
	 * What a field can adopt on the post types: `{custom_fields: [{key, posts, type, choices[]}],
	 * acf: {active, groups: [{key, title, fields: [{key, name, label, acf_type, type, choices[], used}]}]}}`.
	 * `type` is a guess from the values (custom fields) or ACF's type mapped to ours (null:
	 * can't be used).
	 *
	 * @param string[] $post_types Post types.
	 * @return array<string, mixed>
	 */
	public function candidates( array $post_types ): array {
		$used = array();
		foreach ( $this->fields->all() as $field ) {
			$used[] = $this->values->meta_key( $field );
			if ( null !== $field->acf_field_key ) {
				$used[] = $field->acf_field_key;
			}
		}

		$acf_names = array();
		$groups    = array();
		foreach ( $this->acf->groups( $post_types ) as $group ) {
			$fields = array();
			foreach ( $group['fields'] as $acf_field ) {
				$acf_names[] = $acf_field['name'];
				$fields[]    = $acf_field + array(
					'used'      => in_array( $acf_field['name'], $used, true ) || in_array( $acf_field['key'], $used, true ),
					'adoptable' => null !== $acf_field['type'] && 1 === preg_match( self::ADOPT_PATTERN, $acf_field['name'] ) && ! self::is_reserved( $acf_field['name'] ),
				);
			}
			$groups[] = array(
				'key'    => $group['key'],
				'title'  => $group['title'],
				'fields' => $fields,
			);
		}

		$custom = array();
		foreach ( $this->meta->keys_in_use( $post_types ) as $row ) {
			$key = $row['key'];
			// ACF fields are listed with their group; their `_name` references never show.
			if ( in_array( $key, $used, true ) || in_array( $key, $acf_names, true ) || self::is_reserved( $key ) || 1 !== preg_match( self::ADOPT_PATTERN, $key ) ) {
				continue;
			}
			$guess    = self::guess( $row['samples'] );
			$custom[] = array(
				'key'     => $key,
				'posts'   => $row['posts'],
				'type'    => $guess['type'],
				'choices' => $guess['choices'],
				'example' => self::example( $row['samples'] ),
			);
			if ( count( $custom ) >= FieldMetaRepository::KEYS_LIMIT ) {
				break;
			}
		}

		return array(
			'custom_fields' => $custom,
			'acf'           => array(
				'active' => $this->acf->is_active(),
				'groups' => $groups,
			),
		);
	}

	/**
	 * Whether a meta key is in use on posts of the post types.
	 *
	 * @param string   $key        Meta key.
	 * @param string[] $post_types Post types.
	 */
	public function in_use( string $key, array $post_types ): bool {
		return ( $this->meta->counts( array( $key ), $post_types )[ $key ] ?? 0 ) > 0;
	}

	/**
	 * A type (and choices) guessed from sample values: lists → pick several, 0/1 → yes / no,
	 * numbers, dates, links, long text, else text.
	 *
	 * @param string[] $samples Sample stored values.
	 * @return array{type: string, choices: list<string>}
	 */
	public static function guess( array $samples ): array {
		$samples = array_values( array_filter( $samples, static fn( $value ): bool => '' !== (string) $value ) );
		$type    = Field::TEXT;
		$choices = array();
		if ( array() === $samples ) {
			return array(
				'type'    => $type,
				'choices' => $choices,
			);
		}

		$all = static fn( callable $test ): bool => array() === array_filter( $samples, static fn( $value ): bool => ! $test( (string) $value ) );

		if ( $all( static fn( string $value ): bool => is_array( self::unserialised( $value ) ) ) ) {
			$type = Field::MULTI_SELECT;
			foreach ( $samples as $value ) {
				foreach ( (array) self::unserialised( (string) $value ) as $item ) {
					if ( is_scalar( $item ) && '' !== (string) $item && ! in_array( (string) $item, $choices, true ) ) {
						$choices[] = (string) $item;
					}
				}
			}
		} elseif ( $all( static fn( string $value ): bool => in_array( $value, array( '0', '1' ), true ) ) ) {
			$type = Field::CHECKBOX;
		} elseif ( $all( 'is_numeric' ) ) {
			$type = Field::NUMBER;
		} elseif ( $all( static fn( string $value ): bool => 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) ) {
			$type = Field::DATE;
		} elseif ( $all( static fn( string $value ): bool => 1 === preg_match( '#^https?://#i', $value ) ) ) {
			$type = Field::URL;
		} elseif ( ! $all( static fn( string $value ): bool => mb_strlen( $value ) <= 120 && ! str_contains( $value, "\n" ) ) ) {
			$type = Field::TEXTAREA;
		}

		return array(
			'type'    => $type,
			'choices' => array_slice( $choices, 0, FieldService::CHOICES_MAX ),
		);
	}

	/**
	 * One short example value, for the list.
	 *
	 * @param string[] $samples Sample stored values.
	 */
	private static function example( array $samples ): string {
		foreach ( $samples as $value ) {
			$value = self::unserialised( (string) $value );
			$text  = is_array( $value ) ? implode( ', ', array_filter( $value, 'is_scalar' ) ) : ( is_scalar( $value ) ? (string) $value : '' );
			$text  = trim( wp_strip_all_tags( $text ) );
			if ( '' !== $text ) {
				return mb_strlen( $text ) > 60 ? mb_substr( $text, 0, 59 ) . '…' : $text;
			}
		}

		return '';
	}

	/**
	 * A stored value, unserialised when it is serialised (never into objects).
	 *
	 * @param string $value Stored value.
	 * @return mixed
	 */
	private static function unserialised( string $value ) {
		if ( ! is_serialized( $value ) ) {
			return $value;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- sample values only; objects are refused.
		$data = @unserialize( trim( $value ), array( 'allowed_classes' => false ) );

		return false === $data && 'b:0;' !== $value ? $value : $data;
	}
}

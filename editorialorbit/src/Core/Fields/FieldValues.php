<?php
/**
 * Custom field values on tasks and campaigns: check, read and write (EO-SET-007).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Fields;

use EditorialOrbit\Support\Json;

defined( 'ABSPATH' ) || exit;

/**
 * Values go out typed: text, long text, date, URL and dropdown as strings, number as int or
 * float, checkbox as bool, multi-select as a list of strings, image as an attachment ID, and
 * null when empty.
 *
 * Where a value lives (EO-SET-019, R890):
 * - a task with a linked post: a native WordPress custom field (post meta) on that post under
 *   meta_key(), so `get_post_meta()`, `wp/v2` and every integration read it. Multi-select is
 *   an array, an image the attachment ID, a checkbox '1' or '0', a date `Y-m-d` (`Ymd` for an
 *   ACF date picker, R891).
 * - a task without a post yet: a row in `eorb_field_values` ("held"); move_to_post() writes it
 *   to the post when one is created or linked, and hold_from_post() keeps a copy when the post
 *   is unlinked.
 * - a campaign (not a post): a row in `eorb_field_values`, as before.
 * While the one-off move (FieldValueMover) has not reached a linked task, a post without the
 * custom field falls back to the task's row, so nothing is missing in between.
 */
class FieldValues {

	/**
	 * Definitions.
	 *
	 * @var FieldRepository
	 */
	private FieldRepository $fields;

	/**
	 * Stored values.
	 *
	 * @var FieldValueRepository
	 */
	private FieldValueRepository $values;

	/**
	 * ACF.
	 *
	 * @var AcfBridge
	 */
	private AcfBridge $acf;

	/**
	 * Post meta queries (counts, filters).
	 *
	 * @var FieldMetaRepository
	 */
	private FieldMetaRepository $meta;

	/**
	 * Stored values read in this request: `"{object_type}:{id}"` → field ID → stored text.
	 *
	 * @var array<string, array<int, string>>
	 */
	private array $cache = array();

	/**
	 * Build the service.
	 *
	 * @param FieldRepository      $fields Definitions.
	 * @param FieldValueRepository $values Stored values.
	 * @param AcfBridge            $acf    ACF.
	 * @param FieldMetaRepository  $meta   Post meta queries.
	 */
	public function __construct( FieldRepository $fields, FieldValueRepository $values, AcfBridge $acf, ?FieldMetaRepository $meta = null ) {
		$this->fields = $fields;
		$this->values = $values;
		$this->acf    = $acf;
		$this->meta   = $meta ?? new FieldMetaRepository();
	}

	/**
	 * The custom field (meta key) a field's value is kept under on a post: its key, or for an
	 * older "Use ACF field" field the ACF field's name (R891).
	 *
	 * @param Field $field Field.
	 */
	public function meta_key( Field $field ): string {
		if ( null === $field->acf_field_key || Field::SOURCE_ACF === $field->source ) {
			return $field->key;
		}

		return $this->acf->name_for( $field->acf_field_key ) ?? $field->key;
	}

	/**
	 * Whether an object's values are post meta: a task with a linked post.
	 *
	 * @param string   $object_type `task` or `campaign`.
	 * @param int|null $post_id     Linked post.
	 */
	public static function on_post( string $object_type, ?int $post_id ): bool {
		return 'task' === $object_type && null !== $post_id && $post_id > 0;
	}

	/**
	 * Active fields on an object: a task of a post type, or a campaign.
	 *
	 * @param string $object_type `task` or `campaign`.
	 * @param string $post_type   The task's post type.
	 * @return list<Field>
	 */
	public function fields_for( string $object_type, string $post_type = '' ): array {
		return array_values(
			array_filter(
				$this->fields->all(),
				static fn( Field $field ): bool => $field->is_active && $field->applies_to( $object_type, $post_type )
			)
		);
	}

	/**
	 * Load the stored values of many objects at once (a page of the list).
	 *
	 * @param string $object_type `task` or `campaign`.
	 * @param int[]  $object_ids  IDs.
	 */
	public function prime( string $object_type, array $object_ids ): void {
		$missing = array_values( array_filter( $object_ids, fn( int $id ): bool => ! isset( $this->cache[ $object_type . ':' . $id ] ) ) );
		if ( array() === $missing ) {
			return;
		}

		$found = $this->values->for_objects( $object_type, $missing );
		foreach ( $missing as $id ) {
			$this->cache[ $object_type . ':' . $id ] = $found[ $id ] ?? array();
		}
	}

	/**
	 * Drop the request cache for an object, or for everything.
	 *
	 * @param string|null $object_type `task` or `campaign`.
	 * @param int|null    $object_id   ID.
	 */
	public function forget( ?string $object_type = null, ?int $object_id = null ): void {
		if ( null === $object_type || null === $object_id ) {
			$this->cache = array();
			return;
		}
		unset( $this->cache[ $object_type . ':' . $object_id ] );
	}

	/**
	 * The values of an object's active fields, by key (null when empty).
	 *
	 * @param string   $object_type `task` or `campaign`.
	 * @param int      $object_id   ID.
	 * @param string   $post_type   The task's post type.
	 * @param int|null $post_id     The task's linked post.
	 * @return array<string, mixed>
	 */
	public function values_for( string $object_type, int $object_id, string $post_type = '', ?int $post_id = null ): array {
		$out = array();
		foreach ( $this->fields_for( $object_type, $post_type ) as $field ) {
			$out[ $field->key ] = $this->value_of( $field, $object_type, $object_id, $post_id );
		}

		return $out;
	}

	/**
	 * One field's value on an object.
	 *
	 * @param Field    $field       Field.
	 * @param string   $object_type `task` or `campaign`.
	 * @param int      $object_id   ID.
	 * @param int|null $post_id     The task's linked post (its custom fields hold the value).
	 * @return mixed
	 */
	public function value_of( Field $field, string $object_type, int $object_id, ?int $post_id = null ) {
		if ( self::on_post( $object_type, $post_id ) ) {
			$key = $this->meta_key( $field );
			if ( metadata_exists( 'post', (int) $post_id, $key ) ) {
				return self::from_meta( $field, get_post_meta( (int) $post_id, $key, true ) );
			}
			if ( $object_id <= 0 ) {
				return null;
			}
			// Not moved yet (FieldValueMover): the task's row still has it.
		}

		$this->prime( $object_type, array( $object_id ) );
		$stored = $this->cache[ $object_type . ':' . $object_id ][ $field->id ] ?? null;

		return null === $stored ? null : self::decode( $field, $stored );
	}

	/**
	 * Check a `fields` object from a write. Returns the normalised values by key (null clears)
	 * and one message per bad key, as `fields.<key>`.
	 *
	 * @param mixed  $input       The `fields` parameter.
	 * @param string $object_type `task` or `campaign`.
	 * @param string $post_type   The task's post type.
	 * @return array{values: array<string, mixed>, errors: array<string, string>}
	 */
	public function check( $input, string $object_type, string $post_type = '' ): array {
		$values = array();
		$errors = array();

		if ( ! is_array( $input ) ) {
			return array(
				'values' => array(),
				'errors' => array( 'fields' => __( 'Send the fields as an object of key and value.', 'editorialorbit' ) ),
			);
		}

		foreach ( $input as $key => $raw ) {
			$key   = (string) $key;
			$field = $this->fields->find_by_key( $key );
			if ( null === $field ) {
				$errors[ 'fields.' . $key ] = __( 'There’s no field with this key.', 'editorialorbit' );
				continue;
			}
			if ( ! $field->is_active ) {
				$errors[ 'fields.' . $key ] = __( 'This field is turned off.', 'editorialorbit' );
				continue;
			}
			if ( ! $field->applies_to( $object_type, $post_type ) ) {
				$errors[ 'fields.' . $key ] = 'campaign' === $object_type
					? __( 'This field isn’t used on campaigns.', 'editorialorbit' )
					: __( 'This field isn’t used on this kind of task.', 'editorialorbit' );
				continue;
			}

			$result = self::normalise( $field, $raw );
			if ( null !== $result['error'] ) {
				$errors[ 'fields.' . $key ] = $result['error'];
				continue;
			}
			$values[ $key ] = $result['value'];
		}

		return array(
			'values' => $values,
			'errors' => $errors,
		);
	}

	/**
	 * Write checked values. Returns what changed, by key, as `[old, new]`.
	 *
	 * @param string               $object_type `task` or `campaign`.
	 * @param int                  $object_id   ID.
	 * @param array<string, mixed> $values      From check().
	 * @param int|null             $post_id     The task's linked post.
	 * @return array<string, array{0: mixed, 1: mixed}>
	 */
	public function write( string $object_type, int $object_id, array $values, ?int $post_id = null ): array {
		$changes = array();
		$user_id = get_current_user_id();

		foreach ( $values as $key => $value ) {
			$field = $this->fields->find_by_key( (string) $key );
			if ( null === $field ) {
				continue;
			}

			$old = $this->value_of( $field, $object_type, $object_id, $post_id );
			if ( $old === $value ) {
				continue;
			}

			if ( self::on_post( $object_type, $post_id ) ) {
				$this->write_meta( $field, (int) $post_id, $value );
				// A held or not-yet-moved row would only shadow the post's value later. Skip the
				// delete when the rows were just read and there is none (a new post, an import).
				$known = $this->cache[ $object_type . ':' . $object_id ] ?? null;
				if ( null === $known || isset( $known[ $field->id ] ) ) {
					$this->values->remove( $field->id, $object_type, $object_id );
				}
			} elseif ( null === $value ) {
				$this->values->remove( $field->id, $object_type, $object_id );
			} else {
				$this->values->put( $field->id, $object_type, $object_id, self::encode( $field, $value ), self::index( $field, $value ), $user_id );
			}

			$changes[ (string) $key ] = array( $old, $value );
		}

		$this->forget( $object_type, $object_id );

		return $changes;
	}

	/**
	 * Which of the given keys are empty on an object (for "required at this step", EO-WF-020).
	 * Unknown and turned-off fields, and fields not used on the object, are never missing.
	 *
	 * @param string[] $keys        Field keys.
	 * @param string   $object_type `task` or `campaign`.
	 * @param int      $object_id   ID.
	 * @param string   $post_type   The task's post type.
	 * @param int|null $post_id     The task's linked post.
	 * @return list<Field>
	 */
	public function missing( array $keys, string $object_type, int $object_id, string $post_type = '', ?int $post_id = null ): array {
		$missing = array();
		foreach ( $keys as $key ) {
			$field = $this->fields->find_by_key( (string) $key );
			if ( null === $field || ! $field->is_active || ! $field->applies_to( $object_type, $post_type ) ) {
				continue;
			}
			$value = $this->value_of( $field, $object_type, $object_id, $post_id );
			if ( null === $value || ( Field::CHECKBOX === $field->type && false === $value ) ) {
				$missing[] = $field;
			}
		}

		return $missing;
	}

	/**
	 * Write one value as a custom field on a post; null deletes it. An ACF field also gets
	 * ACF's reference meta (`_{name}` = `field_…`), so ACF shows the value as its own.
	 *
	 * @param Field $field   Field.
	 * @param int   $post_id Post.
	 * @param mixed $value   Normalised value.
	 */
	public function write_meta( Field $field, int $post_id, $value ): void {
		$key = $this->meta_key( $field );
		if ( null === $value ) {
			delete_post_meta( $post_id, $key );
			return;
		}

		update_post_meta( $post_id, $key, wp_slash( self::to_meta( $field, $value ) ) );
		if ( null !== $field->acf_field_key && str_starts_with( $field->acf_field_key, 'field_' ) ) {
			update_post_meta( $post_id, '_' . $key, $field->acf_field_key );
		}
	}

	/**
	 * Write a task's held values to its newly linked post and drop the rows (EO-SET-019).
	 * A custom field the post already has keeps its value: a different held value stays in
	 * the table and is counted as kept, so nothing is lost.
	 *
	 * @param int $task_id Task.
	 * @param int $post_id Its post.
	 * @return array{moved: int, kept: int}
	 */
	public function move_to_post( int $task_id, int $post_id ): array {
		$moved = 0;
		$kept  = 0;
		$rows  = $this->values->for_objects( 'task', array( $task_id ) )[ $task_id ] ?? array();
		foreach ( $rows as $field_id => $stored ) {
			$result = $this->move_one( (int) $field_id, $task_id, $post_id, $stored );
			if ( 'moved' === $result ) {
				++$moved;
			} elseif ( 'kept' === $result ) {
				++$kept;
			}
		}
		$this->forget( 'task', $task_id );

		return array(
			'moved' => $moved,
			'kept'  => $kept,
		);
	}

	/**
	 * Move one stored row to its post: `moved` (written, or the post already had the same
	 * value), `kept` (the post has a different value; the row stays) or `skipped` (the field
	 * no longer exists; the row stays for the field's deletion to remove).
	 *
	 * @param int    $field_id Field.
	 * @param int    $task_id  Task.
	 * @param int    $post_id  Post.
	 * @param string $stored   Stored text.
	 */
	public function move_one( int $field_id, int $task_id, int $post_id, string $stored ): string {
		$field = $this->fields->find( $field_id );
		if ( null === $field ) {
			return 'skipped';
		}

		$value = self::decode( $field, $stored );
		$key   = $this->meta_key( $field );
		if ( metadata_exists( 'post', $post_id, $key ) ) {
			$current = self::from_meta( $field, get_post_meta( $post_id, $key, true ) );
			if ( null !== $current && $current !== $value ) {
				return 'kept';
			}
		}
		if ( null !== $value ) {
			$this->write_meta( $field, $post_id, $value );
		}
		$this->values->remove( $field->id, 'task', $task_id );

		return 'moved';
	}

	/**
	 * A post is unlinked from its task: keep a copy of the post's values on the task (held
	 * rows), so the task still shows them. The post keeps its custom fields.
	 *
	 * @param int    $task_id   Task.
	 * @param int    $post_id   The post it had.
	 * @param string $post_type The task's post type.
	 */
	public function hold_from_post( int $task_id, int $post_id, string $post_type ): void {
		$user_id = get_current_user_id();
		foreach ( $this->fields_for( 'task', $post_type ) as $field ) {
			$key = $this->meta_key( $field );
			if ( ! metadata_exists( 'post', $post_id, $key ) ) {
				continue;
			}
			$value = self::from_meta( $field, get_post_meta( $post_id, $key, true ) );
			if ( null !== $value ) {
				$this->values->put( $field->id, 'task', $task_id, self::encode( $field, $value ), self::index( $field, $value ), $user_id );
			}
		}
		$this->forget( 'task', $task_id );
	}

	/**
	 * How many tasks, posts and campaigns have a value, by field ID: rows in the table plus
	 * posts of the field's post types with the custom field filled in.
	 *
	 * @return array<int, int>
	 */
	public function counts(): array {
		$counts = $this->values->counts();
		foreach ( $this->fields->all() as $field ) {
			if ( array() === $field->post_types ) {
				continue;
			}
			$key                  = $this->meta_key( $field );
			$on_posts             = $this->meta->counts( array( $key ), $field->post_types )[ $key ] ?? 0;
			$counts[ $field->id ] = ( $counts[ $field->id ] ?? 0 ) + $on_posts;
		}

		return $counts;
	}

	/**
	 * Tasks whose value of a field matches any of the wanted values (held rows and post
	 * custom fields alike).
	 *
	 * @param Field    $field  Field.
	 * @param string[] $wanted `value` or `from..to`.
	 * @return list<int>
	 */
	public function matching_task_ids( Field $field, array $wanted ): array {
		$ids = array_merge(
			$this->values->matching_ids( 'task', $field->id, TaskFields::conditions( $field, $wanted ) ),
			$this->meta->matching_task_ids( $this->meta_key( $field ), self::meta_conditions( $field, $wanted ) )
		);

		return array_values( array_unique( array_map( 'intval', $ids ) ) );
	}

	/**
	 * The distinct values of a text or link field on tasks, most used first (filter options).
	 *
	 * @param Field $field Field.
	 * @return list<string>
	 */
	public function distinct( Field $field ): array {
		$list = array_merge(
			$this->meta->distinct_values( $this->meta_key( $field ), $field->post_types, FieldValueRepository::DISTINCT_LIMIT, true ),
			$this->values->distinct( $field->id )
		);

		return array_slice( array_values( array_unique( $list ) ), 0, FieldValueRepository::DISTINCT_LIMIT );
	}

	/**
	 * Filter conditions on a custom field's stored meta (FieldMetaRepository).
	 *
	 * @param Field    $field  Field.
	 * @param string[] $wanted `value` or `from..to`.
	 * @return list<array<string, string|bool>>
	 */
	public static function meta_conditions( Field $field, array $wanted ): array {
		$out = array();
		foreach ( TaskFields::conditions( $field, $wanted ) as $condition ) {
			if ( Field::MULTI_SELECT === $field->type && isset( $condition['contains'] ) ) {
				// One item of a serialised list: `s:4:"EMEA";`.
				$item  = Json::decode_or( (string) $condition['contains'], '' );
				$out[] = array( 'contains' => ':"' . ( is_string( $item ) ? $item : '' ) . '";' );
				continue;
			}
			if ( Field::CHECKBOX === $field->type && isset( $condition['equals'] ) && '0' === $condition['equals'] ) {
				$out[] = array( 'empty_or' => '0' );
				continue;
			}
			if ( $field->acf_date() ) {
				foreach ( array( 'equals', 'from', 'to' ) as $part ) {
					if ( isset( $condition[ $part ] ) ) {
						$condition[ $part ] = str_replace( '-', '', (string) $condition[ $part ] );
					}
				}
			}
			$out[] = $condition;
		}

		return $out;
	}

	/**
	 * Check and normalise one value. Empty input (null, '', []) clears it.
	 *
	 * @param Field $field Field.
	 * @param mixed $raw   Input.
	 * @return array{value: mixed, error: string|null}
	 */
	public static function normalise( Field $field, $raw ): array {
		if ( null === $raw || '' === $raw || array() === $raw ) {
			return array(
				'value' => null,
				'error' => null,
			);
		}

		$error = null;
		$value = null;

		switch ( $field->type ) {
			case Field::TEXT:
			case Field::TEXTAREA:
				if ( ! is_scalar( $raw ) || is_bool( $raw ) ) {
					$error = __( 'Enter text.', 'editorialorbit' );
					break;
				}
				$value = Field::TEXT === $field->type ? sanitize_text_field( (string) $raw ) : sanitize_textarea_field( (string) $raw );
				$error = self::limit_problem( $field, $value );
				break;

			case Field::URL:
				$text  = is_string( $raw ) ? trim( $raw ) : '';
				$value = esc_url_raw( $text, array( 'http', 'https' ) );
				if ( '' === $value || 1 !== preg_match( '#^https?://[^\s/.]+(\.[^\s/.]+)*#i', $value ) ) {
					$error = __( 'Enter a web address that starts with http:// or https://.', 'editorialorbit' );
					break;
				}
				$error = self::limit_problem( $field, $value );
				break;

			case Field::NUMBER:
				if ( is_bool( $raw ) || ! is_numeric( $raw ) ) {
					$error = __( 'Enter a number.', 'editorialorbit' );
					break;
				}
				$value = 0 + $raw;
				if ( is_float( $value ) && ( is_nan( $value ) || is_infinite( $value ) ) ) {
					$error = __( 'Enter a number.', 'editorialorbit' );
				}
				break;

			case Field::CHECKBOX:
				if ( is_bool( $raw ) ) {
					$value = $raw;
				} elseif ( in_array( $raw, array( 1, 0, '1', '0', 'true', 'false' ), true ) ) {
					$value = in_array( $raw, array( 1, '1', 'true' ), true );
				} else {
					$error = __( 'Choose yes or no.', 'editorialorbit' );
				}
				break;

			case Field::DATE:
				$text = is_string( $raw ) ? substr( trim( $raw ), 0, 10 ) : '';
				if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $text, $parts ) || ! checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ) {
					$error = __( 'Enter a date as YYYY-MM-DD.', 'editorialorbit' );
					break;
				}
				$value = $text;
				break;

			case Field::DROPDOWN:
				$value = is_scalar( $raw ) ? (string) $raw : '';
				if ( ! in_array( $value, $field->choices, true ) ) {
					$error = __( 'Choose one of the field’s choices.', 'editorialorbit' );
				}
				break;

			case Field::MULTI_SELECT:
				$list  = is_array( $raw ) ? $raw : array( $raw );
				$value = array();
				foreach ( $list as $item ) {
					$item = is_scalar( $item ) ? (string) $item : '';
					if ( ! in_array( $item, $field->choices, true ) ) {
						$error = __( 'Choose from the field’s choices.', 'editorialorbit' );
						break;
					}
					if ( ! in_array( $item, $value, true ) ) {
						$value[] = $item;
					}
				}
				break;

			case Field::IMAGE:
				$id = is_numeric( $raw ) ? (int) $raw : 0;
				if ( $id <= 0 || 'attachment' !== get_post_type( $id ) || ! wp_attachment_is_image( $id ) ) {
					$error = __( 'Choose an image from the Media Library.', 'editorialorbit' );
					break;
				}
				$value = $id;
				break;
		}

		return array(
			'value' => null === $error ? $value : null,
			'error' => $error,
		);
	}

	/**
	 * The stored text of a value.
	 *
	 * @param Field $field Field.
	 * @param mixed $value Normalised value.
	 */
	public static function encode( Field $field, $value ): string {
		if ( Field::MULTI_SELECT === $field->type ) {
			return Json::encode( array_values( (array) $value ) );
		}
		if ( Field::CHECKBOX === $field->type ) {
			return $value ? '1' : '0';
		}

		return (string) $value;
	}

	/**
	 * The value from its stored text.
	 *
	 * @param Field  $field  Field.
	 * @param string $stored Stored text.
	 * @return mixed
	 */
	public static function decode( Field $field, string $stored ) {
		switch ( $field->type ) {
			case Field::NUMBER:
				return is_numeric( $stored ) ? 0 + $stored : null;
			case Field::CHECKBOX:
				return '1' === $stored;
			case Field::IMAGE:
				return (int) $stored > 0 ? (int) $stored : null;
			case Field::MULTI_SELECT:
				$list = Json::decode_or( $stored, null );
				// A dropdown changed to multi-select keeps its single stored value.
				return is_array( $list ) ? array_values( array_map( 'strval', $list ) ) : array( $stored );
			default:
				return $stored;
		}
	}

	/**
	 * The short copy used to filter and sort (`value_index`).
	 *
	 * @param Field $field Field.
	 * @param mixed $value Normalised value.
	 */
	public static function index( Field $field, $value ): string {
		if ( Field::MULTI_SELECT === $field->type ) {
			return implode( ', ', (array) $value );
		}
		if ( Field::CHECKBOX === $field->type ) {
			return $value ? '1' : '0';
		}

		return (string) $value;
	}

	/**
	 * A value read from a post's custom field, typed like our own. Accepts what WordPress,
	 * ACF and integrations write: a serialised or JSON list, '1'/'0'/'' for yes and no, `Ymd`
	 * or `Y-m-d` dates.
	 *
	 * @param Field $field Field.
	 * @param mixed $raw   `get_post_meta( …, true )`.
	 * @return mixed
	 */
	public static function from_meta( Field $field, $raw ) {
		if ( Field::CHECKBOX === $field->type ) {
			if ( is_array( $raw ) || is_object( $raw ) ) {
				return null;
			}
			return in_array( is_string( $raw ) ? strtolower( $raw ) : $raw, array( true, 1, '1', 'true', 'yes', 'on' ), true );
		}
		if ( null === $raw || '' === $raw || false === $raw || array() === $raw ) {
			return null;
		}

		switch ( $field->type ) {
			case Field::MULTI_SELECT:
				if ( is_string( $raw ) ) {
					$list = Json::decode_or( $raw, null );
					$raw  = is_array( $list ) ? $list : array( $raw );
				}
				$out = array();
				foreach ( is_array( $raw ) ? $raw : array( $raw ) as $item ) {
					if ( is_scalar( $item ) && '' !== (string) $item && ! in_array( (string) $item, $out, true ) ) {
						$out[] = (string) $item;
					}
				}
				return array() === $out ? null : $out;

			case Field::IMAGE:
				if ( is_array( $raw ) ) {
					$raw = $raw['ID'] ?? $raw['id'] ?? 0;
				}
				return is_numeric( $raw ) && (int) $raw > 0 ? (int) $raw : null;

			case Field::NUMBER:
				return is_numeric( $raw ) ? 0 + $raw : null;

			case Field::DATE:
				if ( ! is_scalar( $raw ) ) {
					return null;
				}
				$text = trim( (string) $raw );
				if ( 1 === preg_match( '/^(\d{4})(\d{2})(\d{2})$/', $text, $parts ) ) {
					return $parts[1] . '-' . $parts[2] . '-' . $parts[3];
				}
				return 1 === preg_match( '/^\d{4}-\d{2}-\d{2}/', $text ) ? substr( $text, 0, 10 ) : null;

			default:
				return is_scalar( $raw ) && ! is_bool( $raw ) ? (string) $raw : null;
		}
	}

	/**
	 * A value as it is kept in a post's custom field.
	 *
	 * @param Field $field Field.
	 * @param mixed $value Normalised value (not null).
	 * @return mixed
	 */
	public static function to_meta( Field $field, $value ) {
		switch ( $field->type ) {
			case Field::MULTI_SELECT:
				return array_values( array_map( 'strval', (array) $value ) );
			case Field::CHECKBOX:
				return $value ? '1' : '0';
			case Field::IMAGE:
				return (int) $value;
			case Field::NUMBER:
				return $value;
			case Field::DATE:
				return $field->acf_date() ? str_replace( '-', '', (string) $value ) : (string) $value;
			default:
				return (string) $value;
		}
	}

	/**
	 * The character-limit message, or null.
	 *
	 * @param Field  $field Field.
	 * @param string $value Value.
	 */
	private static function limit_problem( Field $field, string $value ): ?string {
		if ( null === $field->char_limit || mb_strlen( $value ) <= $field->char_limit ) {
			return null;
		}

		/* translators: %d: character limit, e.g. 50. */
		return sprintf( _n( 'Keep it to %d character.', 'Keep it to %d characters.', $field->char_limit, 'editorialorbit' ), $field->char_limit );
	}
}

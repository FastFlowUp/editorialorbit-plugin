<?php
/**
 * Advanced Custom Fields definitions: which ACF fields exist, what type they are and which
 * meta key holds their value (EO-SET-007, EO-SET-019, compatibility.md ACF).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Fields;

defined( 'ABSPATH' ) || exit;

/**
 * Thin wrapper over ACF's definition functions, so the rest of the code never calls ACF
 * directly and tests can stand in for it. Values never go through ACF's API: ACF keeps a
 * field's value as post meta under the field name, plus `_{name}` = the field key, and
 * EditorialOrbit reads and writes that same meta (R891). So the value stays where ACF, the
 * theme and any integration already read it, and it still works while ACF is off.
 */
class AcfBridge {

	/**
	 * ACF types EditorialOrbit can show, mapped to its own (R891). `select` and `checkbox`
	 * are decided per field (one or several choices).
	 *
	 * @var array<string, string>
	 */
	public const TYPE_MAP = array(
		'text'         => Field::TEXT,
		'email'        => Field::TEXT,
		'textarea'     => Field::TEXTAREA,
		'wysiwyg'      => Field::TEXTAREA,
		'number'       => Field::NUMBER,
		'range'        => Field::NUMBER,
		'true_false'   => Field::CHECKBOX,
		'date_picker'  => Field::DATE,
		'select'       => Field::DROPDOWN,
		'radio'        => Field::DROPDOWN,
		'button_group' => Field::DROPDOWN,
		'checkbox'     => Field::MULTI_SELECT,
		'image'        => Field::IMAGE,
		'url'          => Field::URL,
		'oembed'       => Field::URL,
	);

	/**
	 * ACF's field-groups function.
	 *
	 * @var string
	 */
	protected string $groups_function = 'acf_get_field_groups';

	/**
	 * ACF's fields-of-a-group function.
	 *
	 * @var string
	 */
	protected string $fields_function = 'acf_get_fields';

	/**
	 * ACF's one-field function.
	 *
	 * @var string
	 */
	protected string $field_function = 'acf_get_field';

	/**
	 * Field names by selector, read once per request.
	 *
	 * @var array<string, string|null>
	 */
	private array $names = array();

	/**
	 * Whether ACF is loaded.
	 */
	public function is_active(): bool {
		return function_exists( $this->groups_function ) && function_exists( $this->fields_function ) && function_exists( $this->field_function );
	}

	/**
	 * One ACF field's definition by key (`field_…`) or name, or null.
	 *
	 * @param string $selector Field key or name.
	 * @return array<string, mixed>|null
	 */
	public function field( string $selector ): ?array {
		if ( ! $this->is_active() || '' === $selector ) {
			return null;
		}

		$get   = $this->field_function;
		$field = is_callable( $get ) ? $get( $selector ) : null;

		return is_array( $field ) ? $field : null;
	}

	/**
	 * The meta key ACF keeps a field's value under: its name. A selector that is not an ACF
	 * key (`field_…`) is the name itself; a key is looked up while ACF is on.
	 *
	 * @param string $selector Field key or name.
	 */
	public function name_for( string $selector ): ?string {
		if ( ! str_starts_with( $selector, 'field_' ) ) {
			return $selector;
		}
		if ( ! array_key_exists( $selector, $this->names ) ) {
			$field                    = $this->field( $selector );
			$this->names[ $selector ] = is_array( $field ) && is_string( $field['name'] ?? null ) && '' !== $field['name'] ? $field['name'] : null;
		}

		return $this->names[ $selector ];
	}

	/**
	 * The ACF field groups shown on any of the post types, with their fields mapped to
	 * EditorialOrbit types. A field whose type has no match is listed with `type: null`, so
	 * the screen can say why it can't be used.
	 *
	 * @param string[] $post_types Post types.
	 * @return list<array{key: string, title: string, fields: list<array{key: string, name: string, label: string, acf_type: string, type: string|null, choices: list<string>}>}>
	 */
	public function groups( array $post_types ): array {
		if ( ! $this->is_active() ) {
			return array();
		}

		$get_groups = $this->groups_function;
		$get_fields = $this->fields_function;
		$groups     = array();
		foreach ( $post_types as $post_type ) {
			$found = is_callable( $get_groups ) ? $get_groups( array( 'post_type' => (string) $post_type ) ) : array();
			foreach ( is_array( $found ) ? $found : array() as $group ) {
				if ( is_array( $group ) && is_string( $group['key'] ?? null ) && ! isset( $groups[ $group['key'] ] ) ) {
					$groups[ $group['key'] ] = $group;
				}
			}
		}

		$out = array();
		foreach ( $groups as $key => $group ) {
			$fields = is_callable( $get_fields ) ? $get_fields( $group ) : array();
			$list   = array();
			foreach ( is_array( $fields ) ? $fields : array() as $field ) {
				if ( ! is_array( $field ) || ! is_string( $field['key'] ?? null ) || ! is_string( $field['name'] ?? null ) || '' === $field['name'] ) {
					continue;
				}
				$list[] = array(
					'key'      => $field['key'],
					'name'     => $field['name'],
					'label'    => is_string( $field['label'] ?? null ) && '' !== $field['label'] ? $field['label'] : $field['name'],
					'acf_type' => is_string( $field['type'] ?? null ) ? $field['type'] : '',
					'type'     => self::map_type( $field ),
					'choices'  => self::choices( $field ),
				);
			}

			$out[] = array(
				'key'    => (string) $key,
				'title'  => is_string( $group['title'] ?? null ) ? $group['title'] : (string) $key,
				'fields' => $list,
			);
		}

		return $out;
	}

	/**
	 * The EditorialOrbit type of an ACF field, or null when it has none.
	 *
	 * @param array<string, mixed> $field ACF field.
	 */
	public static function map_type( array $field ): ?string {
		$type = is_string( $field['type'] ?? null ) ? $field['type'] : '';
		if ( ! isset( self::TYPE_MAP[ $type ] ) ) {
			return null;
		}
		if ( 'select' === $type && ! empty( $field['multiple'] ) ) {
			return Field::MULTI_SELECT;
		}

		return self::TYPE_MAP[ $type ];
	}

	/**
	 * An ACF field's choices as stored values (ACF's choice keys).
	 *
	 * @param array<string, mixed> $field ACF field.
	 * @return list<string>
	 */
	public static function choices( array $field ): array {
		$out = array();
		foreach ( is_array( $field['choices'] ?? null ) ? $field['choices'] : array() as $value => $label ) {
			unset( $label );
			$value = (string) $value;
			if ( '' !== $value && ! in_array( $value, $out, true ) ) {
				$out[] = $value;
			}
		}

		return array_slice( $out, 0, FieldService::CHOICES_MAX );
	}
}

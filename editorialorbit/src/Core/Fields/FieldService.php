<?php
/**
 * Custom field definitions: add, change, turn off, delete (EO-SET-007, SCR-SET-11).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Fields;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Rest\RestError;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; the screens escape them where they show them.

defined( 'ABSPATH' ) || exit;

/**
 * Validates every write and answers `400 rest_invalid_param` with one message per field, so
 * the editor can mark them all at once. Saves log `settings.saved` (tab `fields`, SET rule 6)
 * and fire `eorb_settings_saved`.
 */
class FieldService {

	/**
	 * Key pattern (EO-SET-007: unique, `a-z0-9_`). A new field's key can't start with an
	 * underscore; an adopted one can (PostMetaFields::ADOPT_PATTERN, R890).
	 */
	public const KEY_PATTERN = '/^[a-z0-9][a-z0-9_]{0,63}$/';

	/**
	 * ACF field selector pattern: a field key (`field_…`) or name.
	 */
	public const ACF_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/';

	public const LABEL_MAX   = 100;
	public const HELPER_MAX  = 255;
	public const GROUP_MAX   = 100;
	public const CHOICE_MAX  = 200;
	public const CHOICES_MAX = 100;
	public const LIMIT_MAX   = 10000;

	/**
	 * Definitions.
	 *
	 * @var FieldRepository
	 */
	private FieldRepository $fields;

	/**
	 * Values.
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
	 * Activity log.
	 *
	 * @var ActivityLogger|null
	 */
	private ?ActivityLogger $activity;

	/**
	 * Values wherever they are (counts include post custom fields).
	 *
	 * @var FieldValues|null
	 */
	private ?FieldValues $all_values;

	/**
	 * Build the service.
	 *
	 * @param FieldRepository      $fields     Definitions.
	 * @param FieldValueRepository $values     Values.
	 * @param AcfBridge            $acf        ACF.
	 * @param ActivityLogger|null  $activity   Activity log.
	 * @param FieldValues|null     $all_values Values on posts too.
	 */
	public function __construct( FieldRepository $fields, FieldValueRepository $values, AcfBridge $acf, ?ActivityLogger $activity = null, ?FieldValues $all_values = null ) {
		$this->fields     = $fields;
		$this->values     = $values;
		$this->acf        = $acf;
		$this->activity   = $activity;
		$this->all_values = $all_values;
	}

	/**
	 * Add a field.
	 *
	 * @param array<string, mixed> $input Request fields (rest-api.md `POST /fields`).
	 * @throws RestError `400 rest_invalid_param`.
	 */
	public function create( array $input ): Field {
		$errors = array();

		$source = isset( $input['source'] ) && is_string( $input['source'] ) && '' !== $input['source'] ? $input['source'] : Field::SOURCE_NEW;
		if ( ! in_array( $source, Field::SOURCES, true ) ) {
			$errors['source'] = __( 'Choose a new field, an existing custom field or an ACF field.', 'editorialorbit' );
			$source           = Field::SOURCE_NEW;
		}
		if ( Field::SOURCE_ACF === $source ) {
			$input = $this->adopt_acf( $input, $errors );
		}

		$key     = isset( $input['key'] ) && is_string( $input['key'] ) ? $input['key'] : '';
		$pattern = Field::SOURCE_NEW === $source ? self::KEY_PATTERN : PostMetaFields::ADOPT_PATTERN;
		if ( 1 !== preg_match( $pattern, $key ) ) {
			$errors['key'] = Field::SOURCE_NEW === $source
				? __( 'Use 1 to 64 lower-case letters, numbers or underscores. Start with a letter or number.', 'editorialorbit' )
				: __( 'This custom field’s name has capitals, dashes or other characters EditorialOrbit can’t use.', 'editorialorbit' );
		} elseif ( PostMetaFields::is_reserved( $key ) ) {
			$errors['key'] = __( 'WordPress or EditorialOrbit already uses this key. Choose another.', 'editorialorbit' );
		} elseif ( null !== $this->fields->find_by_key( $key ) ) {
			$errors['key'] = __( 'A field with this key already exists.', 'editorialorbit' );
		}

		$input['source'] = $source;
		$clean           = $this->clean( $input, $errors, null );
		if ( array() !== $errors ) {
			self::fail( $errors );
		}

		$clean['key']      = $key;
		$clean['position'] = $this->fields->max_position() + 1;

		$id    = $this->fields->insert( $clean );
		$field = $this->fields->find( $id );
		if ( null === $field ) {
			throw new RestError( 'eorb_not_found', __( 'We couldn\'t find that.', 'editorialorbit' ), 404 );
		}

		$this->saved( null, $field );

		return $field;
	}

	/**
	 * Change a field. The key can't change; sending it back unchanged is fine.
	 *
	 * @param int                  $id    ID.
	 * @param array<string, mixed> $input Request fields.
	 * @throws RestError `404 eorb_not_found`, `400 rest_invalid_param`.
	 */
	public function update( int $id, array $input ): Field {
		$field = $this->require_field( $id );

		$errors = array();
		if ( isset( $input['key'] ) && $input['key'] !== $field->key ) {
			$errors['key'] = __( 'The key can\'t be changed.', 'editorialorbit' );
		}

		$clean = $this->clean( $input, $errors, $field );
		if ( array() !== $errors ) {
			self::fail( $errors );
		}

		$this->fields->update( $id, $clean );
		$updated = $this->fields->find( $id ) ?? $field;
		$this->saved( $field, $updated );

		return $updated;
	}

	/**
	 * Delete a field and every value stored for it (values kept in ACF stay in ACF).
	 *
	 * @param int $id ID.
	 * @return int How many values were removed.
	 * @throws RestError `404 eorb_not_found`.
	 */
	public function delete( int $id ): int {
		$field   = $this->require_field( $id );
		$removed = $this->values->counts()[ $field->id ] ?? 0;

		$this->values->remove_field( $field->id );
		$this->fields->delete( $field->id );
		$this->saved( $field, null );

		return $removed;
	}

	/**
	 * How many tasks, posts and campaigns have a value of the field.
	 *
	 * @param Field $field Field.
	 */
	private function value_count( Field $field ): int {
		$counts = null === $this->all_values ? $this->values->counts() : $this->all_values->counts();

		return $counts[ $field->id ] ?? 0;
	}

	/**
	 * An ACF field being adopted: its key (field name), type and choices come from ACF's
	 * definition (R891).
	 *
	 * @param array<string, mixed>  $input  Request fields.
	 * @param array<string, string> $errors Field => message, added to.
	 * @return array<string, mixed> Input with `key`, `type` and `choices` set.
	 */
	private function adopt_acf( array $input, array &$errors ): array {
		$selector = isset( $input['acf_field_key'] ) && is_string( $input['acf_field_key'] ) ? trim( $input['acf_field_key'] ) : '';
		if ( ! $this->acf->is_active() ) {
			$errors['acf_field_key'] = __( 'Turn on Advanced Custom Fields to use its fields.', 'editorialorbit' );
			return $input;
		}

		$acf = '' === $selector ? null : $this->acf->field( $selector );
		if ( null === $acf || ! is_string( $acf['name'] ?? null ) || ! is_string( $acf['key'] ?? null ) ) {
			$errors['acf_field_key'] = __( 'We couldn’t find that ACF field.', 'editorialorbit' );
			return $input;
		}

		$type = AcfBridge::map_type( $acf );
		if ( null === $type ) {
			$errors['acf_field_key'] = __( 'EditorialOrbit can’t show this kind of ACF field yet.', 'editorialorbit' );
			return $input;
		}

		$input['key']           = $acf['name'];
		$input['acf_field_key'] = $acf['key'];
		$input['type']          = $type;
		if ( in_array( $type, Field::CHOICE_TYPES, true ) && empty( $input['choices'] ) ) {
			$input['choices'] = AcfBridge::choices( $acf );
		}

		return $input;
	}

	/**
	 * Post types a field can appear on: those with a screen, Media left out.
	 *
	 * @return list<string>
	 */
	public static function allowed_post_types(): array {
		$types = array_map( 'strval', array_values( get_post_types( array( 'show_ui' => true ), 'names' ) ) );

		return array_values( array_diff( $types, array( 'attachment', 'wp_block', 'wp_navigation', 'wp_template', 'wp_template_part' ) ) );
	}

	/**
	 * The field, or `404`.
	 *
	 * @param int $id ID.
	 * @throws RestError `404 eorb_not_found`.
	 */
	private function require_field( int $id ): Field {
		$field = $this->fields->find( $id );
		if ( null === $field ) {
			throw new RestError( 'eorb_not_found', __( 'We couldn\'t find that.', 'editorialorbit' ), 404 );
		}

		return $field;
	}

	/**
	 * Validate and normalise the writable fields.
	 *
	 * @param array<string, mixed>  $input  Request fields.
	 * @param array<string, string> $errors Field => message, added to.
	 * @param Field|null            $field  The field being changed; null when adding.
	 * @return array<string, mixed> Repository values.
	 */
	private function clean( array $input, array &$errors, ?Field $field ): array {
		$creating = null === $field;
		$out      = array();

		if ( $creating || array_key_exists( 'label', $input ) ) {
			$label = isset( $input['label'] ) && is_string( $input['label'] ) ? sanitize_text_field( $input['label'] ) : '';
			if ( '' === $label || mb_strlen( $label ) > self::LABEL_MAX ) {
				$errors['label'] = __( 'Enter a name of up to 100 characters.', 'editorialorbit' );
			}
			$out['label'] = $label;
		}

		$type = $field->type ?? Field::TEXT;
		if ( $creating || array_key_exists( 'type', $input ) ) {
			$type = isset( $input['type'] ) && is_string( $input['type'] ) ? $input['type'] : '';
			if ( ! in_array( $type, Field::TYPES, true ) ) {
				$errors['type'] = __( 'Choose a field type.', 'editorialorbit' );
				$type           = $field->type ?? Field::TEXT;
			} elseif ( null !== $field && $type !== $field->type && ! self::can_change_type( $field, $type, $this->value_count( $field ) ) ) {
				$errors['type'] = __( 'The type can\'t change once tasks have values. Only “pick one” can become “pick several”.', 'editorialorbit' );
			}
			$out['type'] = $type;
		}

		if ( $creating || array_key_exists( 'helper_text', $input ) ) {
			$helper = isset( $input['helper_text'] ) && is_string( $input['helper_text'] ) ? sanitize_text_field( $input['helper_text'] ) : '';
			if ( mb_strlen( $helper ) > self::HELPER_MAX ) {
				$errors['helper_text'] = __( 'Keep the helper text to 255 characters.', 'editorialorbit' );
			}
			$out['helper_text'] = $helper;
		}

		// The limit and the choices depend on the type, so they are re-checked when it changes.
		if ( $creating || array_key_exists( 'char_limit', $input ) || array_key_exists( 'type', $input ) ) {
			$raw   = array_key_exists( 'char_limit', $input ) ? $input['char_limit'] : $field?->char_limit;
			$limit = null;
			if ( null !== $raw && '' !== $raw && in_array( $type, Field::LIMITED_TYPES, true ) ) {
				if ( ! is_numeric( $raw ) || (int) $raw < 1 || (int) $raw > self::LIMIT_MAX || (float) (int) $raw !== (float) $raw ) {
					$errors['char_limit'] = __( 'Use a whole number from 1 to 10,000, or leave it empty.', 'editorialorbit' );
				} else {
					$limit = (int) $raw;
				}
			}
			$out['char_limit'] = $limit;
		}

		if ( $creating || array_key_exists( 'choices', $input ) || array_key_exists( 'type', $input ) ) {
			$raw     = array_key_exists( 'choices', $input ) ? $input['choices'] : ( $field->choices ?? array() );
			$choices = array();
			if ( in_array( $type, Field::CHOICE_TYPES, true ) ) {
				$problem = null;
				foreach ( is_array( $raw ) ? $raw : array() as $choice ) {
					$text = is_scalar( $choice ) ? sanitize_text_field( (string) $choice ) : '';
					if ( '' === $text ) {
						continue;
					}
					if ( mb_strlen( $text ) > self::CHOICE_MAX ) {
						$problem = __( 'Keep each choice to 200 characters.', 'editorialorbit' );
					}
					if ( ! in_array( $text, $choices, true ) ) {
						$choices[] = $text;
					}
				}
				if ( null === $problem && array() === $choices ) {
					$problem = __( 'Add at least one choice.', 'editorialorbit' );
				}
				if ( null === $problem && count( $choices ) > self::CHOICES_MAX ) {
					$problem = __( 'Use at most 100 choices.', 'editorialorbit' );
				}
				if ( null !== $problem ) {
					$errors['choices'] = $problem;
				}
			}
			$out['choices'] = $choices;
		}

		if ( $creating || array_key_exists( 'targets', $input ) || array_key_exists( 'show_in_filters', $input ) || array_key_exists( 'show_by_default', $input ) || array_key_exists( 'type', $input ) ) {
			$out['targets'] = $this->clean_targets( $input, $errors, $field, $type );
		}

		if ( $creating || array_key_exists( 'group_label', $input ) ) {
			$group = isset( $input['group_label'] ) && is_string( $input['group_label'] ) ? sanitize_text_field( $input['group_label'] ) : '';
			if ( mb_strlen( $group ) > self::GROUP_MAX ) {
				$errors['group_label'] = __( 'Keep the group name to 100 characters.', 'editorialorbit' );
			}
			$out['group_label'] = $group;
		}

		if ( $creating || array_key_exists( 'acf_field_key', $input ) ) {
			$acf = isset( $input['acf_field_key'] ) && is_string( $input['acf_field_key'] ) ? trim( $input['acf_field_key'] ) : '';
			if ( '' !== $acf && 1 !== preg_match( self::ACF_PATTERN, $acf ) ) {
				$errors['acf_field_key'] = __( 'Enter the ACF field name or key, for example target_market or field_64a1b2.', 'editorialorbit' );
			} elseif ( '' !== $acf && ! $this->acf->is_active() && ( $field->acf_field_key ?? '' ) !== $acf ) {
				$errors['acf_field_key'] = __( 'Turn on Advanced Custom Fields to use its fields.', 'editorialorbit' );
			}
			$out['acf_field_key'] = '' === $acf ? null : $acf;
		}

		foreach ( array( 'include_in_feeds', 'is_active' ) as $flag ) {
			if ( array_key_exists( $flag, $input ) ) {
				$out[ $flag ] = (bool) rest_sanitize_boolean( is_scalar( $input[ $flag ] ) ? (string) $input[ $flag ] : '' );
			} elseif ( $creating ) {
				$out[ $flag ] = 'is_active' === $flag;
			}
		}

		return $out;
	}

	/**
	 * Validate where the field appears and where it filters.
	 *
	 * @param array<string, mixed>  $input  Request fields.
	 * @param array<string, string> $errors Field => message, added to.
	 * @param Field|null            $field  The field being changed.
	 * @param string                $type   The field's type after this write.
	 * @return array{post_types: list<string>, campaigns: bool, show_in_filters: list<string>, show_by_default: bool, source: string}
	 */
	private function clean_targets( array $input, array &$errors, ?Field $field, string $type ): array {
		$post_types = $field->post_types ?? array();
		$campaigns  = $field->campaigns ?? false;

		if ( null === $field || array_key_exists( 'targets', $input ) ) {
			$raw        = is_array( $input['targets'] ?? null ) ? $input['targets'] : array();
			$list       = is_array( $raw['post_types'] ?? null ) ? $raw['post_types'] : array();
			$post_types = array_values( array_unique( array_map( 'strval', array_filter( $list, 'is_scalar' ) ) ) );
			$campaigns  = (bool) rest_sanitize_boolean( is_scalar( $raw['campaigns'] ?? null ) ? (string) $raw['campaigns'] : '' );

			if ( array() !== array_diff( $post_types, self::allowed_post_types() ) ) {
				$errors['targets'] = __( 'Choose post types that exist on this site.', 'editorialorbit' );
			} elseif ( array() === $post_types && ! $campaigns ) {
				$errors['targets'] = __( 'Choose where the field appears: tasks of a post type, campaigns or both.', 'editorialorbit' );
			}
		}

		$filters = $field->show_in_filters ?? array();
		if ( null === $field || array_key_exists( 'show_in_filters', $input ) ) {
			$raw     = $input['show_in_filters'] ?? array();
			$filters = is_array( $raw ) ? array_values( array_unique( array_map( 'strval', array_filter( $raw, 'is_scalar' ) ) ) ) : array();
			if ( array() !== array_diff( $filters, Field::FILTER_SCOPES ) ) {
				$errors['show_in_filters'] = __( 'Choose from Plan, Reports, Library and Campaigns.', 'editorialorbit' );
			}
		}
		if ( ! in_array( $type, Field::FILTERABLE_TYPES, true ) ) {
			$filters = array(); // Long text and images can't be filtered.
		}

		// Shown on every task's Details tab, filled or not (R257). Off unless asked for.
		$by_default = $field->show_by_default ?? false;
		if ( array_key_exists( 'show_by_default', $input ) ) {
			$by_default = (bool) rest_sanitize_boolean( is_scalar( $input['show_by_default'] ) ? (string) $input['show_by_default'] : '' );
		}

		$source = $field->source ?? ( is_string( $input['source'] ?? null ) && in_array( $input['source'], Field::SOURCES, true ) ? $input['source'] : Field::SOURCE_NEW );

		return array(
			'post_types'      => $post_types,
			'campaigns'       => $campaigns,
			'show_in_filters' => array_values( array_intersect( Field::FILTER_SCOPES, $filters ) ),
			'show_by_default' => $by_default,
			'source'          => $source,
		);
	}

	/**
	 * Whether a field's type may change: always without values; with values only from
	 * dropdown (pick one) to multi-select (pick several) (SCR-SET-11).
	 *
	 * @param Field  $field  Field.
	 * @param string $type   New type.
	 * @param int    $values How many values it has.
	 */
	public static function can_change_type( Field $field, string $type, int $values ): bool {
		return 0 === $values || ( Field::DROPDOWN === $field->type && Field::MULTI_SELECT === $type );
	}

	/**
	 * Log the save and announce it (SET rule 6).
	 *
	 * @param Field|null $before Before (null when added).
	 * @param Field|null $after  After (null when deleted).
	 */
	private function saved( ?Field $before, ?Field $after ): void {
		$key = $after->key ?? $before->key ?? '';

		$this->activity?->log(
			'settings.saved',
			'settings',
			0,
			array(
				'before' => array( 'field' => null === $before ? null : self::summary( $before ) ),
				'after'  => array( 'field' => null === $after ? null : self::summary( $after ) ),
				'meta'   => array(
					'tab'  => 'fields',
					'keys' => array( 'fields.' . $key ),
				),
			)
		);

		/** This action is documented in hooks.md §1.5. */
		do_action( 'eorb_settings_saved', 'fields', array( 'fields.' . $key ), get_current_user_id() );
	}

	/**
	 * What the activity log keeps of a field.
	 *
	 * @param Field $field Field.
	 * @return array<string, mixed>
	 */
	private static function summary( Field $field ): array {
		return array(
			'key'             => $field->key,
			'label'           => $field->label,
			'type'            => $field->type,
			'is_active'       => $field->is_active,
			'show_by_default' => $field->show_by_default,
		);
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

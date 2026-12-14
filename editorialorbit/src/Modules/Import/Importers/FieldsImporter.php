<?php
/**
 * Custom field definitions (importer-bundle.md §4.5, M2-T11).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import\Importers;

use EditorialOrbit\Core\Fields\Field;
use EditorialOrbit\Core\Fields\FieldRepository;
use EditorialOrbit\Core\Fields\FieldService;
use EditorialOrbit\Core\Fields\FieldValues;
use EditorialOrbit\Modules\Import\ImportContext;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go to the report and REST JSON; screens escape them where they show them.

/**
 * Each field becomes an `eorb_fields` row through FieldService (same rules as Settings ›
 * Fields); a key the site already has is matched instead of created. Choices are stored by
 * their label, so record values are translated from the CMP value to the label (values()).
 */
final class FieldsImporter extends AbstractImporter {

	/**
	 * Build it.
	 *
	 * @param FieldRepository $fields  Field rows.
	 * @param FieldService    $service Field rules.
	 */
	public function __construct( private FieldRepository $fields, private FieldService $service ) {
	}

	/**
	 * {@inheritDoc}
	 */
	public function entity(): string {
		return 'fields';
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param int $local_id Local ID.
	 */
	protected function exists( int $local_id ): bool {
		return null !== $this->fields->find( $local_id );
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param int $local_id Local ID.
	 */
	protected function fingerprint( int $local_id ): ?array {
		$field = $this->fields->find( $local_id );

		return null === $field ? null : array(
			'label'       => $field->label,
			'helper_text' => $field->helper_text,
			'choices'     => $field->choices,
		);
	}

	/**
	 * Implements the Importer contract.
	 *
	 * @param array<string, mixed> $record  Record.
	 * @param string               $file    Bundle file.
	 * @param ImportContext        $context Run.
	 */
	public function import( array $record, string $file, ImportContext $context ): void {
		$this->guard(
			$context,
			$record,
			$file,
			function () use ( $record, $context ): void {
				$decision = $this->decide( $record, $context );
				$action   = $decision['action'];
				$field    = null === $decision['local_id'] ? null : $this->fields->find( $decision['local_id'] );

				if ( self::CREATE === $action ) {
					$key   = self::key( (string) $record['key'] );
					$field = $this->fields->find_by_key( $key ) ?? $this->service->create( array( 'key' => $key ) + $this->input( $record, $context ) );
				} elseif ( self::UPDATE === $action && null !== $field ) {
					$field = $this->service->update( $field->id, $this->input( $record, $context ) );
				} elseif ( self::CONFLICT === $action && null !== $field ) {
					$this->conflicted( $context, $record, $field->id );
				}

				if ( ! $field instanceof Field ) {
					throw new ImportFailure( 'eorb_import_failed', __( 'The field could not be saved.', 'editorialorbit' ) );
				}

				$this->counted( $context, $action );
				if ( self::CREATE === $action || self::UPDATE === $action ) {
					$this->remember( $context, $record, 'field', $field->id, $decision['source_hash'] );
				}
			}
		);
	}

	/**
	 * FieldService input.
	 *
	 * @param array<string, mixed> $record  Record.
	 * @param ImportContext        $context Run.
	 * @return array<string, mixed>
	 */
	private function input( array $record, ImportContext $context ): array {
		$type    = in_array( $record['type'] ?? '', Field::TYPES, true ) ? (string) $record['type'] : 'text';
		$targets = is_array( $record['targets'] ?? null ) ? $record['targets'] : array();
		$types   = array_values( array_filter( (array) ( $targets['post_types'] ?? array() ), static fn( $type ): bool => is_string( $type ) && in_array( $type, FieldService::allowed_post_types(), true ) ) );
		$choices = array();
		foreach ( (array) ( $record['choices'] ?? array() ) as $choice ) {
			if ( is_array( $choice ) ) {
				$choices[] = mb_substr( (string) ( $choice['label'] ?? $choice['value'] ?? '' ), 0, FieldService::CHOICE_MAX );
			}
		}

		$input = array(
			'label'       => $this->fit( $context, (string) $record['label'], FieldService::LABEL_MAX, __( 'Field names', 'editorialorbit' ) ),
			'type'        => $type,
			'helper_text' => mb_substr( (string) ( $record['helper_text'] ?? '' ), 0, FieldService::HELPER_MAX ),
			'targets'     => array(
				'post_types' => $types,
				'campaigns'  => ! empty( $targets['campaigns'] ),
			),
			'group_label' => mb_substr( (string) ( $record['group'] ?? '' ), 0, FieldService::GROUP_MAX ),
			'is_active'   => ! array_key_exists( 'is_active', $record ) || ! empty( $record['is_active'] ),
		);
		if ( in_array( $type, Field::CHOICE_TYPES, true ) ) {
			$input['choices'] = array() === $choices ? array( __( 'Other', 'editorialorbit' ) ) : array_slice( array_values( array_unique( $choices ) ), 0, FieldService::CHOICES_MAX );
		}
		if ( in_array( $type, Field::LIMITED_TYPES, true ) && isset( $record['char_limit'] ) && is_int( $record['char_limit'] ) && $record['char_limit'] > 0 ) {
			$input['char_limit'] = min( FieldService::LIMIT_MAX, $record['char_limit'] );
		}

		return $input;
	}

	/**
	 * A key the site accepts (lower-case letters, numbers, underscores).
	 *
	 * @param string $key Bundle key.
	 */
	public static function key( string $key ): string {
		$key = substr( trim( (string) preg_replace( '/[^a-z0-9_]+/', '_', strtolower( $key ) ), '_' ), 0, 64 );

		return '' === $key ? 'imported_field' : $key;
	}

	/**
	 * Translate a record's `fields` (bundle key → CMP value) into site keys and values
	 * (choices by label). Unknown keys are left out.
	 *
	 * @param array<string, mixed> $values  Bundle values.
	 * @param ImportContext        $context Run.
	 * @return array<string, mixed>
	 */
	public static function values( array $values, ImportContext $context ): array {
		$definitions = array();
		foreach ( $context->bundle->records( 'fields' ) as $field ) {
			$definitions[ (string) ( $field['key'] ?? '' ) ] = $field;
		}

		$out = array();
		foreach ( $values as $key => $value ) {
			$definition = $definitions[ (string) $key ] ?? null;
			if ( null === $definition ) {
				continue;
			}
			$labels = array();
			foreach ( (array) ( $definition['choices'] ?? array() ) as $choice ) {
				if ( is_array( $choice ) && isset( $choice['value'] ) ) {
					$labels[ (string) $choice['value'] ] = (string) ( $choice['label'] ?? $choice['value'] );
				}
			}
			if ( array() !== $labels ) {
				$value = is_array( $value )
					? array_map( static fn( $item ) => is_scalar( $item ) ? ( $labels[ (string) $item ] ?? (string) $item ) : $item, $value )
					: ( is_scalar( $value ) ? ( $labels[ (string) $value ] ?? $value ) : $value );
			}
			$out[ self::key( (string) $key ) ] = $value;
		}

		return $out;
	}

	/**
	 * Write a record's field values on a task or campaign; values the site refuses are
	 * reported, not fatal.
	 *
	 * @param array<string, mixed> $values      Bundle values.
	 * @param string               $object_type `task` or `campaign`.
	 * @param int                  $object_id   ID.
	 * @param string               $post_type   Task post type.
	 * @param int|null             $post_id     Task post.
	 * @param ImportContext        $context     Run.
	 */
	public static function write( array $values, string $object_type, int $object_id, string $post_type, ?int $post_id, ImportContext $context ): void {
		if ( array() === $values || ! $context->has( FieldValues::class ) ) {
			return;
		}
		$fields  = $context->get( FieldValues::class );
		$checked = $fields->check( self::values( $values, $context ), $object_type, $post_type );
		if ( array() !== $checked['values'] ) {
			$fields->write( $object_type, $object_id, $checked['values'], $post_id );
		}
		foreach ( $checked['errors'] as $key => $message ) {
			/* translators: 1: field key, 2: why it was left out. */
			$context->report->notice( sprintf( __( 'Some values of the field %1$s were left out: %2$s', 'editorialorbit' ), substr( (string) $key, 7 ), (string) $message ) );
		}
	}
}

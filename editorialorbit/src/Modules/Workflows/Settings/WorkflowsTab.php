<?php
/**
 * Steps tab: `eorb_settings_workflows` (settings-schema.md §3).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Settings;

use Closure;
use EditorialOrbit\Core\Settings\Tabs\TabSchema;
use EditorialOrbit\Modules\Workflows\Templates\WorkflowRepository;
use InvalidArgumentException;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go out as JSON (REST inline errors); the screen escapes them where it shows them.

/**
 * Which post types go through the steps, the default set of steps, "Ask for a brief first"
 * per post type and the editor options (EO-SET-005, EO-WF-001, EO-WF-014, EO-BRF-005; M1-T40).
 * The REST tab key stays `workflows`; the screen is Settings › Steps (`&tab=steps`, R48).
 *
 * @phpstan-import-type FieldSpec from TabSchema
 */
final class WorkflowsTab implements TabSchema {

	public const KEY = 'workflows';

	/**
	 * `fn(): WorkflowRepository`, resolved when a value is read or checked (boot must not
	 * touch the database).
	 *
	 * @var Closure
	 */
	private Closure $workflows;

	/**
	 * Build the tab.
	 *
	 * @param Closure $workflows `fn(): WorkflowRepository`.
	 */
	public function __construct( Closure $workflows ) {
		$this->workflows = $workflows;
	}

	/**
	 * The REST tab key.
	 */
	public function key(): string {
		return self::KEY;
	}

	/**
	 * `eorb_manage_workflows`.
	 */
	public function capability(): string {
		return 'eorb_manage_workflows';
	}

	/**
	 * Only while the Workflows (Steps) module is on.
	 */
	public function module(): ?string {
		return 'workflows';
	}

	/**
	 * Field specs.
	 *
	 * @return array<string, FieldSpec>
	 */
	public function fields(): array {
		return array(
			'gated_post_types'     => array(
				'type'     => 'custom',
				// Nothing until an administrator chooses it, in setup or here (R1002).
				'default'  => array(),
				'validate' => array( self::class, 'validate_post_types' ),
			),
			'default_workflow_id'  => array(
				'type'     => 'custom',
				'default'  => fn(): int => $this->builtin_id(),
				'validate' => fn( $value ): int => $this->validate_workflow_id( $value ),
			),
			'post_type_workflows'  => array(
				'type'     => 'custom',
				'default'  => array(),
				'validate' => fn( $value ): array => $this->validate_post_type_workflows( $value ),
			),
			'require_brief'        => array(
				'type'     => 'custom',
				'default'  => array(),
				'validate' => array( self::class, 'validate_require_brief' ),
			),
			'self_approval_admins' => array(
				'type'    => 'bool',
				'default' => true,
			),
			'editor_poll_seconds'  => array(
				'type'    => 'int',
				'default' => 30,
				'min'     => 15,
				'max'     => 300,
			),
			'classic_metabox'      => array(
				'type'    => 'bool',
				'default' => true,
			),
		);
	}

	/**
	 * Post types that can go through the steps: registered with `show_ui`, not attachments.
	 *
	 * @return array<string, string> slug => singular label
	 */
	public static function eligible_post_types(): array {
		$types = array();
		foreach ( get_post_types( array( 'show_ui' => true ), 'objects' ) as $slug => $object ) {
			if ( 'attachment' === $slug || str_starts_with( (string) $slug, 'wp_' ) ) {
				continue;
			}
			$types[ (string) $slug ] = (string) $object->labels->singular_name;
		}

		return $types;
	}

	/**
	 * A list of eligible post types, without duplicates.
	 *
	 * @param mixed $value Submitted value.
	 * @return list<string>
	 * @throws InvalidArgumentException With the inline error message.
	 */
	public static function validate_post_types( $value ): array {
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			throw new InvalidArgumentException( __( 'Send a list of content types.', 'editorialorbit' ) );
		}

		$eligible = self::eligible_post_types();
		$clean    = array();
		foreach ( $value as $type ) {
			if ( ! is_string( $type ) || ! isset( $eligible[ $type ] ) ) {
				/* translators: %s: post type key. */
				throw new InvalidArgumentException( sprintf( __( '"%s" can\'t go through steps.', 'editorialorbit' ), is_scalar( $type ) ? (string) $type : '' ) );
			}
			$clean[] = $type;
		}

		return array_values( array_unique( $clean ) );
	}

	/**
	 * `require_brief`: post type => bool, eligible post types only.
	 *
	 * @param mixed $value Submitted value.
	 * @return array<string, bool>
	 * @throws InvalidArgumentException With the inline error message.
	 */
	public static function validate_require_brief( $value ): array {
		if ( ! is_array( $value ) || ( array() !== $value && array_is_list( $value ) ) ) {
			throw new InvalidArgumentException( __( 'Send each content type with on or off.', 'editorialorbit' ) );
		}

		$eligible = self::eligible_post_types();
		$clean    = array();
		foreach ( $value as $type => $on ) {
			if ( ! isset( $eligible[ (string) $type ] ) ) {
				/* translators: %s: post type key. */
				throw new InvalidArgumentException( sprintf( __( '"%s" can\'t go through steps.', 'editorialorbit' ), (string) $type ) );
			}
			if ( ! is_bool( $on ) ) {
				throw new InvalidArgumentException( __( 'Choose on or off.', 'editorialorbit' ) );
			}
			$clean[ (string) $type ] = $on;
		}

		return $clean;
	}

	/**
	 * An existing, active workflow with a version.
	 *
	 * @param mixed $value Submitted value.
	 * @throws InvalidArgumentException With the inline error message.
	 */
	public function validate_workflow_id( $value ): int {
		$id       = is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ? (int) $value : 0;
		$workflow = $this->repository()->find( $id );
		if ( null === $workflow || ! $workflow->is_active || null === $workflow->current_version_id ) {
			throw new InvalidArgumentException( __( 'Choose a set of steps that is turned on.', 'editorialorbit' ) );
		}

		return $workflow->id;
	}

	/**
	 * `post_type_workflows`: eligible post type => active workflow ID.
	 *
	 * @param mixed $value Submitted value.
	 * @return array<string, int>
	 * @throws InvalidArgumentException With the inline error message.
	 */
	public function validate_post_type_workflows( $value ): array {
		if ( ! is_array( $value ) || ( array() !== $value && array_is_list( $value ) ) ) {
			throw new InvalidArgumentException( __( 'Send each content type with a set of steps.', 'editorialorbit' ) );
		}

		$eligible = self::eligible_post_types();
		$clean    = array();
		foreach ( $value as $type => $id ) {
			if ( ! isset( $eligible[ (string) $type ] ) ) {
				/* translators: %s: post type key. */
				throw new InvalidArgumentException( sprintf( __( '"%s" can\'t go through steps.', 'editorialorbit' ), (string) $type ) );
			}
			$clean[ (string) $type ] = $this->validate_workflow_id( $id );
		}

		return $clean;
	}

	/**
	 * Workflow storage.
	 */
	private function repository(): WorkflowRepository {
		$repository = ( $this->workflows )();
		assert( $repository instanceof WorkflowRepository );

		return $repository;
	}

	/**
	 * The built-in workflow's ID, or 0 before it's installed.
	 */
	private function builtin_id(): int {
		$builtin = $this->repository()->find_builtin();

		return null === $builtin ? 0 : $builtin->id;
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

<?php
/**
 * Template rules: save, rename, edit, duplicate, delete and list (EO-PLAN-029, SCR-PLAN-14/15).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Templates;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Capabilities\MetaCaps;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; the screens escape them where they show them.

/**
 * Names are 1–191 characters and unique per type among live templates (any case). A template
 * is saved from a campaign or task the person can see, or from a payload. "Only me" templates
 * are visible to their creator alone (others get 404). Deleting is soft and never changes the
 * records created from it. Activity: `template.created`, `template.updated`,
 * `template.deleted` (and `template.applied` from TemplateApplier).
 */
class TemplateService {

	public const MAX_NAME        = 191;
	public const MAX_DESCRIPTION = 1000;

	/**
	 * Build the service.
	 *
	 * @param TemplateRepository $templates Storage.
	 * @param TemplateBuilder    $builder   Save as template.
	 * @param CampaignRepository $campaigns Campaigns.
	 * @param TaskRepository     $tasks     Tasks.
	 * @param ActivityLogger     $activity  Activity log.
	 */
	public function __construct(
		private TemplateRepository $templates,
		private TemplateBuilder $builder,
		private CampaignRepository $campaigns,
		private TaskRepository $tasks,
		private ActivityLogger $activity
	) {}

	/**
	 * A template the user may see, or null.
	 *
	 * @param int $id      Template ID.
	 * @param int $user_id User.
	 */
	public function visible( int $id, int $user_id ): ?Template {
		$template = $this->templates->get( $id );

		return null !== $template && $template->is_visible_to( $user_id ) ? $template : null;
	}

	/**
	 * A deleted template the user may bring back, or null (not deleted, unknown, or "Only me"
	 * of someone else).
	 *
	 * @param int $id      Template ID.
	 * @param int $user_id User.
	 */
	public function restorable( int $id, int $user_id ): ?Template {
		$template = $this->templates->get( $id, true );
		if ( null === $template || null === $template->deleted_at ) {
			return null;
		}

		// Who could see it before it was deleted.
		return TemplatePayload::VISIBILITY_EVERYONE === $template->visibility() || ( $user_id > 0 && $user_id === $template->created_by ) ? $template : null;
	}

	/**
	 * The templates a user may see, of one type or both, with how often each was used.
	 *
	 * @param string|null $type    Type.
	 * @param int         $user_id User.
	 * @return array{templates: list<Template>, usage: array<int, int>}
	 */
	public function list_for( ?string $type, int $user_id ): array {
		$templates = array_values( array_filter( $this->templates->live( $type ), static fn( Template $t ): bool => $t->is_visible_to( $user_id ) ) );

		return array(
			'templates' => $templates,
			'usage'     => $this->templates->usage( $templates ),
		);
	}

	/**
	 * Uses of one template.
	 *
	 * @param Template $template Template.
	 */
	public function usage_of( Template $template ): int {
		return $this->templates->usage( array( $template ) )[ $template->id ] ?? 0;
	}

	/**
	 * Save a new template (`POST /templates`).
	 *
	 * @param array<string, mixed> $input   `type`, `name`, `description?`, `from_campaign_id?` | `from_task_id?` | `payload`, `include?`, `dates?`, `visibility?`.
	 * @param int                  $user_id Who saves.
	 * @throws RestError `400 rest_invalid_param` with per-field messages.
	 */
	public function create( array $input, int $user_id ): Template {
		$errors = array();

		$from_campaign = self::positive( $input['from_campaign_id'] ?? null );
		$from_task     = self::positive( $input['from_task_id'] ?? null );

		$type = isset( $input['type'] ) && is_string( $input['type'] ) ? $input['type'] : null;
		if ( null === $type ) {
			$type = null !== $from_campaign ? Template::TYPE_CAMPAIGN : ( null !== $from_task ? Template::TYPE_TASK : null );
		}
		if ( null === $type || ! in_array( $type, Template::TYPES, true ) ) {
			$errors['type'] = __( 'Choose campaign or task.', 'editorialorbit' );
			$type           = Template::TYPE_CAMPAIGN;
		}
		if ( null !== $from_campaign && null !== $from_task ) {
			$errors['from_task_id'] = __( 'Save a campaign or a task, not both.', 'editorialorbit' );
		} elseif ( ( null !== $from_campaign && Template::TYPE_CAMPAIGN !== $type ) || ( null !== $from_task && Template::TYPE_TASK !== $type ) ) {
			$errors['type'] = __( 'The type doesn\'t match what you are saving.', 'editorialorbit' );
		}

		$name        = $this->clean_name( $input['name'] ?? null, $type, 0, $errors );
		$description = $this->clean_description( $input['description'] ?? '', $errors );

		$include    = TemplatePayload::clean_include( $input['include'] ?? null );
		$dates      = TemplatePayload::DATES_NONE === ( $input['dates'] ?? null ) ? TemplatePayload::DATES_NONE : TemplatePayload::DATES_RELATIVE;
		$visibility = TemplatePayload::VISIBILITY_ME === ( $input['visibility'] ?? null ) ? TemplatePayload::VISIBILITY_ME : TemplatePayload::VISIBILITY_EVERYONE;

		$raw    = null;
		$source = null;
		if ( null !== $from_campaign ) {
			$source = $this->campaigns->get( $from_campaign );
			if ( null === $source || ! current_user_can( MetaCaps::VIEW_CAMPAIGN, $source->id ) ) {
				$errors['from_campaign_id'] = __( 'Choose a campaign that exists.', 'editorialorbit' );
				$source                     = null;
			} else {
				$raw = $this->builder->from_campaign( $source, $include, $dates, $visibility );
			}
		} elseif ( null !== $from_task ) {
			$source = $this->tasks->get( $from_task );
			if ( null === $source || null !== $source->archived_at || ! current_user_can( MetaCaps::VIEW_TASK, $source->id ) ) {
				$errors['from_task_id'] = __( 'Choose a task that exists.', 'editorialorbit' );
				$source                 = null;
			} else {
				$raw = $this->builder->from_task( $source, $include, $dates, $visibility );
			}
		} elseif ( array_key_exists( 'payload', $input ) && is_array( $input['payload'] ) ) {
			$raw = $input['payload'] + array(
				'dates'      => $dates,
				'visibility' => $visibility,
				'include'    => $include,
			);
		} elseif ( ! isset( $errors['type'] ) ) {
			$errors['payload'] = __( 'Save a campaign or a task, or send what the template creates.', 'editorialorbit' );
		}

		if ( null !== $raw && null !== $source ) {
			/**
			 * Filters the payload of "Save as template" before it is checked and stored.
			 *
			 * @param array  $payload The payload (TemplatePayload shape).
			 * @param string $type    `campaign` or `task`.
			 * @param object $source  The Campaign or Task being saved.
			 */
			$raw = (array) apply_filters( 'eorb_template_payload', $raw, $type, $source );
		}

		$payload = array();
		if ( null !== $raw ) {
			$payload = TemplatePayload::clean( $type, $raw, $errors );
		}

		self::fail_if( $errors );

		$id       = $this->templates->insert(
			array(
				'type'        => $type,
				'name'        => $name,
				'description' => $description,
				'payload'     => $payload,
				'created_by'  => $user_id,
			)
		);
		$template = $this->require_template( $id );

		$this->activity->log(
			'template.created',
			'template',
			$template->id,
			array(
				'campaign_id' => null !== $from_campaign && null !== $source ? $from_campaign : null,
				'task_id'     => null !== $from_task && null !== $source ? $from_task : null,
				'after'       => array(
					'type' => $template->type,
					'name' => $template->name,
				),
				'meta'        => null === $source ? null : array(
					'from' => array(
						'type' => null !== $from_campaign ? 'campaign' : 'task',
						'id'   => (int) ( null !== $from_campaign ? $from_campaign : $from_task ),
					),
				),
			)
		);

		return $template;
	}

	/**
	 * Rename or edit a template (`PATCH /templates/{id}`). Records made from it don't change.
	 *
	 * @param Template             $template Template.
	 * @param array<string, mixed> $input    `name?`, `description?`, `payload?`, `visibility?`, `dates?`.
	 * @throws RestError `400 rest_invalid_param`.
	 */
	public function update( Template $template, array $input ): Template {
		$errors  = array();
		$changes = array();

		if ( array_key_exists( 'name', $input ) ) {
			$changes['name'] = $this->clean_name( $input['name'], $template->type, $template->id, $errors );
		}
		if ( array_key_exists( 'description', $input ) ) {
			$changes['description'] = $this->clean_description( $input['description'] ?? '', $errors );
		}

		$raw = null;
		if ( array_key_exists( 'payload', $input ) ) {
			$raw = is_array( $input['payload'] ) ? $input['payload'] : array();
		}
		foreach ( array( 'visibility', 'dates' ) as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$raw         = $raw ?? $template->payload;
				$raw[ $key ] = $input[ $key ];
			}
		}
		if ( null !== $raw ) {
			$raw               += array(
				'visibility' => $template->visibility(),
				'include'    => $template->payload['include'] ?? null,
				'dates'      => $template->payload['dates'] ?? null,
			);
			$changes['payload'] = TemplatePayload::clean( $template->type, $raw, $errors );
		}

		self::fail_if( $errors );

		$before = array();
		$after  = array();
		foreach ( array( 'name', 'description' ) as $key ) {
			if ( isset( $changes[ $key ] ) && $changes[ $key ] !== $template->{$key} ) {
				$before[ $key ] = $template->{$key};
				$after[ $key ]  = $changes[ $key ];
			}
		}
		if ( isset( $changes['payload'] ) && $changes['payload'] !== $template->payload ) {
			$after['payload_changed'] = true;
		} else {
			unset( $changes['payload'] );
		}

		if ( array() === $after ) {
			return $template;
		}

		$this->templates->update( $template->id, $changes );
		$updated = $this->require_template( $template->id );

		$this->activity->log(
			'template.updated',
			'template',
			$template->id,
			array(
				'before' => $before,
				'after'  => $after,
			)
		);

		return $updated;
	}

	/**
	 * Copy a template (`POST /templates/{id}/duplicate`); the copy is the caller's.
	 *
	 * @param Template $template Template.
	 * @param mixed    $name     New name, or null for "<name> (copy)".
	 * @param int      $user_id  Who duplicates.
	 * @throws RestError `400 rest_invalid_param`.
	 */
	public function duplicate( Template $template, $name, int $user_id ): Template {
		$errors = array();
		if ( null === $name || '' === $name ) {
			/* translators: %s: template name. */
			$name = $this->free_name( $template->type, sprintf( __( '%s (copy)', 'editorialorbit' ), $template->name ) );
		}
		$name = $this->clean_name( $name, $template->type, 0, $errors );
		self::fail_if( $errors );

		$id   = $this->templates->insert(
			array(
				'type'        => $template->type,
				'name'        => $name,
				'description' => $template->description,
				'payload'     => $template->payload,
				'created_by'  => $user_id,
			)
		);
		$copy = $this->require_template( $id );

		$this->activity->log(
			'template.created',
			'template',
			$copy->id,
			array(
				'after' => array(
					'type' => $copy->type,
					'name' => $copy->name,
				),
				'meta'  => array( 'duplicated_from' => $template->id ),
			)
		);

		return $copy;
	}

	/**
	 * Soft-delete a template (`DELETE /templates/{id}`).
	 *
	 * @param Template $template Template.
	 */
	public function delete( Template $template ): void {
		$this->templates->soft_delete( $template->id );

		$this->activity->log(
			'template.deleted',
			'template',
			$template->id,
			array(
				'before' => array(
					'type' => $template->type,
					'name' => $template->name,
				),
			)
		);
	}

	/**
	 * Undo a delete (`POST /templates/{id}/restore`, M1-T110). Refused when another template
	 * of the type took its name meanwhile.
	 *
	 * @param Template $template A soft-deleted template.
	 * @throws RestError `409 eorb_template_name_taken`.
	 */
	public function restore( Template $template ): Template {
		if ( $this->templates->name_taken( $template->type, $template->name, $template->id ) ) {
			throw new RestError(
				'eorb_template_name_taken',
				/* translators: %s: template name. */
				sprintf( __( 'Another template is now called “%s”. Rename it first, then try again.', 'editorialorbit' ), $template->name ),
				409
			);
		}

		$this->templates->restore( $template->id );
		$restored = $this->require_template( $template->id );

		$this->activity->log(
			'template.restored',
			'template',
			$template->id,
			array(
				'after' => array(
					'type' => $template->type,
					'name' => $template->name,
				),
			)
		);

		return $restored;
	}

	/**
	 * A checked name.
	 *
	 * @param mixed                 $raw    Name.
	 * @param string                $type   Template type.
	 * @param int                   $except Template being renamed.
	 * @param array<string, string> $errors Errors so far.
	 */
	private function clean_name( $raw, string $type, int $except, array &$errors ): string {
		$name = is_string( $raw ) ? trim( sanitize_text_field( $raw ) ) : '';
		if ( '' === $name ) {
			$errors['name'] = __( 'Name the template.', 'editorialorbit' );
			return '';
		}
		if ( mb_strlen( $name ) > self::MAX_NAME ) {
			/* translators: %d: most characters. */
			$errors['name'] = sprintf( __( 'Use up to %d characters.', 'editorialorbit' ), self::MAX_NAME );
			return $name;
		}
		if ( $this->templates->name_taken( $type, $name, $except ) ) {
			/* translators: %s: template name. */
			$errors['name'] = sprintf( __( 'You already have a template called “%s”. Pick another name.', 'editorialorbit' ), $name );
		}

		return $name;
	}

	/**
	 * A checked description.
	 *
	 * @param mixed                 $raw    Description.
	 * @param array<string, string> $errors Errors so far.
	 */
	private function clean_description( $raw, array &$errors ): string {
		if ( null === $raw ) {
			return '';
		}
		if ( ! is_string( $raw ) ) {
			$errors['description'] = __( 'Use text for the description.', 'editorialorbit' );
			return '';
		}
		$description = trim( sanitize_textarea_field( $raw ) );
		if ( mb_strlen( $description ) > self::MAX_DESCRIPTION ) {
			/* translators: %d: most characters. */
			$errors['description'] = sprintf( __( 'Use up to %d characters.', 'editorialorbit' ), self::MAX_DESCRIPTION );
		}

		return $description;
	}

	/**
	 * A name not yet taken: the given one, else with " 2", " 3" … added.
	 *
	 * @param string $type Type.
	 * @param string $name Wanted name.
	 */
	private function free_name( string $type, string $name ): string {
		$name      = mb_substr( $name, 0, self::MAX_NAME - 4 );
		$candidate = $name;
		$i         = 2;
		while ( $i < 100 && $this->templates->name_taken( $type, $candidate ) ) {
			$candidate = $name . ' ' . $i;
			++$i;
		}

		return $candidate;
	}

	/**
	 * The template just written.
	 *
	 * @param int $id Template ID.
	 * @throws RestError `409 eorb_conflict` when it can't be read back.
	 */
	private function require_template( int $id ): Template {
		$template = $this->templates->get( $id );
		if ( null === $template ) {
			throw new RestError( 'eorb_conflict', __( 'The template couldn\'t be saved. Try again.', 'editorialorbit' ), 409 );
		}

		return $template;
	}

	/**
	 * A positive integer, or null.
	 *
	 * @param mixed $raw Value.
	 */
	private static function positive( $raw ): ?int {
		return is_numeric( $raw ) && (int) $raw > 0 ? (int) $raw : null;
	}

	/**
	 * Throw `400 rest_invalid_param` when there are errors.
	 *
	 * @param array<string, string> $errors Field => message.
	 * @throws RestError When there are errors.
	 */
	private static function fail_if( array $errors ): void {
		if ( array() === $errors ) {
			return;
		}

		throw new RestError(
			'rest_invalid_param',
			/* translators: %s: comma-separated field names. */
			sprintf( __( 'Invalid parameter(s): %s', 'editorialorbit' ), implode( ', ', array_keys( $errors ) ) ),
			400,
			array( 'params' => $errors )
		);
	}
}

<?php
/**
 * Installs the built-in "Review and approve" workflow (EO-WF-001).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Templates;

defined( 'ABSPATH' ) || exit;

/**
 * Draft (assignee: the task author) → Approval (the Approver role, approval step). Safe to run
 * more than once: it does nothing when a built-in workflow exists.
 */
class DefaultWorkflowInstaller {

	public const SETTINGS_OPTION = 'eorb_settings_workflows';

	/**
	 * Storage.
	 *
	 * @var WorkflowRepository
	 */
	private WorkflowRepository $workflows;

	/**
	 * Build the installer.
	 *
	 * @param WorkflowRepository $workflows Storage.
	 */
	public function __construct( WorkflowRepository $workflows ) {
		$this->workflows = $workflows;
	}

	/**
	 * The default version settings (R18: Free always resets approval on edit).
	 *
	 * @return array<string, mixed>
	 */
	public static function default_settings(): array {
		return array(
			'reset_approval_on_edit' => true,
			'business_days'          => false,
			'checklist'              => array(),
		);
	}

	/**
	 * The built-in steps.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function default_steps(): array {
		return array(
			array(
				'step_key'    => 'draft',
				'name'        => __( 'Draft', 'editorialorbit' ),
				'assignees'   => array( array( 'type' => 'author' ) ),
				'actions'     => array( 'writeEditContent' ),
				'is_approval' => false,
			),
			array(
				'step_key'    => 'approval',
				'name'        => __( 'Approval', 'editorialorbit' ),
				'assignees'   => array(
					array(
						'type'  => 'role',
						'value' => 'eorb_approver',
					),
				),
				'actions'     => array( 'approve' ),
				'is_approval' => true,
			),
		);
	}

	/**
	 * Install the built-in workflow if missing, and make it the default when there is none.
	 *
	 * @return int The built-in workflow's ID.
	 */
	public function install(): int {
		$existing = $this->workflows->find_builtin();
		if ( null !== $existing && null !== $existing->current_version_id ) {
			$this->remember_default( $existing->id );
			return $existing->id;
		}

		$id = null !== $existing
			? $existing->id
			: $this->workflows->insert_workflow( __( 'Review and approve', 'editorialorbit' ), null === $this->workflows->find_default(), true, 0 );

		$this->workflows->add_version( $id, __( 'Review and approve', 'editorialorbit' ), '', self::default_settings(), self::default_steps(), 0 );
		$this->remember_default( $id );

		return $id;
	}

	/**
	 * Store `default_workflow_id` when the setting has none (settings-schema §3).
	 *
	 * @param int $id Workflow ID.
	 */
	private function remember_default( int $id ): void {
		$settings = get_option( self::SETTINGS_OPTION, array() );
		$settings = is_array( $settings ) ? $settings : array();

		if ( empty( $settings['default_workflow_id'] ) ) {
			$settings['default_workflow_id'] = $id;
			update_option( self::SETTINGS_OPTION, $settings );
		}
	}
}

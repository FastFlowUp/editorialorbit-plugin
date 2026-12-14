<?php
/**
 * "Require a campaign" on new tasks (EO-PLAN-030, M1-T108).
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\Campaigns;

use EditorialOrbit\Core\Settings\SettingsRepository;
use EditorialOrbit\Modules\Plan\Tasks\PostLinker;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Support\Url;
use WP_Error;
use WP_Post;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * When `eorb_settings_general.require_campaign` is on, every new task needs a campaign:
 *
 * - `POST /tasks` without `campaign_id` answers `400 eorb_campaign_required` (checked on
 *   `rest_dispatch_request`, after the route's permission check and before the task exists).
 * - The first save of a new post of a gated type through REST (the block editor, or another
 *   app) answers the same, before the post (and so its task) is created. A REST save can't
 *   carry a campaign, so new posts start from the Plan page instead.
 * - Posts › Add New for a gated type opens the Plan page's quick create (`new=task`), where
 *   the campaign field is required, instead of creating a campaign-less task.
 * - `GET /tasks/filters` gains `require_campaign`, so quick create and "+ New" mark the
 *   field required and refuse an empty one with "Choose a campaign".
 *
 * Existing tasks without a campaign can still be saved, and nothing else is refused: imports
 * (`WP_IMPORTING`), campaign templates (their tasks are created inside a campaign), WP-CLI's
 * backfill (R230) and other code calling `wp_insert_post()` create tasks as before.
 */
class RequireCampaign {

	public const CODE = 'eorb_campaign_required';

	/**
	 * Build the rule.
	 *
	 * @param SettingsRepository|null $settings Settings (null: the rule is off).
	 * @param PostLinker              $linker   Knows the gated post types.
	 * @param TaskRepository          $tasks    Tasks, to tell a first save from a later one.
	 */
	public function __construct(
		private ?SettingsRepository $settings,
		private PostLinker $linker,
		private TaskRepository $tasks
	) {}

	/**
	 * Whether "Require a campaign" is on (always off without Pro: SettingsRepository ignores
	 * Pro-only fields then).
	 */
	public function is_on(): bool {
		return null !== $this->settings && true === $this->settings->get( 'general', 'require_campaign' );
	}

	/**
	 * The refusal, with the field it belongs to for forms.
	 */
	public static function error(): WP_Error {
		$message = __( 'Choose a campaign', 'editorialorbit' );

		return new WP_Error(
			self::CODE,
			$message,
			array(
				'status' => 400,
				'params' => array( 'campaign_id' => $message ),
			)
		);
	}

	/**
	 * `rest_dispatch_request` (after TaskCampaigns::check_write()): `POST /tasks` needs a
	 * `campaign_id`.
	 *
	 * @param mixed $result  Null to let the route run.
	 * @param mixed $request Request.
	 * @return mixed
	 */
	public function check_rest_create( $result, $request ) {
		if ( null !== $result || ! $request instanceof WP_REST_Request ) {
			return $result;
		}
		if ( 'POST' !== $request->get_method() || '/editorialorbit/v1/tasks' !== untrailingslashit( $request->get_route() ) ) {
			return $result;
		}
		if ( ! $this->is_on() || self::has_campaign( $request->get_param( 'campaign_id' ) ) ) {
			return $result;
		}

		return self::error();
	}

	/**
	 * `rest_api_init` (99): `rest_pre_insert_{post_type}` for every gated type.
	 */
	public function register_rest_filters(): void {
		foreach ( $this->linker->gated_post_types() as $type ) {
			if ( false === has_filter( 'rest_pre_insert_' . $type, array( $this, 'check_post_insert' ) ) ) {
				add_filter( 'rest_pre_insert_' . $type, array( $this, 'check_post_insert' ), 20 );
			}
		}
	}

	/**
	 * `rest_pre_insert_{post_type}`: refuse the first save of a new gated post. A save of a
	 * post that already exists (anything but an auto-draft) or already has a task passes.
	 *
	 * @param mixed $prepared Prepared post, or an error from an earlier filter.
	 * @return mixed
	 */
	public function check_post_insert( $prepared ) {
		if ( is_wp_error( $prepared ) || ! $prepared instanceof \stdClass || ! $this->is_on() ) {
			return $prepared;
		}

		$id = isset( $prepared->ID ) ? (int) $prepared->ID : 0;
		if ( ! $this->is_first_save( $id ) ) {
			return $prepared;
		}

		return self::error();
	}

	/**
	 * `load-post-new.php` (priority 0, before the free plugin's own Add New at 1): a gated
	 * type opens quick create on the Plan page instead.
	 */
	public function on_post_new(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing on core's own screen.
		$post_type = isset( $_GET['post_type'] ) ? sanitize_key( wp_unslash( $_GET['post_type'] ) ) : 'post';

		$target = $this->add_new_target( $post_type, get_current_user_id() );
		if ( null === $target ) {
			return;
		}

		wp_safe_redirect( $target );
		exit;
	}

	/**
	 * Where Posts › Add New goes while the rule is on: the Plan page with quick create open.
	 * Null when the rule is off, the type isn't gated or the user can't create tasks (core's
	 * Add New then runs, and its first REST save is refused).
	 *
	 * @param string $post_type Post type.
	 * @param int    $user_id   User.
	 */
	public function add_new_target( string $post_type, int $user_id ): ?string {
		if ( ! $this->is_on() || ! $this->linker->is_gated( $post_type ) || ! user_can( $user_id, 'eorb_create_tasks' ) ) {
			return null;
		}

		return Url::admin( 'eorb-plan', array( 'new' => 'task' ) );
	}

	/**
	 * `eorb_task_filters`: tell quick create that the campaign is required.
	 *
	 * @param mixed $filters `GET /tasks/filters` body.
	 * @return mixed
	 */
	public function task_filters( $filters ) {
		if ( is_array( $filters ) ) {
			$filters['require_campaign'] = $this->is_on();
		}

		return $filters;
	}

	/**
	 * Whether saving post `$id` would create its task: a new post, or an auto-draft (the
	 * block editor's Add New) that has no task yet.
	 *
	 * @param int $id Post ID; 0 for a new post.
	 */
	private function is_first_save( int $id ): bool {
		if ( $id <= 0 ) {
			return true;
		}

		$post = get_post( $id );
		if ( ! $post instanceof WP_Post || 'auto-draft' !== $post->post_status ) {
			return false;
		}

		return null === $this->tasks->find_by_post( $id );
	}

	/**
	 * Whether a `campaign_id` value names a campaign (TaskCampaigns::check_write() has
	 * already refused one that doesn't exist).
	 *
	 * @param mixed $value Raw value.
	 */
	private static function has_campaign( $value ): bool {
		return is_numeric( $value ) && (int) $value > 0;
	}
}

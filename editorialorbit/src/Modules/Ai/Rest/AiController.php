<?php
/**
 * AI feature routes (rest-api.md §8): models, test, SEO, brief, brand check, meta description,
 * featured image and decisions.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Ai\Rest;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Ai\AiRunner;
use EditorialOrbit\Modules\Ai\Features\BrandCheck;
use EditorialOrbit\Modules\Ai\Features\BriefDraft;
use EditorialOrbit\Modules\Ai\Features\FeaturedImageSuggest;
use EditorialOrbit\Modules\Ai\Features\GeoTips;
use EditorialOrbit\Modules\Ai\Features\MetaDescription;
use EditorialOrbit\Modules\Ai\Features\Prompt;
use EditorialOrbit\Modules\Ai\Features\Seo;
use EditorialOrbit\Modules\Ai\PriceTable;
use EditorialOrbit\Modules\Ai\Providers\AnthropicProvider;
use EditorialOrbit\Modules\Ai\Providers\OpenAiProvider;
use EditorialOrbit\Modules\Ai\Schemas;
use EditorialOrbit\Modules\Governance\Disclosures\DocText;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Editor\ContentRepository;
use EditorialOrbit\Providers\Contracts\ProviderException;
use EditorialOrbit\Providers\ProviderRegistry;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * The routes exist only while the AI module is on (AI rule 8: `404 rest_no_route` otherwise).
 * No route writes post content, status, assignee, schedule or approval (EO-AI-009): output is
 * a suggestion the person applies in the editor.
 */
final class AiController extends AiRestController {

	/**
	 * Features a decision can be about.
	 */
	public const DECISION_FEATURES = array( 'seo', 'brief', 'brand_check', 'alt_text', 'meta_description', 'featured_image', 'geo_tips', 'rewrite' );

	/**
	 * Longest draft a request may carry, in characters (markup included): well above every
	 * feature's prompt limit, so the request is refused before any work on an oversized body.
	 */
	public const MAX_CONTENT = 400000;

	/**
	 * Parts a decision can change (EO-AI-015).
	 */
	public const PARTS = array( 'body', 'title', 'excerpt', 'seo_title', 'seo_description', 'brief', 'alt_text', 'featured_image' );

	/**
	 * Build it.
	 *
	 * @param AiRunner               $runner    Runner.
	 * @param ProviderRegistry       $providers Providers.
	 * @param Seo                    $seo       SEO.
	 * @param MetaDescription        $meta      Meta description.
	 * @param BrandCheck             $brand     Brand check.
	 * @param BriefDraft             $brief     Brief draft.
	 * @param FeaturedImageSuggest   $featured  Featured image.
	 * @param TaskRepository         $tasks     Tasks.
	 * @param ContentRepository|null $contents  Editor content.
	 * @param ActivityLogger|null    $activity  Activity log.
	 * @param GeoTips|null           $geo       AI search tips.
	 */
	public function __construct(
		private AiRunner $runner,
		private ProviderRegistry $providers,
		private Seo $seo,
		private MetaDescription $meta,
		private BrandCheck $brand,
		private BriefDraft $brief,
		private FeaturedImageSuggest $featured,
		private TaskRepository $tasks,
		private ?ContentRepository $contents = null,
		private ?ActivityLogger $activity = null,
		private ?GeoTips $geo = null
	) {
		parent::__construct();
	}

	/**
	 * Register the routes.
	 */
	public function register_routes(): void {
		$integrations = fn() => $this->authorize( 'eorb_manage_integrations' );
		$provider_arg = array(
			'type' => 'string',
			'enum' => array( 'anthropic', 'openai', 'wp_core', 'cloud' ),
		);

		register_rest_route(
			self::NAMESPACE,
			'/ai/models',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'models' ),
				'permission_callback' => $integrations,
				'args'                => array( 'provider' => $provider_arg + array( 'required' => true ) ),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/ai/test',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'test' ),
				'permission_callback' => $integrations,
				'args'                => array(
					'provider' => $provider_arg,
					'model'    => array(
						'type'      => 'string',
						'maxLength' => 100,
					),
				),
			)
		);
		$content_args = array(
			'post_id' => array(
				'type'    => 'integer',
				'default' => 0,
				'minimum' => 0,
			),
			'task_id' => array(
				'type'    => 'integer',
				'default' => 0,
				'minimum' => 0,
			),
			'title'   => array(
				'type'      => 'string',
				'default'   => '',
				'maxLength' => 500,
			),
			'content' => array(
				'type'      => 'string',
				'default'   => '',
				'maxLength' => self::MAX_CONTENT,
			),
		);
		$by_post      = fn( WP_REST_Request $request ) => $this->can_use( (int) $request->get_param( 'post_id' ), (int) $request->get_param( 'task_id' ) );
		register_rest_route(
			self::NAMESPACE,
			'/ai/seo',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'seo' ),
				'permission_callback' => $by_post,
				'args'                => $content_args + array(
					'focus_keyword' => array(
						'type'      => 'string',
						'maxLength' => 100,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/ai/meta-description',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'meta_description' ),
				'permission_callback' => $by_post,
				'args'                => $content_args + array(
					'excerpt' => array(
						'type'      => 'string',
						'default'   => '',
						'maxLength' => 5000,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/ai/brand-check',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'brand_check' ),
				'permission_callback' => $by_post,
				'args'                => $content_args + array(
					'selection' => array(
						'type'      => 'string',
						'maxLength' => 30000,
					),
					'mode'      => array(
						'type'    => 'string',
						'enum'    => array( 'full', 'local' ),
						'default' => 'full',
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/ai/brief',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'brief' ),
				'permission_callback' => fn( WP_REST_Request $request ) => $this->can_brief( (int) $request->get_param( 'task_id' ) ),
				'args'                => array(
					'task_id'         => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
					),
					'sections_filled' => array(
						'type'    => 'array',
						'items'   => array( 'type' => 'string' ),
						'default' => array(),
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/ai/featured-image',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'featured_image' ),
				'permission_callback' => fn( WP_REST_Request $request ) => $this->can_use( 0, (int) $request->get_param( 'task_id' ) ),
				'args'                => array(
					'task_id' => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/ai/geo-tips',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'geo_tips' ),
				'permission_callback' => fn( WP_REST_Request $request ) => $this->can_use( 0, (int) $request->get_param( 'task_id' ) ),
				'args'                => array(
					'task_id'       => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
					),
					'failed_checks' => array(
						'type'     => 'array',
						'items'    => array(
							'type'      => 'string',
							'maxLength' => 40,
						),
						'maxItems' => 20,
						'default'  => array(),
					),
					'title'         => array(
						'type'      => 'string',
						'default'   => '',
						'maxLength' => 500,
					),
					'content'       => array(
						'type'      => 'string',
						'default'   => '',
						'maxLength' => self::MAX_CONTENT,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/ai/decisions',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'decision' ),
				'permission_callback' => $by_post,
				'args'                => array(
					'feature'       => array(
						'type'     => 'string',
						'enum'     => self::DECISION_FEATURES,
						'required' => true,
					),
					'decision'      => array(
						'type'     => 'string',
						'enum'     => array( 'accepted', 'rejected' ),
						'required' => true,
					),
					'post_id'       => array(
						'type'    => 'integer',
						'default' => 0,
					),
					'task_id'       => array(
						'type'    => 'integer',
						'default' => 0,
					),
					'detail'        => array(
						'type'      => 'string',
						'maxLength' => 200,
						'default'   => '',
					),
					'part'          => array(
						'type' => 'string',
						'enum' => self::PARTS,
					),
					'chars'         => array(
						'type'    => 'integer',
						'minimum' => 0,
						'maximum' => 1000000,
						'default' => 0,
					),
					'attachment_id' => array(
						'type'    => 'integer',
						'minimum' => 0,
						'default' => 0,
					),
				),
			)
		);
	}

	/**
	 * `GET /ai/models?provider=` → `[{id, name, supports_images, input_per_mtok, output_per_mtok}]`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function models( $request ) {
		$id       = (string) $request->get_param( 'provider' );
		$provider = $this->providers->ai( $id );
		if ( null === $provider ) {
			return rest_ensure_response( array() );
		}
		try {
			if ( $provider instanceof AnthropicProvider || $provider instanceof OpenAiProvider ) {
				$models = $provider->is_available() ? $provider->fetch_models() : ( $provider instanceof AnthropicProvider ? AnthropicProvider::built_in() : array() );
			} else {
				$models = $provider->models();
			}
		} catch ( ProviderException $error ) {
			return $this->error( 'eorb_external_error', $error->getMessage(), 502, array( 'provider_code' => $error->provider_code ) );
		}
		$prices = new PriceTable();

		return rest_ensure_response(
			array_map(
				static function ( array $model ) use ( $prices, $id ): array {
					$price = $prices->price( $id, $model['id'] );
					return $model + array(
						'input_per_mtok'  => null !== $price ? $price[0] : null,
						'output_per_mtok' => null !== $price ? $price[1] : null,
					);
				},
				$models
			)
		);
	}

	/**
	 * `POST /ai/test` → `{connected: true, model, latency_ms}`, else the provider's error.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function test( $request ) {
		$provider = is_string( $request->get_param( 'provider' ) ) ? $request->get_param( 'provider' ) : $this->runner->settings()->provider();
		$model    = is_string( $request->get_param( 'model' ) ) ? $request->get_param( 'model' ) : '';

		return $this->run_ai(
			function () use ( $provider, $model ): array {
				try {
					$result = $this->runner->run(
						'test',
						'Answer with ok true.',
						'Reply with {"ok": true}.',
						Schemas::get( 'eorb_ping' ),
						'eorb_ping',
						array(
							'provider'      => $provider,
							'model'         => $model,
							'model_feature' => 'seo',
							'max_tokens'    => 64,
						)
					);
				} catch ( RestError $error ) {
					if ( 'eorb_ai_failed' === $error->error_code() ) {
						throw new RestError( 'eorb_external_error', $error->getMessage(), 502 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a JSON message.
					}
					throw $error;
				}

				return array(
					'connected'  => true,
					'model'      => $result->model,
					'latency_ms' => $result->duration_ms,
				);
			}
		);
	}

	/**
	 * `POST /ai/seo`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function seo( $request ) {
		return $this->run_ai(
			function () use ( $request ): array {
				[ $post_id, $task_id, $title, $html ] = $this->inputs( $request );
				$keyword                              = $request->get_param( 'focus_keyword' );
				if ( ! is_string( $keyword ) || '' === $keyword ) {
					$keyword = $this->content_keyword( $task_id );
				}

				return $this->seo->run( $post_id, $title, $html, $keyword, ( $task_id > 0 ? $task_id : null ) );
			}
		);
	}

	/**
	 * `POST /ai/meta-description` → `{options: [{text, length}]}`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function meta_description( $request ) {
		return $this->run_ai(
			function () use ( $request ): array {
				[ $post_id, $task_id, $title, $html ] = $this->inputs( $request );

				return $this->meta->run( $post_id, $title, (string) $request->get_param( 'excerpt' ), $html, ( $task_id > 0 ? $task_id : null ) );
			}
		);
	}

	/**
	 * `POST /ai/brand-check` → `{issues: [{quote, rule, suggestion, source, severity}], checked_at}`.
	 * Only the selection is sent when there is one (TC-AI-004g).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function brand_check( $request ) {
		return $this->run_ai(
			function () use ( $request ): array {
				[ $post_id, $task_id, , $html ] = $this->inputs( $request );
				$selection                      = $request->get_param( 'selection' );
				$whole                          = ! is_string( $selection ) || '' === trim( $selection );
				$result                         = $this->brand->run( $whole ? $html : $selection, (string) $request->get_param( 'mode' ), ( $post_id > 0 ? $post_id : null ), ( $task_id > 0 ? $task_id : null ) );

				if ( $whole && $task_id > 0 && null !== $this->contents ) {
					$content = $this->contents->find_by_task( $task_id );
					$this->brand->store( $task_id, $result, 'manual', null !== $content ? $content->version : 0, null !== $content ? $content->content_hash : '', get_current_user_id() );
				}

				return $result;
			}
		);
	}

	/**
	 * `POST /ai/brief` → `{sections: {key: text}}` (only the empty sections).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function brief( $request ) {
		$task = $this->tasks->get( (int) $request->get_param( 'task_id' ) );
		if ( null === $task ) {
			return $this->not_found();
		}
		$filled = array_values( array_filter( (array) $request->get_param( 'sections_filled' ), 'is_string' ) );

		return $this->run_ai(
			function () use ( $task, $filled ): array {
				[ $sections, $context ] = $this->brief_context( $task );

				return $this->brief->run( $task, $sections, $filled, $context );
			}
		);
	}

	/**
	 * `POST /ai/featured-image`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function featured_image( $request ) {
		$task = $this->tasks->get( (int) $request->get_param( 'task_id' ) );
		if ( null === $task ) {
			return $this->not_found();
		}

		return $this->run_ai(
			function () use ( $task ): array {
				$content = null !== $this->contents ? $this->contents->find_by_task( $task->id ) : null;

				return $this->featured->run( $task, null !== $content ? DocText::of( $content->doc ) : '' );
			}
		);
	}

	/**
	 * `POST /ai/geo-tips` → `{summary, question_headings[], faq: [{q, a}]}` (EO-AI-012, M4-T38).
	 * The draft sent is the unsaved `content` when given, else the task's saved text.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response|\WP_Error
	 */
	public function geo_tips( $request ) {
		if ( null === $this->geo || null === $this->tasks->get( (int) $request->get_param( 'task_id' ) ) ) {
			return $this->not_found();
		}

		return $this->run_ai(
			function () use ( $request ): array {
				[ $post_id, $task_id, $title, $html ] = $this->inputs( $request );
				$failed                               = array_values( array_filter( (array) $request->get_param( 'failed_checks' ), 'is_string' ) );

				return null === $this->geo ? array() : $this->geo->run( $title, $html, $failed, $task_id, $post_id > 0 ? $post_id : null );
			}
		);
	}

	/**
	 * `POST /ai/decisions` → `204`; activity `ai.decision` and the action `eorb_ai_decision`
	 * (an accepted one on a task becomes a provenance record, EO-AI-015).
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return WP_REST_Response
	 */
	public function decision( $request ) {
		$feature  = (string) $request->get_param( 'feature' );
		$decision = (string) $request->get_param( 'decision' );
		$task_id  = (int) $request->get_param( 'task_id' );
		$post_id  = (int) $request->get_param( 'post_id' );
		if ( 0 === $task_id && $post_id > 0 ) {
			$task    = $this->tasks->find_by_post( $post_id );
			$task_id = null !== $task ? $task->id : 0;
		}
		$user_id = get_current_user_id();
		$action  = 'ai.decision';
		if ( 'accepted' === $decision && 'brief' === $feature ) {
			$action = 'brief.ai_accepted'; // "accepted AI suggestion" in the brief (EO-AI-003).
		} elseif ( 'accepted' === $decision && 'meta_description' === $feature ) {
			$action = 'ai.meta_accepted'; // "accepted AI meta description" (EO-AI-006).
		}
		$this->activity?->log(
			$action,
			$task_id > 0 ? 'task' : 'post',
			$task_id > 0 ? $task_id : $post_id,
			array(
				'actor_id' => $user_id,
				'meta'     => array(
					'feature'  => $feature,
					'decision' => $decision,
					'detail'   => sanitize_text_field( (string) $request->get_param( 'detail' ) ),
				),
			)
		);

		$provider = $this->runner->settings()->provider();
		/**
		 * Fires when a person accepts or rejects an AI suggestion (EO-AI-009). An accepted one on a
		 * task becomes a provenance record (EO-AI-015).
		 *
		 * @param string $feature  Feature.
		 * @param string $decision `accepted` or `rejected`.
		 * @param int    $user_id  Who decided.
		 * @param array  $context  `{task_id, post_id, part, chars, provider, model, attachment_id}`.
		 */
		do_action(
			'eorb_ai_decision',
			$feature,
			$decision,
			$user_id,
			array(
				'task_id'       => $task_id,
				'post_id'       => $post_id,
				'part'          => is_string( $request->get_param( 'part' ) ) ? $request->get_param( 'part' ) : self::default_part( $feature ),
				'chars'         => (int) $request->get_param( 'chars' ),
				'provider'      => $provider,
				'model'         => $this->runner->settings()->model( 'featured_image' === $feature ? 'seo' : $feature, $provider ),
				'attachment_id' => (int) $request->get_param( 'attachment_id' ),
			)
		);

		$response = new WP_REST_Response( null );
		$response->set_status( 204 );

		return $response;
	}

	/**
	 * The part a feature changes when none is sent.
	 *
	 * @param string $feature Feature.
	 */
	private static function default_part( string $feature ): string {
		return match ( $feature ) {
			'meta_description' => 'seo_description',
			'brief'            => 'brief',
			'alt_text'         => 'alt_text',
			'featured_image'   => 'featured_image',
			default            => 'body',
		};
	}

	/**
	 * Permission for `POST /ai/brief`: `eorb_use_ai` and `eorb_edit_brief` on the task.
	 *
	 * @param int $task_id Task.
	 * @return true|\WP_Error
	 */
	private function can_brief( int $task_id ) {
		$allowed = $this->authorize( 'eorb_use_ai' );
		if ( true !== $allowed ) {
			return $allowed;
		}
		if ( ! current_user_can( 'eorb_view_task', $task_id ) ) {
			return $this->not_found();
		}

		return current_user_can( 'eorb_edit_brief', $task_id ) ? true : $this->forbidden(); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- the Briefs module's meta capability.
	}

	/**
	 * `[post_id, task_id, title, html]` from a request; the task's post and title fill gaps.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @return array{0: int, 1: int, 2: string, 3: string}
	 */
	private function inputs( $request ): array {
		$post_id = (int) $request->get_param( 'post_id' );
		$task_id = (int) $request->get_param( 'task_id' );
		$title   = (string) $request->get_param( 'title' );
		$html    = (string) $request->get_param( 'content' );
		$task    = $task_id > 0 ? $this->tasks->get( $task_id ) : ( $post_id > 0 ? $this->tasks->find_by_post( $post_id ) : null );
		if ( $task instanceof Task ) {
			$task_id = $task->id;
			$post_id = $post_id > 0 ? $post_id : (int) $task->post_id;
			$title   = '' !== $title ? $title : $task->title;
			if ( '' === trim( $html ) && null !== $this->contents ) {
				$content = $this->contents->find_by_task( $task->id );
				$html    = null !== $content ? wpautop( DocText::of( $content->doc ) ) : '';
			}
		}

		return array( $post_id, $task_id, $title, $html );
	}

	/**
	 * The focus keyword saved in the editor's SEO fields ('' when none).
	 *
	 * @param int $task_id Task.
	 */
	private function content_keyword( int $task_id ): string {
		if ( $task_id <= 0 || null === $this->contents ) {
			return '';
		}
		$content = $this->contents->find_by_task( $task_id );

		return null !== $content && is_string( $content->seo['focus_keyword'] ?? null ) ? $content->seo['focus_keyword'] : '';
	}

	/**
	 * The template's text sections and the task's context, for a brief draft.
	 *
	 * @param Task $task Task.
	 * @return array{0: list<array{key: string, label: string, help: string}>, 1: array<string, string>}
	 */
	private function brief_context( Task $task ): array {
		$sections = array();
		$notes    = '';
		$c        = \EditorialOrbit\Plugin::instance()->container();
		if ( $c->has( \EditorialOrbit\Modules\Briefs\BriefTemplates::class ) ) {
			$templates = $c->get( \EditorialOrbit\Modules\Briefs\BriefTemplates::class );
			$text_keys = $templates->text_keys();
			foreach ( $templates->enabled_sections( $templates->for_post_type( $task->post_type ) ) as $section ) {
				if ( in_array( $section['key'], $text_keys, true ) || ! empty( $section['custom'] ) ) {
					$sections[] = array(
						'key'   => (string) $section['key'],
						'label' => (string) $section['label'],
						'help'  => $section['help'],
					);
				}
			}
		}
		if ( $c->has( \EditorialOrbit\Modules\Briefs\BriefService::class ) ) {
			$brief = $c->get( \EditorialOrbit\Modules\Briefs\BriefService::class )->find_for_task( $task->id );
			$notes = null !== $brief && is_string( $brief->sections['notes'] ?? null ) ? $brief->sections['notes'] : '';
		}
		$campaign = '';
		if ( null !== $task->campaign_id && $c->has( \EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository::class ) ) {
			$found    = $c->get( \EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository::class )->get( $task->campaign_id );
			$campaign = null !== $found ? $found->title : '';
		}
		$labels = wp_get_post_terms( (int) $task->post_id, 'category', array( 'fields' => 'names' ) );

		return array(
			$sections,
			array(
				'campaign' => $campaign,
				'labels'   => is_array( $labels ) ? implode( ', ', $labels ) : '',
				'notes'    => Prompt::text( $notes ),
			),
		);
	}
}

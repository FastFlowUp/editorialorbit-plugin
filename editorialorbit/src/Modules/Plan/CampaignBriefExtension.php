<?php
/**
 * Campaign briefs (EO-BRF-008, M1-T107): Pro's addition to the free Briefs module.
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Modules\Briefs\BriefsServiceProvider;
use EditorialOrbit\Modules\Briefs\BriefTemplates;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\CampaignBrief\CampaignBriefRepository;
use EditorialOrbit\Modules\Plan\CampaignBrief\CampaignBriefService;
use EditorialOrbit\Modules\Plan\CampaignBrief\DocxConverter;
use EditorialOrbit\Modules\Plan\Campaigns\Campaign;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;
use EditorialOrbit\Modules\Plan\Rest\CampaignBriefController;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Registered and booted by CampaignsServiceProvider; it works only while the free Briefs module
 * is on too (overview.md: `briefs` and `plan_pro`). Boot only hooks:
 * - `GET|PUT /campaigns/{id}/brief` (CampaignBriefController);
 * - `campaign_brief {campaign_id, ref, title, url}` on `GET /tasks/{id}`, the nearest campaign
 *   brief, so the task's Brief panel links to it (EO-BRF-008 AC3);
 * - `eorb_template_payload`: "Save as template" keeps each campaign's brief in `node.brief`
 *   when "Brief" is included (R204); TemplateApplier adds it to the new campaigns.
 */
final class CampaignBriefExtension implements ServiceProvider {

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Register the services. The brief service needs the Briefs module's templates, so it is
	 * built only when they are there.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		$container->singleton( CampaignBriefRepository::class, static fn(): CampaignBriefRepository => new CampaignBriefRepository() );
		$container->singleton( DocxConverter::class, static fn(): DocxConverter => new DocxConverter() );
		$container->singleton(
			CampaignBriefService::class,
			static fn( Container $c ): CampaignBriefService => new CampaignBriefService(
				$c->get( CampaignBriefRepository::class ),
				$c->get( BriefTemplates::class ),
				$c->get( CampaignRepository::class ),
				$c->get( ActivityLogger::class ),
				$c->get( DocxConverter::class )
			)
		);
		$container->singleton(
			CampaignBriefController::class,
			static fn( Container $c ): CampaignBriefController => new CampaignBriefController(
				$c->get( CampaignRepository::class ),
				$c->get( CampaignBriefService::class )
			)
		);
	}

	/**
	 * Hook the routes, the task shape and templates.
	 */
	public function boot(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'eorb_task_rest_response', array( $this, 'task_rest_response' ), 20, 3 );
		add_filter( 'eorb_template_payload', array( $this, 'template_payload' ), 10, 3 );
	}

	/**
	 * Nothing to install: `eorb_briefs` comes with the free plugin's schema.
	 */
	public function activate(): void {}

	/**
	 * Briefs stay when Pro is off.
	 */
	public function deactivate(): void {}

	/**
	 * The campaign brief service, or null while the Briefs module is off.
	 *
	 * @param Container $container The container.
	 */
	public static function service( Container $container ): ?CampaignBriefService {
		return $container->has( BriefTemplates::class ) ? $container->get( CampaignBriefService::class ) : null;
	}

	/**
	 * Register `GET|PUT /campaigns/{id}/brief` while Briefs is on.
	 */
	public function register_routes(): void {
		if ( null !== self::service( $this->container() ) ) {
			$this->container()->get( CampaignBriefController::class )->register_routes();
		}
	}

	/**
	 * `eorb_task_rest_response`: `campaign_brief` on `GET /tasks/{id}` (one task, so one small
	 * lookup), for people who can read the task's brief.
	 *
	 * @param mixed $data    Task shape.
	 * @param mixed $task    Task.
	 * @param mixed $request Request.
	 * @return mixed
	 */
	public function task_rest_response( $data, $task = null, $request = null ) {
		if ( ! is_array( $data ) || ! $task instanceof Task || ! $request instanceof WP_REST_Request ) {
			return $data;
		}
		if ( 'GET' !== $request->get_method() || 1 !== preg_match( '#^/editorialorbit/v1/tasks/\d+$#', $request->get_route() ) ) {
			return $data;
		}

		$service = self::service( $this->container() );
		if ( null === $service || ! current_user_can( BriefsServiceProvider::VIEW_BRIEF, $task->id ) ) {
			return $data;
		}

		$data['campaign_brief'] = $service->nearest_for_task( $task );

		return $data;
	}

	/**
	 * `eorb_template_payload`: put each campaign's brief in its node when "Brief" is included.
	 * Nodes follow TemplateBuilder: sub-campaigns in `all_live()` order.
	 *
	 * @param mixed $payload Payload.
	 * @param mixed $type    `campaign` or `task`.
	 * @param mixed $source  The Campaign or Task saved.
	 * @return mixed
	 */
	public function template_payload( $payload, $type = '', $source = null ) {
		if ( 'campaign' !== $type || ! $source instanceof Campaign || ! is_array( $payload ) || ! is_array( $payload['campaign'] ?? null ) ) {
			return $payload;
		}
		$include = is_array( $payload['include'] ?? null ) ? $payload['include'] : array();
		if ( array_key_exists( 'brief', $include ) && true !== $include['brief'] ) {
			return $payload;
		}

		$service = self::service( $this->container() );
		if ( null === $service ) {
			return $payload;
		}

		$children = array();
		foreach ( $this->container()->get( CampaignRepository::class )->all_live() as $other ) {
			if ( null !== $other->parent_id ) {
				$children[ $other->parent_id ][] = $other;
			}
		}

		$payload['campaign'] = self::with_briefs( $payload['campaign'], $source, $children, $service );

		return $payload;
	}

	/**
	 * A node and its sub-campaign nodes with their briefs.
	 *
	 * @param array<string, mixed>       $node     Node.
	 * @param Campaign                   $campaign Its campaign.
	 * @param array<int, list<Campaign>> $children Live campaigns by parent ID.
	 * @param CampaignBriefService       $service  Briefs.
	 * @return array<string, mixed>
	 */
	private static function with_briefs( array $node, Campaign $campaign, array $children, CampaignBriefService $service ): array {
		$brief         = $service->find( $campaign->id );
		$node['brief'] = null === $brief ? null : CampaignBriefService::template_payload( $brief );

		$nodes = is_array( $node['children'] ?? null ) ? $node['children'] : array();
		foreach ( array_values( $children[ $campaign->id ] ?? array() ) as $index => $child ) {
			if ( isset( $nodes[ $index ] ) && is_array( $nodes[ $index ] ) ) {
				$nodes[ $index ] = self::with_briefs( $nodes[ $index ], $child, $children, $service );
			}
		}
		$node['children'] = $nodes;

		return $node;
	}

	/**
	 * The container.
	 */
	private function container(): Container {
		if ( null === $this->container ) {
			$this->container = \EditorialOrbit\Plugin::instance()->container();
		}

		return $this->container;
	}
}

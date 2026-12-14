<?php
/**
 * The governance pack (R54c) and Brand rules (R45b): checks that work without the AI module.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Governance;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\ServiceProvider;

defined( 'ABSPATH' ) || exit;

/**
 * A child of WorkflowsServiceProvider: blocked terms (EO-SET-015), check results (EO-AI-014),
 * AI provenance (EO-AI-015), disclosures and the AI-use note (EO-SET-018, EO-AI-016) and the
 * approval record (EO-WF-038) all hang off the workflow (submit, approve, sync), so they load
 * with it and keep working when the AI module is off (R470).
 *
 * Each area is its own provider; one that isn't in the plugin yet is skipped.
 */
final class GovernanceServiceProvider implements ServiceProvider {

	/**
	 * The areas, in boot order.
	 *
	 * @var list<class-string<ServiceProvider>>
	 */
	public const AREAS = array(
		'EditorialOrbit\\Modules\\Governance\\BrandRules\\BrandRulesServiceProvider',
		'EditorialOrbit\\Modules\\Governance\\Checks\\ChecksServiceProvider',
		'EditorialOrbit\\Modules\\Governance\\Provenance\\ProvenanceServiceProvider',
		'EditorialOrbit\\Modules\\Governance\\Disclosures\\DisclosuresServiceProvider',
		'EditorialOrbit\\Modules\\Governance\\ApprovalRecord\\ApprovalRecordServiceProvider',
	);

	/**
	 * The areas built once.
	 *
	 * @var list<ServiceProvider>|null
	 */
	private ?array $children = null;

	/**
	 * Register every area.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		foreach ( $this->children() as $child ) {
			$child->register( $container );
		}
	}

	/**
	 * Boot every area.
	 */
	public function boot(): void {
		foreach ( $this->children() as $child ) {
			$child->boot();
		}
	}

	/**
	 * Activate every area.
	 */
	public function activate(): void {
		foreach ( $this->children() as $child ) {
			$child->activate();
		}
	}

	/**
	 * Deactivate every area.
	 */
	public function deactivate(): void {
		foreach ( $this->children() as $child ) {
			$child->deactivate();
		}
	}

	/**
	 * The areas whose class exists.
	 *
	 * @return list<ServiceProvider>
	 */
	private function children(): array {
		if ( null === $this->children ) {
			$this->children = array();
			foreach ( self::AREAS as $class ) {
				if ( class_exists( $class ) ) {
					$child = new $class();
					if ( $child instanceof ServiceProvider ) {
						$this->children[] = $child;
					}
				}
			}
		}

		return $this->children;
	}
}

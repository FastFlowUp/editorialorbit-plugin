<?php
/**
 * Site-wide security switches that run on every request (EO-CORE-011).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Security;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Media\MediaServiceProvider;
use EditorialOrbit\Core\ServiceProvider;
use EditorialOrbit\Providers\ProviderRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the `EORB_DISABLE_EXTERNAL_REQUESTS` request filter. Its child, MediaServiceProvider,
 * holds the one user-initiated outgoing request, "Add an image from a link" (security.md §5b),
 * and image versions (M1-T134, M1-T135).
 */
final class SecurityServiceProvider implements ServiceProvider {

	/**
	 * The container, kept for boot().
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Child providers, registered and booted with this one.
	 *
	 * @var array<int, ServiceProvider>
	 */
	private array $children = array();

	/**
	 * The child providers, built once: core media (M1-T134, M1-T135).
	 *
	 * @return array<int, ServiceProvider>
	 */
	private function children(): array {
		if ( array() === $this->children ) {
			$this->children = array( new MediaServiceProvider() );
		}

		return $this->children;
	}

	/**
	 * Put the switch into the container.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;

		$container->singleton( ExternalRequests::class, static fn(): ExternalRequests => new ExternalRequests() );
		$container->singleton( Crypto::class, static fn(): Crypto => new Crypto() );
		$container->singleton( Secrets::class, static fn( Container $c ): Secrets => new Secrets( $c->get( Crypto::class ) ) );
		$container->singleton( ProviderRegistry::class, static fn(): ProviderRegistry => new ProviderRegistry() );

		foreach ( $this->children() as $child ) {
			$child->register( $container );
		}
	}

	/**
	 * Hook the request filter.
	 */
	public function boot(): void {
		if ( null === $this->container ) {
			return;
		}

		$this->container->get( ExternalRequests::class )->register();

		foreach ( $this->children() as $child ) {
			$child->boot();
		}
	}

	/**
	 * Nothing to install.
	 */
	public function activate(): void {
	}

	/**
	 * Nothing to undo.
	 */
	public function deactivate(): void {
	}
}

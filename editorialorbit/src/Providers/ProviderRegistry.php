<?php
/**
 * Storage, CDN and AI providers by ID (providers.md §1, ADR-002).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Providers;

use EditorialOrbit\Providers\Contracts\AiProvider;
use EditorialOrbit\Providers\Contracts\CdnRewrite;
use EditorialOrbit\Providers\Contracts\StorageProvider;

defined( 'ABSPATH' ) || exit;

/**
 * Factories come from the `eorb_storage_providers`, `eorb_cdn_rewriters` and `eorb_ai_providers`
 * filters (hooks.md §1.6, §1.7). A factory is a class name (built with no arguments) or a
 * callable that returns the provider; modules register callables so the provider gets its
 * services. Each provider is built once per request.
 */
final class ProviderRegistry {

	/**
	 * Built providers by kind and ID.
	 *
	 * @var array<string, array<string, object|null>>
	 */
	private array $built = array();

	/**
	 * Storage provider IDs.
	 *
	 * @return list<string>
	 */
	public function storage_ids(): array {
		return array_keys( $this->factories( 'storage' ) );
	}

	/**
	 * A storage provider, or null.
	 *
	 * @param string $id Provider ID (`s3`, `cloud`).
	 */
	public function storage( string $id ): ?StorageProvider {
		$provider = $this->build( 'storage', $id );

		return $provider instanceof StorageProvider ? $provider : null;
	}

	/**
	 * The first configured storage provider, or null. The importer falls back to the Media
	 * Library when there is none (EO-IMP-007).
	 */
	public function active_storage(): ?StorageProvider {
		foreach ( $this->storage_ids() as $id ) {
			$provider = $this->storage( $id );
			if ( null !== $provider && $provider->is_configured() ) {
				return $provider;
			}
		}

		return null;
	}

	/**
	 * A CDN rewriter, or null.
	 *
	 * @param string $id Rewriter ID.
	 */
	public function cdn( string $id ): ?CdnRewrite {
		$rewriter = $this->build( 'cdn', $id );

		return $rewriter instanceof CdnRewrite ? $rewriter : null;
	}

	/**
	 * AI provider IDs.
	 *
	 * @return list<string>
	 */
	public function ai_ids(): array {
		return array_keys( $this->factories( 'ai' ) );
	}

	/**
	 * An AI provider, or null.
	 *
	 * @param string $id Provider ID.
	 */
	public function ai( string $id ): ?AiProvider {
		$provider = $this->build( 'ai', $id );

		return $provider instanceof AiProvider ? $provider : null;
	}

	/**
	 * Forget built providers (settings changed, tests).
	 */
	public function flush(): void {
		$this->built = array();
	}

	/**
	 * Factories of one kind.
	 *
	 * @param string $kind `storage`, `cdn` or `ai`.
	 * @return array<string, mixed>
	 */
	private function factories( string $kind ): array {
		$hooks = array(
			'storage' => 'eorb_storage_providers',
			'cdn'     => 'eorb_cdn_rewriters',
			'ai'      => 'eorb_ai_providers',
		);

		/**
		 * Providers of one kind: ID => class name or factory callable.
		 *
		 * @param array<string, mixed> $providers Providers.
		 */
		$factories = apply_filters( $hooks[ $kind ], array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- one of the three eorb_ hooks above.

		return is_array( $factories ) ? array_filter( $factories, static fn( $factory, $id ): bool => is_string( $id ) && '' !== $id, ARRAY_FILTER_USE_BOTH ) : array(); // @phpstan-ignore ternary.elseUnreachable
	}

	/**
	 * Build (once) a provider.
	 *
	 * @param string $kind Kind.
	 * @param string $id   ID.
	 */
	private function build( string $kind, string $id ): ?object {
		if ( array_key_exists( $id, $this->built[ $kind ] ?? array() ) ) {
			return $this->built[ $kind ][ $id ];
		}

		$factory  = $this->factories( $kind )[ $id ] ?? null;
		$provider = null;
		if ( is_callable( $factory ) ) {
			$provider = $factory();
		} elseif ( is_string( $factory ) && class_exists( $factory ) ) {
			$provider = new $factory();
		}

		$this->built[ $kind ][ $id ] = is_object( $provider ) ? $provider : null;

		return $this->built[ $kind ][ $id ];
	}
}

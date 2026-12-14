<?php
/**
 * WordPress core AI on WordPress 7.0+ (R22, providers.md §3.4).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Ai\Providers;

use Closure;
use EditorialOrbit\Modules\Ai\Schemas;
use EditorialOrbit\Providers\Contracts\AiProvider;
use EditorialOrbit\Providers\Contracts\AiRequest;
use EditorialOrbit\Providers\Contracts\AiResult;
use EditorialOrbit\Providers\Contracts\AiUsage;
use EditorialOrbit\Providers\Contracts\ProviderException;
use Throwable;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- provider errors become REST errors sent as JSON.

/**
 * Available only on WordPress 7.0 or later **and** when the core AI client's entry point exists
 * (`wp_ai_client_prompt()`); below that it is listed disabled with "Requires WordPress 7.0+".
 * The entry point is detected at run time because its exact shape isn't final (providers open
 * question 1): the prompt builder is used through the methods it has, and when it can't take a
 * JSON schema the schema goes into the prompt and the answer is checked here. Cost is not
 * reported (`cost_usd = null`); tokens are recorded when core reports them.
 */
final class WpCoreAiProvider implements AiProvider {

	public const ID       = 'wp_core';
	public const FUNCTION = 'wp_ai_client_prompt';

	/**
	 * Usage of the last call.
	 *
	 * @var AiUsage
	 */
	private AiUsage $last_usage;

	/**
	 * Build it.
	 *
	 * @param Closure|null $version `fn(): string` the WordPress version (tests).
	 * @phpstan-param (Closure(): string)|null $version
	 */
	public function __construct( private ?Closure $version = null ) {
		$this->last_usage = new AiUsage( 0, 0, null );
	}

	/**
	 * `wp_core`.
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * WordPress 7.0+ with the core entry point.
	 */
	public function is_available(): bool {
		return self::supported( null !== $this->version ? ( $this->version )() : (string) get_bloginfo( 'version' ) );
	}

	/**
	 * Whether a WordPress version and this request's functions support core AI.
	 *
	 * @param string $version WordPress version.
	 */
	public static function supported( string $version ): bool {
		return version_compare( $version, '7.0-alpha', '>=' ) && function_exists( self::FUNCTION );
	}

	/**
	 * Core chooses the model.
	 *
	 * @return list<array{id: string, name: string, supports_images: bool}>
	 */
	public function models(): array {
		return array(
			array(
				'id'              => 'default',
				'name'            => __( 'The model set up for this site', 'editorialorbit' ),
				'supports_images' => false,
			),
		);
	}

	/**
	 * Usage of the last call.
	 */
	public function usage(): AiUsage {
		return $this->last_usage;
	}

	/**
	 * One request through core.
	 *
	 * @param AiRequest $request Request.
	 * @throws ProviderException `bad_request` when core isn't there, `invalid_json`, `overloaded`.
	 */
	public function complete( AiRequest $request ): AiResult {
		if ( ! $this->is_available() ) {
			throw new ProviderException( __( 'WordPress core AI needs WordPress 7.0 or later.', 'editorialorbit' ), 'bad_request' );
		}
		$this->last_usage = new AiUsage( 0, 0, null );
		$started          = microtime( true );
		if ( $request->has_images() ) {
			throw new ProviderException( __( 'Your selected model can\'t read images.', 'editorialorbit' ), 'unsupported_images' );
		}

		$prompt = $request->user;
		try {
			$entry   = self::FUNCTION;
			$builder = $entry( $prompt ); // @phpstan-ignore-line -- a WordPress 7.0 function, detected at run time.
			if ( ! is_object( $builder ) ) {
				throw new ProviderException( __( 'WordPress core AI didn\'t answer.', 'editorialorbit' ), 'overloaded', null, true );
			}
			if ( method_exists( $builder, 'using_system_instruction' ) ) {
				$builder = $builder->using_system_instruction( $request->system );
			} else {
				$prompt = $request->system . "\n\n" . $prompt;
			}
			if ( method_exists( $builder, 'as_json_response' ) ) {
				$builder = $builder->as_json_response( Schemas::wire( $request->schema ) ); // @phpstan-ignore-line -- detected with method_exists().
			} elseif ( method_exists( $builder, 'with_text' ) ) {
				$builder = $builder->with_text( "\n\nReturn only JSON that matches this schema:\n" . wp_json_encode( Schemas::wire( $request->schema ) ) ); // @phpstan-ignore-line -- detected with method_exists().
			}
			$text = method_exists( $builder, 'generate_text' ) ? $builder->generate_text() : null; // @phpstan-ignore-line -- detected with method_exists().
		} catch ( ProviderException $error ) {
			throw $error;
		} catch ( Throwable $error ) {
			throw new ProviderException( HttpProvider::redact( $error->getMessage() ), 'overloaded', null, true );
		}

		if ( is_wp_error( $text ) ) {
			throw new ProviderException( HttpProvider::redact( $text->get_error_message() ), 'overloaded', null, true );
		}
		if ( ! is_string( $text ) ) {
			throw new ProviderException( __( 'WordPress core AI didn\'t answer.', 'editorialorbit' ), 'invalid_json', null, true );
		}

		return new AiResult( Schemas::decode( $request->schema, $text ), $this->last_usage, 'default', (int) round( ( microtime( true ) - $started ) * 1000 ) );
	}
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

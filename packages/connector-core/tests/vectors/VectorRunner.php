<?php
/**
 * Runs the shared vectors against one copy of connector-core (TC-HUB-SIG-04).
 *
 * @package EditorialOrbit\ConnectorCore\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Tests\Vectors;

defined( 'ABSPATH' ) || exit;

/**
 * Each repository runs this file against its own copy of the library, named by namespace:
 * `EditorialOrbit\ConnectorCore\` here, `EditorialOrbit\Connector\Vendor\EditorialOrbit\ConnectorCore\`
 * in the Connector and `EditorialOrbit\Pro\Vendor\EditorialOrbit\ConnectorCore\` in Pro.
 * `run()` returns a list of failures (empty when the copy agrees with every vector).
 */
final class VectorRunner {

	/**
	 * Namespace of the copy under test, with a trailing backslash.
	 *
	 * @var string
	 */
	private string $ns;

	/**
	 * Failures so far.
	 *
	 * @var list<string>
	 */
	private array $failures = array();

	/**
	 * Count of checks run.
	 *
	 * @var int
	 */
	public int $checks = 0;

	/**
	 * Build a runner.
	 *
	 * @param string $ns Namespace of the library copy.
	 */
	public function __construct( string $ns ) {
		$this->ns = rtrim( $ns, '\\' ) . '\\';
	}

	/**
	 * Run every vector file.
	 *
	 * @return list<string> Failures.
	 */
	public function run(): array {
		$this->failures = array();
		$this->signing( self::load( 'signing.json' ) );
		$this->pairing( self::load( 'pairing-code.json' ) );
		$this->content_hash( self::load( 'content-hash.json' ) );
		$this->preview( self::load( 'preview-link.json' ), self::load( 'signing.json' ) );
		$this->identity( self::load( 'identity.json' ) );
		$this->relay( self::load( 'relay.json' ), self::load( 'signing.json' ) );

		return $this->failures;
	}

	/**
	 * Signing vectors.
	 *
	 * @param array<string, mixed> $v Vectors.
	 */
	private function signing( array $v ): void {
		$canonical = $this->ns . 'Signing\\Canonical';
		$signer    = $this->ns . 'Signing\\Signer';
		$verifier  = $this->ns . 'Signing\\Verifier';
		$store     = $this->ns . 'Signing\\NonceStore';
		$keys      = $this->keys( $v['keys'] );

		foreach ( $v['requests'] as $index => $r ) {
			$query = (array) $r['query'];
			$this->same( "request {$index} canonical query", $r['expect']['canonical_query'], $canonical::query( $query ) );
			$this->same( "request {$index} body hash", $r['expect']['content_sha256'], $canonical::body_hash( $r['body'] ) );
			$env = $r['environment'] ?? null;
			$this->same( "request {$index} canonical", $r['expect']['canonical'], $canonical::request( $r['method'], $r['path'], $canonical::query( $query ), (string) $r['timestamp'], $r['nonce'], $canonical::body_hash( $r['body'] ), $env ) );
			$nonce  = $r['nonce'];
			$at     = $r['timestamp'];
			$signed = ( new $signer( $keys[ $r['signer'] ], static fn(): int => $at, static fn(): string => $nonce ) )->sign_request( $r['method'], $r['path'], $query, $r['body'], $env );
			$this->same( "request {$index} headers", $r['expect']['headers'], $signed );
		}

		foreach ( $v['query_forms']['forms'] as $index => $form ) {
			$this->same( "query form {$index}", $v['query_forms']['expect'], $canonical::query( $form ) );
		}

		foreach ( $v['responses'] as $index => $r ) {
			$nonce  = $r['nonce'];
			$at     = $r['timestamp'];
			$signed = ( new $signer( $keys[ $r['signer'] ], static fn(): int => $at, static fn(): string => $nonce ) )->sign_response( $r['status'], $r['path'], $r['request_nonce'], $r['body'] );
			$this->same( "response {$index} headers", $r['expect']['headers'], $signed );
			$check = ( new $verifier( static fn(): ?string => null, $store::memory(), static fn(): int => $at ) )
				->verify_response( $r['status'], $r['path'], $r['request_nonce'], $r['body'], $signed, $keys[ $r['signer'] ]->public_key );
			$this->same( "response {$index} verifies", true, ! is_a( $check, $this->ns . 'Signing\\SignatureError' ) );
		}

		foreach ( $v['verdicts'] as $case ) {
			$known = array();
			foreach ( $case['known_keys'] as $name ) {
				$known[ $keys[ $name ]->id() ] = $keys[ $name ]->public_key;
			}
			$nonces = $store::memory();
			foreach ( $case['seen_nonces'] as $seen ) {
				$nonces->remember( $seen );
			}
			$now    = $case['now'];
			$result = ( new $verifier( static fn( string $id ): ?string => $known[ $id ] ?? null, $nonces, static fn(): int => $now ) )
				->verify_request( $case['method'], $case['path'], (array) $case['query'], $case['body'], $case['headers'] );

			$failed = is_a( $result, $this->ns . 'Signing\\SignatureError' );
			$this->same( 'verdict "' . $case['name'] . '" ok', $case['expect']['ok'], ! $failed );
			if ( $failed && ! $case['expect']['ok'] ) {
				$this->same( 'verdict "' . $case['name'] . '" code', $case['expect']['code'], $result->code );
				$this->same( 'verdict "' . $case['name'] . '" status', $case['expect']['status'], $result->status );
			}
		}
	}

	/**
	 * Relay countersignature vectors (R431, R612).
	 *
	 * @param array<string, mixed> $v       Vectors.
	 * @param array<string, mixed> $signing Signing vectors (the signer keys).
	 */
	private function relay( array $v, array $signing ): void {
		$relay    = $this->ns . 'Signing\\RelayCountersignature';
		$verifier = $this->ns . 'Signing\\Verifier';
		$store    = $this->ns . 'Signing\\NonceStore';
		$keys     = $this->keys( $signing['keys'] + $v['keys'] );
		$c        = $v['countersign'];

		$this->same( 'relay canonical', $c['expect']['canonical'], $relay::canonical( $c['delivery_id'], $c['method'], $c['path'], $c['headers']['X-EO-Nonce'], (string) $c['timestamp'], $c['nonce'], $c['headers']['X-EO-Content-SHA256'] ) );
		$this->same( 'relay headers', $c['expect']['headers'], $relay::sign( $keys[ $c['signer'] ]->secret_key, $c['delivery_id'], $c['method'], $c['path'], $c['headers'], $c['timestamp'], $c['nonce'] ) );

		$master = $keys['master'];
		foreach ( $v['verdicts'] as $case ) {
			$nonces = $store::memory();
			foreach ( $case['seen_nonces'] as $seen ) {
				$nonces->remember( $seen );
			}
			$now       = $case['now'];
			$relay_key = null === $case['relay_key'] ? null : $keys[ $case['relay_key'] ]->public_key;
			$result    = ( new $verifier( static fn( string $id ): ?string => $id === $master->id() ? $master->public_key : null, $nonces, static fn(): int => $now, static fn(): ?string => $relay_key ) )
				->verify_request( $case['method'], $case['path'], array(), $case['body'], $case['headers'] );
			$failed    = is_a( $result, $this->ns . 'Signing\\SignatureError' );
			$this->same( 'relay verdict "' . $case['name'] . '" ok', $case['expect']['ok'], ! $failed );
			if ( $failed && ! $case['expect']['ok'] ) {
				$this->same( 'relay verdict "' . $case['name'] . '" code', $case['expect']['code'], $result->code );
			}
			if ( null !== $case['relay_ok'] ) {
				$alone = $relay::verify( $case['method'], $case['path'], $case['headers'], $keys['cloud']->public_key, $now );
				$this->same( 'relay countersignature "' . $case['name'] . '"', $case['relay_ok'], is_string( $alone ) );
			}
		}
	}

	/**
	 * Pairing-code vectors.
	 *
	 * @param array<string, mixed> $v Vectors.
	 */
	private function pairing( array $v ): void {
		$code   = $this->ns . 'Pairing\\PairingCode';
		$b64    = $this->ns . 'Crypto\\Base64Url';
		$parsed = $code::parse( $v['valid']['code'] );
		$this->same( 'valid code parses', true, is_array( $parsed ) );
		if ( is_array( $parsed ) ) {
			$parsed['master_pk'] = $b64::encode( $parsed['master_pk'] );
			ksort( $parsed );
			$expect = $v['valid']['payload'];
			ksort( $expect );
			$this->same( 'valid code payload', $expect, $parsed );
			$this->same( 'valid code not expired', false, $code::is_expired( $parsed, $v['valid']['now'] ) );
		}

		foreach ( $v['refused'] as $case ) {
			$parsed = $code::parse( $case['code'] );
			if ( 'expired' === $case['expect'] ) {
				$this->same( 'code "' . $case['name'] . '"', true, is_array( $parsed ) && $code::is_expired( $parsed, $case['now'] ) );
				continue;
			}
			$this->same( 'code "' . $case['name'] . '"', $case['expect'], $parsed );
		}
	}

	/**
	 * Content-hash vectors.
	 *
	 * @param array<string, mixed> $v Vectors.
	 */
	private function content_hash( array $v ): void {
		$hash = $this->ns . 'ContentHash';
		foreach ( $v['cases'] as $index => $case ) {
			$payload = $case['payload'];
			unset( $payload['content_hash'] );
			$this->same( "content hash {$index} canonical", $case['canonical'], $hash::canonical_json( $payload ) );
			$this->same( "content hash {$index}", $case['sha256'], $hash::of( $case['payload'] ) );
		}
	}

	/**
	 * Preview-link vectors.
	 *
	 * @param array<string, mixed> $v       Vectors.
	 * @param array<string, mixed> $signing Signing vectors (keys).
	 */
	private function preview( array $v, array $signing ): void {
		$link   = $this->ns . 'Previews\\PreviewLink';
		$keys   = $this->keys( $signing['keys'] );
		$secret = $link::derive_secret( $keys[ $v['site_key'] ]->secret_key );
		$this->same( 'preview secret', $v['secret_hex'], bin2hex( $secret ) );
		foreach ( $v['cases'] as $index => $case ) {
			$this->same( "preview sig {$index}", $case['sig'], $link::sign( $case['post_id'], $case['exp'], $secret ) );
		}
	}

	/**
	 * Identity vectors.
	 *
	 * @param array<string, mixed> $v Vectors.
	 */
	private function identity( array $v ): void {
		$identity = $this->ns . 'Identity';
		foreach ( $v['cases'] as $case ) {
			$this->same( 'identity ' . $case['a'] . ' vs ' . $case['b'], $case['changed'], $identity::url_changed( $case['a'], $case['b'] ) );
		}
		foreach ( $v['keys'] ?? array() as $case ) {
			$this->same( 'identity key ' . $case['url'], $case['key'], $identity::normalise( $case['url'] ) );
		}
		foreach ( $v['environments'] ?? array() as $case ) {
			$this->same( 'environment ' . $case['type'] . ' ' . $case['url'], $case['environment'], $identity::environment( $case['url'], $case['type'] ) );
		}
	}

	/**
	 * Key pairs from the vector seeds.
	 *
	 * @param array<string, array{seed_hex: string}> $info Key info.
	 * @return array<string, object>
	 */
	private function keys( array $info ): array {
		$pair = $this->ns . 'Crypto\\KeyPair';
		$out  = array();
		foreach ( $info as $name => $key ) {
			$out[ $name ] = $pair::from_seed( (string) hex2bin( $key['seed_hex'] ) );
			$this->same( "key {$name} id", $key['key_id'], $out[ $name ]->id() );
		}

		return $out;
	}

	/**
	 * Compare.
	 *
	 * @param string $what   Label.
	 * @param mixed  $expect Expected.
	 * @param mixed  $actual Actual.
	 */
	private function same( string $what, mixed $expect, mixed $actual ): void {
		++$this->checks;
		if ( $expect !== $actual ) {
			$this->failures[] = $what . ': expected ' . var_export( $expect, true ) . ', got ' . var_export( $actual, true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- test failure message.
		}
	}

	/**
	 * Decode one vector file.
	 *
	 * @param string $file File name.
	 * @return array<string, mixed>
	 */
	private static function load( string $file ): array {
		$data = json_decode( (string) file_get_contents( __DIR__ . '/' . $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local test file.

		return is_array( $data ) ? $data : array();
	}
}

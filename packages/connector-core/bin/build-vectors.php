<?php
/**
 * Regenerates the shared test vectors in tests/vectors/*.json (TC-HUB-SIG-04).
 *
 * Every input is fixed (key seeds, timestamps, nonces), and Ed25519 is deterministic, so the
 * output only changes when the protocol does. The vectors are the contract: Pro (the main
 * site), the Connector and connector-core each run them with tests/vectors/VectorRunner.php
 * against their own (prefixed) copy of the library and must agree byte for byte.
 *
 *   php bin/build-vectors.php
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

use EditorialOrbit\ConnectorCore\ContentHash;
use EditorialOrbit\ConnectorCore\Crypto\Base64Url;
use EditorialOrbit\ConnectorCore\Crypto\KeyPair;
use EditorialOrbit\ConnectorCore\Identity;
use EditorialOrbit\ConnectorCore\Pairing\PairingCode;
use EditorialOrbit\ConnectorCore\Previews\PreviewLink;
use EditorialOrbit\ConnectorCore\Signing\Canonical;
use EditorialOrbit\ConnectorCore\Signing\RelayCountersignature;
use EditorialOrbit\ConnectorCore\Signing\Signer;

defined( 'ABSPATH' ) || define( 'ABSPATH', __DIR__ . '/' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress core constant, so library files load.
require dirname( __DIR__ ) . '/vendor/autoload.php';

$editorialorbit_out  = dirname( __DIR__ ) . '/tests/vectors';
$editorialorbit_json = static function ( string $file, array $data ) use ( $editorialorbit_out ): void {
	file_put_contents( $editorialorbit_out . '/' . $file, json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n" );
};

$editorialorbit_seed     = static fn( string $name ): string => hash( 'sha256', 'editorialorbit-vector-key:' . $name, true );
$editorialorbit_keys     = array(
	'master' => KeyPair::from_seed( $editorialorbit_seed( 'master' ) ),
	'site'   => KeyPair::from_seed( $editorialorbit_seed( 'site' ) ),
	'other'  => KeyPair::from_seed( $editorialorbit_seed( 'other' ) ),
);
$editorialorbit_key_info = array();
foreach ( $editorialorbit_keys as $editorialorbit_name => $editorialorbit_pair ) {
	$editorialorbit_key_info[ $editorialorbit_name ] = array(
		'seed_hex'   => bin2hex( $editorialorbit_seed( $editorialorbit_name ) ),
		'public_key' => Base64Url::encode( $editorialorbit_pair->public_key ),
		'key_id'     => $editorialorbit_pair->id(),
	);
}

$editorialorbit_now  = 1780000000;
$editorialorbit_body = '{"remote_id":"pt_01","post_type":"post","title":"Q4 pricing explainer","content_html":"<p>Tiers</p>","status":"publish","content_hash":"' . str_repeat( 'a', 64 ) . '"}';

// 1. Signing: canonical strings and signatures.
$editorialorbit_requests = array(
	array( 'PUT', '/editorialorbit/v1/connector/publications/pt_01', array(), $editorialorbit_body, 'master', 'bm9uY2Utb25lLTAwMDAwMQ' ),
	array( 'GET', '/editorialorbit/v1/connector/health', array(), '', 'master', 'bm9uY2UtdHdvLTAwMDAwMg' ),
	array(
		'GET',
		'/editorialorbit/v1/connector/structure',
		array(
			'page'    => 2,
			'include' => array( 'tags', 'authors', 'post_types' ),
			'q'       => 'a b&c/é',
		),
		'',
		'master',
		'bm9uY2UtdGhyZWUtMDAwMw',
	),
	array( 'DELETE', '/editorialorbit/v1/connector/publications/pt_01', array( 'mode' => 'trash' ), '', 'master', 'bm9uY2UtZm91ci0wMDAwNA' ),
	array( 'POST', '/editorialorbit/v1/connector/v1/webhooks', array(), '{"event_id":"0b6c3f1e-9d2a-4c55-8a51-6f2a9d1e7b10","event":"post.updated"}', 'site', 'bm9uY2UtZml2ZS0wMDAwNQ' ),
	// connector-core 1.1 (M2-T53, TC-HUB-019i): a staging main site signs X-EO-Environment as an `env:` line.
	array( 'PUT', '/editorialorbit/v1/connector/publications/pt_01', array(), $editorialorbit_body, 'master', 'bm9uY2Utc2l4LTAwMDAwNg', 'staging' ),
);

$editorialorbit_signing = array();
foreach ( $editorialorbit_requests as $editorialorbit_request ) {
	[ $editorialorbit_method, $editorialorbit_path, $editorialorbit_query, $editorialorbit_raw, $editorialorbit_who, $editorialorbit_nonce ] = $editorialorbit_request;
	$editorialorbit_env     = $editorialorbit_request[6] ?? null;
	$editorialorbit_signer  = new Signer( $editorialorbit_keys[ $editorialorbit_who ], static fn(): int => $editorialorbit_now, static fn(): string => $editorialorbit_nonce );
	$editorialorbit_headers = $editorialorbit_signer->sign_request( $editorialorbit_method, $editorialorbit_path, $editorialorbit_query, $editorialorbit_raw, $editorialorbit_env );

	$editorialorbit_signing[] = array_filter(
		array(
			'signer'      => $editorialorbit_who,
			'method'      => $editorialorbit_method,
			'path'        => $editorialorbit_path,
			'query'       => (object) $editorialorbit_query,
			'body'        => $editorialorbit_raw,
			'timestamp'   => $editorialorbit_now,
			'nonce'       => $editorialorbit_nonce,
			'expect'      => array(
				'canonical_query' => Canonical::query( $editorialorbit_query ),
				'content_sha256'  => Canonical::body_hash( $editorialorbit_raw ),
				'canonical'       => Canonical::request( $editorialorbit_method, $editorialorbit_path, Canonical::query( $editorialorbit_query ), (string) $editorialorbit_now, $editorialorbit_nonce, Canonical::body_hash( $editorialorbit_raw ), $editorialorbit_env ),
				'headers'         => $editorialorbit_headers,
			),
			'environment' => $editorialorbit_env,
		),
		static fn( $value ): bool => null !== $value
	);
}

// Equivalent query forms sign the same.
$editorialorbit_query_forms = array(
	array(
		'a' => array( 'y', 'x' ),
		'b' => '2',
	),
	array(
		'b' => '2',
		'a' => array( 'x', 'y' ),
	),
);

$editorialorbit_response_body  = '{"post_id":42,"url":"https://blog.lumen.test/q4-pricing-explainer/","status":"publish"}';
$editorialorbit_response_sign  = new Signer( $editorialorbit_keys['site'], static fn(): int => $editorialorbit_now, static fn(): string => 'cmVzcG9uc2Utbm9uY2UtMDE' );
$editorialorbit_response_heads = $editorialorbit_response_sign->sign_response( 201, '/editorialorbit/v1/connector/publications/pt_01', 'bm9uY2Utb25lLTAwMDAwMQ', $editorialorbit_response_body );

// 2. Verdicts: what a receiver must answer.
$editorialorbit_valid           = $editorialorbit_signing[0];
$editorialorbit_verdict         = static function ( string $name, array $change, array $expect ) use ( $editorialorbit_valid, $editorialorbit_now ): array {
	return array_merge(
		array(
			'name'        => $name,
			'method'      => $editorialorbit_valid['method'],
			'path'        => $editorialorbit_valid['path'],
			'query'       => $editorialorbit_valid['query'],
			'body'        => $editorialorbit_valid['body'],
			'headers'     => $editorialorbit_valid['expect']['headers'],
			'now'         => $editorialorbit_now,
			'known_keys'  => array( 'master' ),
			'seen_nonces' => array(),
		),
		$change,
		array( 'expect' => $expect )
	);
};
$editorialorbit_headers_without = static function ( string $name ) use ( $editorialorbit_valid ): array {
	$headers = $editorialorbit_valid['expect']['headers'];
	unset( $headers[ $name ] );
	return $headers;
};
$editorialorbit_other_signature = Signer::signature( $editorialorbit_valid['expect']['canonical'], $editorialorbit_keys['other']->secret_key );

$editorialorbit_structure      = $editorialorbit_signing[2];
$editorialorbit_reordered      = array(
	'q'       => 'a b&c/é',
	'include' => array( 'post_types', 'authors', 'tags' ),
	'page'    => '2',
);
$editorialorbit_altered        = array(
	'q'       => 'a b&c/é',
	'include' => array( 'tags', 'authors', 'categories' ),
	'page'    => '2',
);
$editorialorbit_structure_case = static function ( string $name, array $query, array $expect ) use ( $editorialorbit_structure, $editorialorbit_now ): array {
	return array(
		'name'        => $name,
		'method'      => 'GET',
		'path'        => $editorialorbit_structure['path'],
		'query'       => $query,
		'body'        => '',
		'headers'     => $editorialorbit_structure['expect']['headers'],
		'now'         => $editorialorbit_now,
		'known_keys'  => array( 'master' ),
		'seen_nonces' => array(),
		'expect'      => $expect,
	);
};

$editorialorbit_ok       = array( 'ok' => true );
$editorialorbit_verdicts = array(
	$editorialorbit_verdict( 'valid request', array(), $editorialorbit_ok ),
	$editorialorbit_verdict( 'clock 300 s behind still valid', array( 'now' => $editorialorbit_now + 300 ), $editorialorbit_ok ),
	$editorialorbit_verdict( 'timestamp 301 s old', array( 'now' => $editorialorbit_now + 301 ), array( 'ok' => false, 'code' => 'eorb_connector_stale', 'status' => 401 ) ),
	$editorialorbit_verdict( 'timestamp 301 s in the future', array( 'now' => $editorialorbit_now - 301 ), array( 'ok' => false, 'code' => 'eorb_connector_stale', 'status' => 401 ) ),
	$editorialorbit_verdict( 'replayed nonce', array( 'seen_nonces' => array( $editorialorbit_valid['nonce'] ) ), array( 'ok' => false, 'code' => 'eorb_connector_replay', 'status' => 401 ) ),
	$editorialorbit_verdict( 'body changed after signing', array( 'body' => str_replace( 'Tiers', 'Tiers!', $editorialorbit_valid['body'] ) ), array( 'ok' => false, 'code' => 'eorb_connector_signature', 'status' => 401 ) ),
	$editorialorbit_verdict( 'wrong key with the right key id', array( 'headers' => array( 'X-EO-Signature' => $editorialorbit_other_signature ) + $editorialorbit_valid['expect']['headers'] ), array( 'ok' => false, 'code' => 'eorb_connector_signature', 'status' => 401 ) ),
	$editorialorbit_verdict( 'unknown key id', array( 'known_keys' => array( 'other' ) ), array( 'ok' => false, 'code' => 'eorb_connector_unpaired', 'status' => 401 ) ),
	$editorialorbit_verdict( 'missing X-EO-Nonce', array( 'headers' => $editorialorbit_headers_without( 'X-EO-Nonce' ) ), array( 'ok' => false, 'code' => 'eorb_connector_signature', 'status' => 401 ) ),
	$editorialorbit_verdict( 'missing X-EO-Content-SHA256', array( 'headers' => $editorialorbit_headers_without( 'X-EO-Content-SHA256' ) ), array( 'ok' => false, 'code' => 'eorb_connector_signature', 'status' => 401 ) ),
	$editorialorbit_verdict( 'protocol 2', array( 'headers' => array( 'X-EO-Protocol' => '2' ) + $editorialorbit_valid['expect']['headers'] ), array( 'ok' => false, 'code' => 'eorb_protocol_unsupported', 'status' => 400 ) ),
	$editorialorbit_verdict( 'method changed', array( 'method' => 'DELETE' ), array( 'ok' => false, 'code' => 'eorb_connector_signature', 'status' => 401 ) ),
	$editorialorbit_verdict( 'path changed', array( 'path' => '/editorialorbit/v1/connector/publications/pt_02' ), array( 'ok' => false, 'code' => 'eorb_connector_signature', 'status' => 401 ) ),
	$editorialorbit_structure_case( 'query reordered (and parsed back as strings)', $editorialorbit_reordered, array( 'ok' => true ) ),
	$editorialorbit_structure_case( 'query value altered', $editorialorbit_altered, array( 'ok' => false, 'code' => 'eorb_connector_signature', 'status' => 401 ) ),
	$editorialorbit_verdict( 'signed environment', array( 'headers' => end( $editorialorbit_signing )['expect']['headers'] ), $editorialorbit_ok ),
	$editorialorbit_verdict( 'environment rewritten after signing', array( 'headers' => array( 'X-EO-Environment' => 'production' ) + end( $editorialorbit_signing )['expect']['headers'] ), array( 'ok' => false, 'code' => 'eorb_connector_signature', 'status' => 401 ) ),
	$editorialorbit_verdict( 'environment dropped after signing', array( 'headers' => array_diff_key( end( $editorialorbit_signing )['expect']['headers'], array( 'X-EO-Environment' => true ) ) ), array( 'ok' => false, 'code' => 'eorb_connector_signature', 'status' => 401 ) ),
	$editorialorbit_verdict( 'environment added to an unsigned request', array( 'headers' => array( 'X-EO-Environment' => 'production' ) + $editorialorbit_valid['expect']['headers'] ), array( 'ok' => false, 'code' => 'eorb_connector_signature', 'status' => 401 ) ),
);

$editorialorbit_json(
	'signing.json',
	array(
		'description' => 'Request and response signing (connector-protocol.md §4). Keys are Ed25519 from seed_hex. Each request: build the canonical query from `query`, hash `body`, build the canonical string, sign with the signer key at `timestamp` with `nonce`; every expect value must match byte for byte.',
		'keys'        => $editorialorbit_key_info,
		'requests'    => $editorialorbit_signing,
		'query_forms' => array(
			'description' => 'Each form must give the same canonical query.',
			'forms'       => $editorialorbit_query_forms,
			'expect'      => Canonical::query( $editorialorbit_query_forms[0] ),
		),
		'responses'   => array(
			array(
				'signer'        => 'site',
				'status'        => 201,
				'path'          => '/editorialorbit/v1/connector/publications/pt_01',
				'request_nonce' => 'bm9uY2Utb25lLTAwMDAwMQ',
				'body'          => $editorialorbit_response_body,
				'timestamp'     => $editorialorbit_now,
				'nonce'         => 'cmVzcG9uc2Utbm9uY2UtMDE',
				'expect'        => array(
					'canonical' => Canonical::response( 201, '/editorialorbit/v1/connector/publications/pt_01', 'bm9uY2Utb25lLTAwMDAwMQ', (string) $editorialorbit_now, 'cmVzcG9uc2Utbm9uY2UtMDE', Canonical::body_hash( $editorialorbit_response_body ) ),
					'headers'   => $editorialorbit_response_heads,
				),
			),
		),
		'verdicts'    => $editorialorbit_verdicts,
	)
);

// 3. Pairing codes.
$editorialorbit_payload                                 = array(
	'master_id'   => '6f1c0b52-7d0e-4a8e-9b1a-0000000000aa',
	'master_url'  => 'https://lumen.test',
	'master_name' => 'Lumen',
	'api'         => 'https://lumen.test/wp-json/',
	'nonce'       => 'cGFpcmluZy1ub25jZS0wMQ',
	'exp'         => $editorialorbit_now + 600,
);
$editorialorbit_code                                    = PairingCode::create( $editorialorbit_payload, $editorialorbit_keys['master'] );
[ $editorialorbit_code_body, $editorialorbit_code_sig ] = explode( '.', $editorialorbit_code );
$editorialorbit_decoded                                 = json_decode( (string) Base64Url::decode( $editorialorbit_code_body ), true );
$editorialorbit_decoded['master_url']                   = 'https://evil.test';
$editorialorbit_tampered                                = Base64Url::encode( (string) json_encode( $editorialorbit_decoded, JSON_UNESCAPED_SLASHES ) ) . '.' . $editorialorbit_code_sig;
$editorialorbit_v2                                      = PairingCode::create( array( 'v' => 2 ) + $editorialorbit_payload, $editorialorbit_keys['master'] );

$editorialorbit_json(
	'pairing-code.json',
	array(
		'description' => 'Pairing codes (connector-protocol.md §3): base64url(JSON) "." base64url(Ed25519 signature of the first part). `valid.code` must parse to `valid.payload`; each refused code must give `expect`.',
		'valid'       => array(
			'code'    => $editorialorbit_code,
			'payload' => array( 'v' => 1 ) + $editorialorbit_payload + array( 'master_pk' => $editorialorbit_key_info['master']['public_key'] ),
			'now'     => $editorialorbit_now,
		),
		'refused'     => array(
			array(
				'name'   => 'master_url changed, old signature kept',
				'code'   => $editorialorbit_tampered,
				'expect' => 'invalid',
			),
			array(
				'name'   => 'version 2',
				'code'   => $editorialorbit_v2,
				'expect' => 'version',
			),
			array(
				'name'   => 'not a code',
				'code'   => 'hello.world',
				'expect' => 'invalid',
			),
			array(
				'name'   => 'expired',
				'code'   => $editorialorbit_code,
				'now'    => $editorialorbit_now + 600,
				'expect' => 'expired',
			),
		),
	)
);

// 4. Content hash.
$editorialorbit_publication = array(
	'title'          => 'Q4 pricing explainer',
	'remote_id'      => 'pt_01',
	'post_type'      => 'post',
	'content_html'   => '<p>Tiers & “quotes”</p>',
	'status'         => 'publish',
	'terms'          => array(
		'post_tag' => array( 'tiers', 'pricing' ),
		'category' => array( 4 ),
	),
	'seo'            => array(
		'title'       => 'Pricing',
		'canonical'   => 'https://emea.lumen.com/q4-pricing/',
		'description' => null,
	),
	'featured_image' => null,
	'content_hash'   => 'ignored',
);
$editorialorbit_json(
	'content-hash.json',
	array(
		'description' => 'content_hash (connector-protocol.md §6): sha256 of the payload without content_hash, object keys sorted at every depth, lists in order, JSON without escaped slashes or Unicode, no whitespace.',
		'cases'       => array(
			array(
				'payload'   => $editorialorbit_publication,
				'canonical' => ContentHash::canonical_json( array_diff_key( $editorialorbit_publication, array( 'content_hash' => true ) ) ),
				'sha256'    => ContentHash::of( $editorialorbit_publication ),
			),
		),
	)
);

// 5. Preview links and identity.
$editorialorbit_secret = PreviewLink::derive_secret( $editorialorbit_keys['site']->secret_key );
$editorialorbit_json(
	'preview-link.json',
	array(
		'description' => 'Preview link signatures (connector-protocol.md §7): secret = HKDF-SHA256(site Ed25519 secret key, 32, info "editorialorbit/preview/v1"); sig = hex HMAC-SHA256("{post_id}.{exp}", secret).',
		'site_key'    => 'site',
		'secret_hex'  => bin2hex( $editorialorbit_secret ),
		'cases'       => array(
			array(
				'post_id' => 42,
				'exp'     => $editorialorbit_now + 3600,
				'sig'     => PreviewLink::sign( 42, $editorialorbit_now + 3600, $editorialorbit_secret ),
			),
		),
	)
);
$editorialorbit_inputs = array( 'HTTPS://Lumen.COM:443/', 'http://lumen.com:80', 'https://www.lumen.com/', 'http://WWW.lumen.com//', 'https://lumen.com:8443/', 'https://lumen.com/news/', 'https://www2.lumen.com', 'https://news.lumen.com', 'https://lumen.com/?p=1#top', 'https://news.www.lumen.com' );
$editorialorbit_hosts  = array(
	array( 'production', 'https://lumen.com' ),
	array( 'production', 'https://staging.lumen.com' ),
	array( 'production', 'https://eu.staging.lumen.com' ),
	array( 'production', 'https://lumen.wpengine.com' ),
	array( 'production', 'https://lumen.kinsta.cloud' ),
	array( 'production', 'https://dev-lumen.pantheonsite.io' ),
	array( 'production', 'https://live-lumen.pantheonsite.io' ),
	array( 'production', 'http://lumen.test' ),
	array( 'production', 'http://localhost:8888' ),
	array( 'production', 'http://127.0.0.1' ),
	array( 'production', 'https://lumen.ddev.site' ),
	array( 'staging', 'https://lumen.com' ),
	array( 'development', 'https://lumen.com' ),
	array( 'local', 'https://staging.lumen.com' ),
);
$editorialorbit_json(
	'identity.json',
	array(
		'description'  => 'Instance identity (instances.md §1.1, §2, R64d): normalise() is the identity key the full plugin (InstanceIdentity) and connector-core (Identity) both compute: no scheme, lower-case host, no leading www., no default port, path kept without trailing slashes, no query or fragment. environment() turns a production type into local on a local host and staging on a known staging host; other types are kept.',
		'cases'        => array_map(
			static fn( array $pair ): array => array(
				'a'       => $pair[0],
				'b'       => $pair[1],
				'changed' => Identity::url_changed( $pair[0], $pair[1] ),
			),
			array(
				array( 'https://blog.lumen.com/', 'http://www.blog.lumen.com' ),
				array( 'https://Blog.Lumen.com/news/', 'https://blog.lumen.com/news' ),
				array( 'https://blog.lumen.com', 'https://staging.blog.lumen.com' ),
				array( 'https://lumen.com/blog', 'https://lumen.com/' ),
				array( 'https://lumen.com', 'https://lumen.com:8443' ),
			)
		),
		'keys'         => array_map(
			static fn( string $url ): array => array(
				'url' => $url,
				'key' => Identity::normalise( $url ),
			),
			$editorialorbit_inputs
		),
		'environments' => array_map(
			static fn( array $pair ): array => array(
				'type'        => $pair[0],
				'url'         => $pair[1],
				'environment' => Identity::environment( $pair[1], $pair[0] ),
			),
			$editorialorbit_hosts
		),
	)
);

// 6. Relay countersignature (cloud.md §10.3, R431, R612): the cloud forwards the main site's
// signed request unchanged and countersigns it; a connected site accepts the older signature.
$editorialorbit_cloud       = KeyPair::from_seed( $editorialorbit_seed( 'cloud' ) );
$editorialorbit_relayed     = $editorialorbit_signing[0];
$editorialorbit_delivery    = '3f6c2b1e-8a4d-4c5e-9f70-1b2c3d4e5f60';
$editorialorbit_relay_nonce = 'cmVsYXktbm9uY2UtMDAwMDAx';
$editorialorbit_relay_at    = $editorialorbit_now + 3 * 3600;
$editorialorbit_relay       = static fn( KeyPair $key, int $at, string $id = '3f6c2b1e-8a4d-4c5e-9f70-1b2c3d4e5f60', string $nonce = 'cmVsYXktbm9uY2UtMDAwMDAx' ): array => RelayCountersignature::sign( $key->secret_key, $id, $editorialorbit_relayed['method'], $editorialorbit_relayed['path'], $editorialorbit_relayed['expect']['headers'], $at, $nonce );
$editorialorbit_relay_case  = static function ( string $name, array $headers, int $now, ?string $relay_key, array $seen, array $expect ) use ( $editorialorbit_relayed ): array {
	return array(
		'name'        => $name,
		'method'      => $editorialorbit_relayed['method'],
		'path'        => $editorialorbit_relayed['path'],
		'body'        => $editorialorbit_relayed['body'],
		'headers'     => $headers,
		'now'         => $now,
		'relay_key'   => $relay_key,
		'seen_nonces' => $seen,
		'expect'      => $expect,
	);
};
$editorialorbit_main        = $editorialorbit_relayed['expect']['headers'];
$editorialorbit_good        = $editorialorbit_main + $editorialorbit_relay( $editorialorbit_cloud, $editorialorbit_relay_at );
$editorialorbit_late_at     = $editorialorbit_now + RelayCountersignature::MAX_AGE + 1;
$editorialorbit_stale       = array(
	'ok'     => false,
	'code'   => 'eorb_connector_stale',
	'status' => 401,
);
$editorialorbit_bad         = array(
	'ok'     => false,
	'code'   => 'eorb_connector_signature',
	'status' => 401,
);

$editorialorbit_json(
	'relay.json',
	array(
		'description' => 'Relay countersignature (cloud.md §10.3). The cloud key signs "EO1RELAY\n{delivery id}\n{METHOD}\n{path}\n{original X-EO-Nonce}\n{relay timestamp}\n{relay nonce}\n{X-EO-Content-SHA256}". `countersign` must give `expect` byte for byte; each verdict is the full request check on a connected site (signer key "master" known, relay key as named, null = not connected to the cloud); `relay_ok` is what the countersignature check alone answers.',
		'keys'        => array(
			'cloud' => array(
				'seed_hex'   => bin2hex( $editorialorbit_seed( 'cloud' ) ),
				'public_key' => Base64Url::encode( $editorialorbit_cloud->public_key ),
				'key_id'     => $editorialorbit_cloud->id(),
			),
		),
		'countersign' => array(
			'signer'      => 'cloud',
			'delivery_id' => $editorialorbit_delivery,
			'method'      => $editorialorbit_relayed['method'],
			'path'        => $editorialorbit_relayed['path'],
			'headers'     => $editorialorbit_main,
			'timestamp'   => $editorialorbit_relay_at,
			'nonce'       => $editorialorbit_relay_nonce,
			'expect'      => array(
				'canonical' => RelayCountersignature::canonical( $editorialorbit_delivery, $editorialorbit_relayed['method'], $editorialorbit_relayed['path'], $editorialorbit_main['X-EO-Nonce'], (string) $editorialorbit_relay_at, $editorialorbit_relay_nonce, $editorialorbit_main['X-EO-Content-SHA256'] ),
				'headers'   => $editorialorbit_relay( $editorialorbit_cloud, $editorialorbit_relay_at ),
			),
		),
		'verdicts'    => array(
			$editorialorbit_relay_case( 'relayed 3 hours later', $editorialorbit_good, $editorialorbit_relay_at, 'cloud', array(), array( 'ok' => true ) ) + array( 'relay_ok' => true ),
			$editorialorbit_relay_case( 'site not connected to the cloud', $editorialorbit_good, $editorialorbit_relay_at, null, array(), $editorialorbit_stale ) + array( 'relay_ok' => true ),
			$editorialorbit_relay_case( 'relay timestamp 301 s old', $editorialorbit_good, $editorialorbit_relay_at + 301, 'cloud', array(), $editorialorbit_stale ) + array( 'relay_ok' => false ),
			$editorialorbit_relay_case( 'main signature 25 hours and 1 s old', $editorialorbit_main + $editorialorbit_relay( $editorialorbit_cloud, $editorialorbit_late_at ), $editorialorbit_late_at, 'cloud', array(), $editorialorbit_stale ) + array( 'relay_ok' => false ),
			$editorialorbit_relay_case( 'countersigned by another key', $editorialorbit_main + $editorialorbit_relay( $editorialorbit_keys['other'], $editorialorbit_relay_at ), $editorialorbit_relay_at, 'cloud', array(), $editorialorbit_bad ) + array( 'relay_ok' => false ),
			$editorialorbit_relay_case( 'delivery id changed after signing', array( 'X-EO-Relay-Id' => '00000000-0000-4000-8000-000000000000' ) + $editorialorbit_good, $editorialorbit_relay_at, 'cloud', array(), $editorialorbit_bad ) + array( 'relay_ok' => false ),
			$editorialorbit_relay_case( 'relay nonce replayed', $editorialorbit_good, $editorialorbit_relay_at, 'cloud', array( $editorialorbit_relay_nonce ), array( 'ok' => false, 'code' => 'eorb_connector_replay', 'status' => 401 ) ) + array( 'relay_ok' => true ),
			$editorialorbit_relay_case( 'fresh request with no relay headers', $editorialorbit_main, $editorialorbit_now, 'cloud', array(), array( 'ok' => true ) ) + array( 'relay_ok' => null ),
		),
	)
);

echo "Wrote the vectors.\n";

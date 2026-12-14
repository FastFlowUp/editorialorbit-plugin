<?php
/**
 * Test only: a canned Claude and OpenAI for the e2e specs (TC-AI shared preconditions: no
 * real provider is ever called).
 *
 * Loaded by the mu-plugin the e2e helper `tests/e2e/helpers/ai.js` writes while an AI spec
 * runs, on a local site with `EORB_TEST_MOCKS` only. Every request to api.anthropic.com or
 * api.openai.com is answered here from the schema it asks for, and a short summary of it is
 * kept in the option `eorb_e2e_ai_requests` (feature schema keys, the start of the user text,
 * whether images went) so a spec can check what would have been sent. Nothing leaves the site.
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'EORB_TEST_MOCKS' ) || ! EORB_TEST_MOCKS || 'local' !== wp_get_environment_type() || defined( 'DIR_TESTDATA' ) ) {
	return;
}

add_filter(
	'pre_http_request',
	static function ( $preempt, $args, $url ) {
		if ( false !== $preempt || ! is_string( $url ) ) {
			return $preempt;
		}
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( ! in_array( $host, array( 'api.anthropic.com', 'api.openai.com' ), true ) ) {
			return $preempt;
		}

		$reply = static fn( array $body, int $status = 200 ): array => array(
			'headers'  => array( 'content-type' => 'application/json' ),
			'body'     => (string) wp_json_encode( $body ),
			'response' => array(
				'code'    => $status,
				'message' => 'Mock',
			),
			'cookies'  => array(),
			'filename' => null,
		);

		// Model lists.
		if ( str_contains( $url, '/models' ) && 'GET' === strtoupper( (string) ( $args['method'] ?? 'GET' ) ) ) {
			return $reply(
				'api.anthropic.com' === $host
					? array(
						'data' => array(
							array(
								'id'           => 'claude-sonnet-5-5',
								'display_name' => 'Claude Sonnet 5.5',
							),
						),
					)
					: array( 'data' => array( array( 'id' => 'gpt-5' ) ) )
			);
		}

		$body   = json_decode( (string) ( $args['body'] ?? '' ), true );
		$body   = is_array( $body ) ? $body : array();
		$schema = 'api.anthropic.com' === $host
			? (array) ( $body['output_config']['format']['schema'] ?? array() )
			: (array) ( $body['text']['format']['schema'] ?? array() );
		$parts  = 'api.anthropic.com' === $host ? (array) ( $body['messages'][0]['content'] ?? array() ) : (array) ( $body['input'][0]['content'] ?? array() );
		$text   = '';
		$images = 0;
		foreach ( $parts as $part ) {
			if ( in_array( $part['type'] ?? '', array( 'image', 'input_image' ), true ) ) {
				++$images;
			} elseif ( isset( $part['text'] ) ) {
				$text = (string) $part['text'];
			}
		}
		$required = array_values( (array) ( $schema['required'] ?? array() ) );
		sort( $required );

		$log   = (array) get_option( 'eorb_e2e_ai_requests', array() );
		$log[] = array(
			'keys'   => $required,
			'text'   => mb_substr( $text, 0, 400 ),
			'system' => mb_substr( (string) ( $body['system'] ?? $body['instructions'] ?? '' ), 0, 600 ),
			'images' => $images,
		);
		update_option( 'eorb_e2e_ai_requests', array_slice( $log, -30 ), false );

		$data = match ( implode( ',', $required ) ) {
			'headings,internal_links,keyword_gaps,titles' => array(
				'titles'         => array( 'Content calendars that keep teams on time' ),
				'keyword_gaps'   => array( 'editorial workflow' ),
				'headings'       => eorb_e2e_mock_heading( $text ),
				'internal_links' => array(),
			),
			'options'                     => array( 'options' => array( 'Plan, review and publish on time with one calendar your whole team trusts.', 'A short guide to running a content calendar.' ) ),
			'issues'                      => array(
				'issues' => array(
					array(
						'quote'      => 'very',
						'rule'       => 'Avoid filler words',
						'suggestion' => 'truly',
						'severity'   => 'low',
					),
				),
			),
			'alt_text'                    => array( 'alt_text' => 'A desk with a printed content calendar and a coffee cup' ),
			'faq,question_headings,summary' => array(
				'summary'           => 'A content calendar shows what your team publishes and when, so nobody misses a deadline.',
				'question_headings' => array( 'What is a content calendar?' ),
				'faq'               => array(
					array(
						'q' => 'Who owns the calendar?',
						'a' => 'The managing editor keeps it up to date.',
					),
				),
			),
			'suggestions'                 => array( 'suggestions' => eorb_e2e_mock_featured( $text ) ),
			'ok'                          => array( 'ok' => true ),
			'audience,do,dont,preferred_terms,tone' => array(
				'tone'            => array( 'friendly', 'confident' ),
				'audience'        => 'Editors and marketing leads at mid-size companies.',
				'do'              => array( 'Lead with the reader\'s problem.' ),
				'dont'            => array( 'Don\'t use jargon without explaining it.' ),
				'preferred_terms' => array(
					array(
						'term'        => 'utilize',
						'replacement' => 'use',
					),
				),
			),
			'sections'                    => array( 'sections' => eorb_e2e_mock_sections( (array) ( $schema['properties']['sections']['properties'] ?? array() ) ) ),
			default                       => array(),
		};

		if ( 'api.anthropic.com' === $host ) {
			return $reply(
				array(
					'id'          => 'msg_e2e',
					'type'        => 'message',
					'model'       => (string) ( $body['model'] ?? 'claude-sonnet-5-5' ),
					'stop_reason' => 'end_turn',
					'content'     => array(
						array(
							'type' => 'text',
							'text' => (string) wp_json_encode( $data ),
						),
					),
					'usage'       => array(
						'input_tokens'  => 1000,
						'output_tokens' => 200,
					),
				)
			);
		}

		return $reply(
			array(
				'id'     => 'resp_e2e',
				'model'  => (string) ( $body['model'] ?? 'gpt-5' ),
				'status' => 'completed',
				'output' => array(
					array(
						'type'    => 'message',
						'content' => array(
							array(
								'type' => 'output_text',
								'text' => (string) wp_json_encode( $data ),
							),
						),
					),
				),
				'usage'  => array(
					'input_tokens'  => 1000,
					'output_tokens' => 200,
				),
			)
		);
	},
	99,
	3
);

/**
 * A brief draft: one line for each empty section asked for.
 *
 * @param array<string, mixed> $properties The sections' schema properties.
 * @return array<string, string>
 */
function eorb_e2e_mock_sections( array $properties ): array {
	$out = array();
	foreach ( array_keys( $properties ) as $key ) {
		$out[ (string) $key ] = str_contains( (string) $key, 'count' ) ? '1200' : 'AI draft for ' . str_replace( '_', ' ', (string) $key ) . '.';
	}

	return $out;
}

/**
 * A heading rewrite for the first heading in the prompt ("Headings:\n- …").
 *
 * @param string $text User text.
 * @return list<array{current: string, suggested: string}>
 */
function eorb_e2e_mock_heading( string $text ): array {
	if ( ! preg_match( '/Headings:\n- ([^\n]+)/', $text, $found ) ) {
		return array();
	}

	return array(
		array(
			'current'   => $found[1],
			'suggested' => $found[1] . ' today',
		),
	);
}

/**
 * The first candidate of a featured-image prompt ("Candidates (id: …):\n12: …").
 *
 * @param string $text User text.
 * @return list<array{attachment_id: int, reason: string}>
 */
function eorb_e2e_mock_featured( string $text ): array {
	if ( ! preg_match( '/Candidates[^\n]*\n(\d+):/', $text, $found ) ) {
		return array();
	}

	return array(
		array(
			'attachment_id' => (int) $found[1],
			'reason'        => 'Shows the calendar the post describes.',
		),
	);
}

<?php
/**
 * AI assistant sources (analytics.md §12, EO-ANA-026, R54a).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Analytics;

defined( 'ABSPATH' ) || exit;

/**
 * Maps a GA4 `sessionSource` to an assistant key. Unknown sources whose name contains `gpt`,
 * `ai` or `llm` (and aren't on the exclude list) are `other_ai` ("Other AI (check)"); `(direct)`,
 * search engines and everything else are never AI (ANA rule 11). The list ships with the plugin
 * (no remote fetch) and is extended with the `eorb_ai_referrers` filter (`array<host, key>`).
 */
class AiReferrers {

	public const OTHER = 'other_ai';

	/**
	 * Known hosts => assistant key.
	 *
	 * @var array<string, string>
	 */
	public const HOSTS = array(
		'chatgpt.com'             => 'chatgpt',
		'chat.openai.com'         => 'chatgpt',
		'openai.com'              => 'chatgpt',
		'perplexity.ai'           => 'perplexity',
		'www.perplexity.ai'       => 'perplexity',
		'gemini.google.com'       => 'gemini',
		'bard.google.com'         => 'gemini',
		'copilot.microsoft.com'   => 'copilot',
		'copilot.cloud.microsoft' => 'copilot',
		'm365.cloud.microsoft'    => 'copilot',
		'claude.ai'               => 'claude',
		'chat.deepseek.com'       => 'deepseek',
		'deepseek.com'            => 'deepseek',
		'meta.ai'                 => 'meta_ai',
		'www.meta.ai'             => 'meta_ai',
		'grok.com'                => 'grok',
		'x.ai'                    => 'grok',
		'chat.mistral.ai'         => 'mistral',
		'you.com'                 => 'you',
		'phind.com'               => 'phind',
	);

	/**
	 * Sources that match the loose pattern but aren't assistants.
	 *
	 * @var list<string>
	 */
	public const EXCLUDE = array( '(direct)', '(not set)', 'google', 'bing', 'mail.google.com', 't.co', 'aol', 'yahoo', 'mail.yahoo.com', 'mail', 'email', 'gmail', 'outlook.live.com', 'mail.aol.com', 'baidu', 'duckduckgo', 'ecosia.org', 'yandex', 'naver', 'linkedin.com', 'lnkd.in', 'facebook.com', 'instagram.com' );

	/**
	 * Known hosts, with the filter applied.
	 *
	 * @return array<string, string>
	 */
	public function hosts(): array {
		/**
		 * Filters the AI assistant sources: host => assistant key.
		 *
		 * @param array<string, string> $hosts Hosts.
		 */
		$hosts = apply_filters( 'eorb_ai_referrers', self::HOSTS );
		if ( ! is_array( $hosts ) ) {
			return self::HOSTS;
		}
		$out = array();
		foreach ( $hosts as $host => $key ) {
			$host = strtolower( trim( (string) $host ) );
			$key  = sanitize_key( (string) $key );
			if ( '' !== $host && '' !== $key ) {
				$out[ $host ] = $key;
			}
		}

		return $out;
	}

	/**
	 * The assistant key of a source, `other_ai` for an unlisted AI-looking source, or null.
	 *
	 * @param string $source GA4 `sessionSource` (a host, or `chatgpt.com` from `utm_source`).
	 */
	public function classify( string $source ): ?string {
		$source = strtolower( trim( $source ) );
		if ( '' === $source || in_array( $source, self::EXCLUDE, true ) ) {
			return null;
		}

		$hosts = $this->hosts();
		if ( isset( $hosts[ $source ] ) ) {
			return $hosts[ $source ];
		}
		$bare = (string) preg_replace( '/^www\./', '', $source );
		if ( isset( $hosts[ $bare ] ) ) {
			return $hosts[ $bare ];
		}

		return 1 === preg_match( '/(gpt|ai|llm)/', $source ) ? self::OTHER : null;
	}

	/**
	 * TC-ANA-026f's name for classify().
	 *
	 * @param string $source Source.
	 */
	public function match( string $source ): ?string {
		return $this->classify( $source );
	}

	/**
	 * Assistant labels by key; `other_ai` reads "Other AI (check)".
	 *
	 * @return array<string, string>
	 */
	public function labels(): array {
		$labels = array(
			'chatgpt'    => 'ChatGPT',
			'perplexity' => 'Perplexity',
			'gemini'     => 'Gemini',
			'copilot'    => 'Copilot',
			'claude'     => 'Claude',
			'deepseek'   => 'DeepSeek',
			'meta_ai'    => 'Meta AI',
			'grok'       => 'Grok',
			'mistral'    => 'Le Chat (Mistral)',
			'you'        => 'You.com',
			'phind'      => 'Phind',
		);
		foreach ( array_unique( array_values( $this->hosts() ) ) as $key ) {
			if ( ! isset( $labels[ $key ] ) ) {
				$labels[ $key ] = ucwords( str_replace( '_', ' ', $key ) );
			}
		}
		$labels[ self::OTHER ] = __( 'Other AI (check)', 'editorialorbit' );

		return $labels;
	}
}

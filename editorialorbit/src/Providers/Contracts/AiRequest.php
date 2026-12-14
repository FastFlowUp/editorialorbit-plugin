<?php
/**
 * One AI request (providers.md §1).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Providers\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Feature, model, prompts and the output schema.
 */
final class AiRequest {

	/**
	 * Build it.
	 *
	 * @param string                     $feature           `seo`, `brief`, `brand_check`, `alt_text`, `meta_description`, `test`.
	 * @param string                     $model             Model ID.
	 * @param string                     $system            System prompt.
	 * @param string                     $user              User content.
	 * @param array<string, mixed>       $schema            JSON Schema, `additionalProperties: false`.
	 * @param string                     $schema_name       E.g. `eorb_seo_suggestions`.
	 * @param array<string, mixed>|null  $image             `{media_type, base64}` or `{url}`.
	 * @param int                        $max_output_tokens Output limit.
	 * @param int                        $timeout           Seconds.
	 * @param list<array<string, mixed>> $images            More images after `$image`, each `{label?, media_type, base64}` (the label is text sent just before it, e.g. "Candidate 12:").
	 */
	public function __construct(
		public readonly string $feature,
		public readonly string $model,
		public readonly string $system,
		public readonly string $user,
		public readonly array $schema,
		public readonly string $schema_name,
		public readonly ?array $image = null,
		public readonly int $max_output_tokens = 2048,
		public readonly int $timeout = 60,
		public readonly array $images = array(),
	) {}

	/**
	 * Whether any image goes with the request.
	 */
	public function has_images(): bool {
		return null !== $this->image || array() !== $this->images;
	}
}

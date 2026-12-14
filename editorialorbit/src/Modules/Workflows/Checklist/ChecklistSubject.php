<?php
/**
 * What a checklist is evaluated against (EO-WF-015).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Checklist;

use Closure;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Workflows\Editor\DocSchema;

defined( 'ABSPATH' ) || exit;

/**
 * The task and its text: the EditorialOrbit editor's doc for managed posts, else the
 * post's HTML (detached posts, the block editor), with unsaved editor state laid on top by
 * `POST /editor/{post_id}/checklist`. Labels are read only when a rule asks for them.
 */
final class ChecklistSubject {

	/**
	 * Labels: type slug → term slugs, read on first use.
	 *
	 * @var array<string, list<string>>|null
	 */
	private ?array $labels = null;

	/**
	 * Build a subject.
	 *
	 * @param Task|null                 $task               The task, when there is one.
	 * @param array<string, mixed>|null $doc                Editor doc (managed posts).
	 * @param string|null               $html               Post HTML (when there is no doc).
	 * @param string                    $title              Title.
	 * @param string                    $excerpt            Excerpt.
	 * @param string                    $description        Search (meta) description.
	 * @param string                    $focus_keyword      Focus keyword.
	 * @param int|null                  $featured_image_id  Featured image attachment.
	 * @param string                    $featured_image_alt Its alt text.
	 * @param Closure|null              $label_reader       `fn(): array<string, list<string>>`.
	 */
	public function __construct(
		public readonly ?Task $task,
		public readonly ?array $doc,
		public readonly ?string $html,
		public readonly string $title = '',
		public readonly string $excerpt = '',
		public readonly string $description = '',
		public readonly string $focus_keyword = '',
		public readonly ?int $featured_image_id = null,
		public readonly string $featured_image_alt = '',
		private readonly ?Closure $label_reader = null
	) {}

	/**
	 * A copy with some values replaced (unsaved editor state).
	 *
	 * @param array<string, mixed> $changes Property => value.
	 */
	public function with( array $changes ): self {
		$value = fn( string $key ) => array_key_exists( $key, $changes ) ? $changes[ $key ] : $this->{$key};

		return new self(
			$this->task,
			$value( 'doc' ),
			$value( 'html' ),
			(string) $value( 'title' ),
			(string) $value( 'excerpt' ),
			(string) $value( 'description' ),
			(string) $value( 'focus_keyword' ),
			$value( 'featured_image_id' ),
			(string) $value( 'featured_image_alt' ),
			$this->label_reader
		);
	}

	/**
	 * Words in the text (the editor's own count for a doc, R168).
	 */
	public function word_count(): int {
		if ( null !== $this->doc ) {
			return DocSchema::word_count( $this->doc );
		}

		// Block ends and line breaks separate words; inline tags don't.
		$html = (string) preg_replace( '#(</(?:p|h[1-6]|li|div|blockquote|td|th|figcaption|pre)>|<br\s*/?>)#i', '$1 ', (string) $this->html );
		$text = trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) ) );

		return '' === $text ? 0 : count( (array) preg_split( '/\s+/u', $text ) );
	}

	/**
	 * The images in the text, in order.
	 *
	 * @return list<array{src: string, alt: string}>
	 */
	public function images(): array {
		$images = array();
		if ( null !== $this->doc ) {
			DocSchema::walk(
				$this->doc,
				static function ( array $node ) use ( &$images ): void {
					if ( 'image' === ( $node['type'] ?? '' ) ) {
						$attrs    = is_array( $node['attrs'] ?? null ) ? $node['attrs'] : array();
						$images[] = array(
							'src' => is_string( $attrs['src'] ?? null ) ? $attrs['src'] : '',
							'alt' => is_string( $attrs['alt'] ?? null ) ? $attrs['alt'] : '',
						);
					}
				}
			);

			return $images;
		}

		if ( preg_match_all( '/<img\b[^>]*>/i', (string) $this->html, $tags ) ) {
			foreach ( $tags[0] as $tag ) {
				$src      = preg_match( '/\ssrc\s*=\s*("|\')(.*?)\1/i', $tag, $m ) ? $m[2] : '';
				$alt      = preg_match( '/\salt\s*=\s*("|\')(.*?)\1/i', $tag, $n ) ? html_entity_decode( $n[2], ENT_QUOTES, 'UTF-8' ) : '';
				$images[] = array(
					'src' => $src,
					'alt' => $alt,
				);
			}
		}

		return $images;
	}

	/**
	 * The task's labels: type slug → term slugs.
	 *
	 * @return array<string, list<string>>
	 */
	public function labels(): array {
		if ( null === $this->labels ) {
			$read         = null === $this->label_reader ? array() : ( $this->label_reader )();
			$this->labels = is_array( $read ) ? $read : array();
		}

		return $this->labels;
	}

	/**
	 * Whether the task has a brief.
	 */
	public function has_brief(): bool {
		return null !== $this->task && $this->task->has_brief;
	}
}

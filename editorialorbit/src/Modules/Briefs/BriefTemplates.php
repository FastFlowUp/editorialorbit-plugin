<?php
/**
 * Brief templates: the built-in "Standard brief" and the saved ones (`eorb_brief_templates`).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Briefs;

use EditorialOrbit\Core\Rest\RestError;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; the screens escape them where they show them.

/**
 * Which template a task's brief follows and its sections (M1-T47), and saving the list from
 * Settings › Templates › Brief templates (M1-T48, EO-BRF-003, SCR-BRF-03).
 *
 * Standard sections keep their own (translated) label and help; a template only chooses
 * whether each shows, whether it's required and its order. Objective always shows and is
 * always required (a brief can't be saved without it, EO-BRF-001). Reference links are the
 * standard section `links` (sent as the brief's `links`, not as a section value). Custom
 * sections are keyed `custom_<slug>` (data-model.md §3 `sections`). Required sections are
 * needed to start drafting, not to save (EO-BRF-004 AC2).
 *
 * A template is `{key, name, post_types[], target?, sections:[{key, label, help, required,
 * enabled, position, custom}]}` (rest-api.md §5). `target` is `task` (default) or `campaign`.
 *
 * @phpstan-type TemplateSection array{key: string, label: string, help: string, required: bool, enabled: bool, position: int, custom: bool}
 * @phpstan-type Template array{key: string, name: string, post_types: list<string>, target: string, sections: list<TemplateSection>}
 */
class BriefTemplates {

	/**
	 * Option holding the saved templates (data-model.md §8).
	 */
	public const OPTION = 'eorb_brief_templates';

	/**
	 * Key of the built-in template, which can't be deleted.
	 */
	public const STANDARD = 'standard';

	/**
	 * Section holding a number, not text.
	 */
	public const WORD_COUNT = 'target_word_count';

	/**
	 * The reference links "section": the brief's `links`, not a section value.
	 */
	public const LINKS = 'links';

	/**
	 * The section every brief needs (EO-BRF-001).
	 */
	public const OBJECTIVE = 'objective';

	/**
	 * Custom section keys.
	 */
	public const CUSTOM_PATTERN = '/^custom_[a-z0-9_]{1,50}$/';

	/**
	 * Template keys (settings-schema.md §1).
	 */
	private const KEY_PATTERN = '/^[a-z0-9_]{1,64}$/';

	/**
	 * Limits (settings-schema.md §1).
	 */
	private const MAX_NAME     = 100;
	private const MAX_LABEL    = 100;
	private const MAX_HELP     = 255;
	private const MAX_TEMPLATE = 50;
	private const MAX_CUSTOM   = 20;

	/**
	 * The standard sections in their default order (EO-BRF-001), after the
	 * `eorb_brief_standard_sections` filter.
	 *
	 * @return list<TemplateSection>
	 */
	public function standard_sections(): array {
		$defaults = array(
			array( 'objective', __( 'Objective', 'editorialorbit' ), __( 'What should this piece achieve?', 'editorialorbit' ), true ),
			array( 'audience', __( 'Audience', 'editorialorbit' ), __( 'Who is it for?', 'editorialorbit' ), false ),
			array( 'key_messages', __( 'Key messages', 'editorialorbit' ), __( 'What must the reader take away?', 'editorialorbit' ), false ),
			array( 'primary_keyword', __( 'Primary keyword', 'editorialorbit' ), '', false ),
			array( 'secondary_keywords', __( 'Secondary keywords', 'editorialorbit' ), '', false ),
			array( 'content_type', __( 'Content type', 'editorialorbit' ), __( 'For example a how-to, case study or announcement.', 'editorialorbit' ), false ),
			array( self::WORD_COUNT, __( 'Target word count', 'editorialorbit' ), '', false ),
			array( self::LINKS, __( 'Reference links', 'editorialorbit' ), '', false ),
			array( 'requirements', __( 'Requirements', 'editorialorbit' ), __( 'Anything the piece must include.', 'editorialorbit' ), false ),
			array( 'notes', __( 'Notes', 'editorialorbit' ), '', false ),
		);

		$sections = array();
		foreach ( $defaults as $position => $section ) {
			$sections[] = array(
				'key'      => $section[0],
				'label'    => $section[1],
				'help'     => $section[2],
				'required' => $section[3],
				'enabled'  => true,
				'position' => $position,
				'custom'   => false,
			);
		}

		/**
		 * Filters the standard brief sections (EO-BRF-001, EO-BRF-003).
		 *
		 * @param array $sections `[{key, label, help, required, enabled, position, custom}]`.
		 */
		$filtered = apply_filters( 'eorb_brief_standard_sections', $sections );

		return self::clean_sections( (array) $filtered );
	}

	/**
	 * Keys of the standard sections (`links` included).
	 *
	 * @return list<string>
	 */
	public function standard_keys(): array {
		return array_column( $this->standard_sections(), 'key' );
	}

	/**
	 * Keys of the standard sections that hold a value in `sections` (all but `links`).
	 *
	 * @return list<string>
	 */
	public function text_keys(): array {
		return array_values( array_diff( $this->standard_keys(), array( self::LINKS ) ) );
	}

	/**
	 * Every template, the built-in one first.
	 *
	 * @return list<Template>
	 */
	public function all(): array {
		$standard = array(
			'key'        => self::STANDARD,
			'name'       => __( 'Standard brief', 'editorialorbit' ),
			'post_types' => array(),
			'target'     => 'task',
			'sections'   => $this->standard_sections(),
		);

		$templates = array( self::STANDARD => $standard );
		$stored    = get_option( self::OPTION, array() );

		foreach ( is_array( $stored ) ? $stored : array() as $template ) {
			if ( ! is_array( $template ) || ! isset( $template['key'] ) || ! is_string( $template['key'] ) || '' === $template['key'] ) {
				continue;
			}

			$key      = sanitize_key( $template['key'] );
			$sections = isset( $template['sections'] ) && is_array( $template['sections'] ) ? $this->with_standard( self::clean_sections( $template['sections'] ) ) : array();

			$templates[ $key ] = array(
				'key'        => $key,
				'name'       => self::STANDARD !== $key && isset( $template['name'] ) && is_string( $template['name'] ) && '' !== $template['name'] ? $template['name'] : $standard['name'],
				'post_types' => self::STANDARD !== $key && isset( $template['post_types'] ) && is_array( $template['post_types'] ) ? array_values( array_map( 'strval', array_filter( $template['post_types'], 'is_string' ) ) ) : array(),
				'target'     => self::STANDARD !== $key && isset( $template['target'] ) && 'campaign' === $template['target'] ? 'campaign' : 'task',
				'sections'   => array() === $sections ? $standard['sections'] : $sections,
			);
		}

		return array_values( $templates );
	}

	/**
	 * A template by key, or null.
	 *
	 * @param string $key Template key.
	 * @return Template|null
	 */
	public function get( string $key ): ?array {
		foreach ( $this->all() as $template ) {
			if ( $template['key'] === $key ) {
				return $template;
			}
		}

		return null;
	}

	/**
	 * The task template assigned to a post type, else "Standard brief" (EO-BRF-003).
	 *
	 * @param string $post_type Post type.
	 * @return Template
	 */
	public function for_post_type( string $post_type ): array {
		$templates = $this->all();

		foreach ( $templates as $template ) {
			if ( 'task' === $template['target'] && in_array( $post_type, $template['post_types'], true ) ) {
				return $template;
			}
		}

		return $templates[0];
	}

	/**
	 * The enabled sections of a template in their order.
	 *
	 * @param array $template Template.
	 * @phpstan-param Template $template
	 * @return list<TemplateSection>
	 */
	public function enabled_sections( array $template ): array {
		$sections = array_values( array_filter( $template['sections'], static fn( array $section ): bool => $section['enabled'] ) );
		usort( $sections, static fn( array $a, array $b ): int => $a['position'] <=> $b['position'] );

		return $sections;
	}

	/**
	 * Validate and store the whole list (`PUT /brief-templates`). The order sent is the order
	 * kept; a section's place in its list is its `position`.
	 *
	 * @param mixed $raw Sent `templates`.
	 * @return list<Template> The saved templates, as all() reads them.
	 * @throws RestError `400 rest_invalid_param` with per-field messages in `data.params`.
	 */
	public function save( $raw ): array {
		$errors = array();
		$clean  = array();

		if ( ! is_array( $raw ) || ! array_is_list( $raw ) ) {
			self::fail( array( 'templates' => __( 'Send a list of templates.', 'editorialorbit' ) ) );
		}
		if ( count( $raw ) > self::MAX_TEMPLATE ) {
			/* translators: %d: most templates. */
			self::fail( array( 'templates' => sprintf( __( 'Keep it to %d templates.', 'editorialorbit' ), self::MAX_TEMPLATE ) ) );
		}

		$keys  = array();
		$taken = array(); // "target:post_type" => template index.
		foreach ( $raw as $index => $template ) {
			$field = 'templates.' . $index;
			if ( ! is_array( $template ) ) {
				$errors[ $field ] = __( 'Each template must be an object.', 'editorialorbit' );
				continue;
			}

			$name = isset( $template['name'] ) && is_string( $template['name'] ) ? trim( sanitize_text_field( $template['name'] ) ) : '';
			$key  = isset( $template['key'] ) && is_string( $template['key'] ) && '' !== $template['key'] ? $template['key'] : self::unique_key( self::slug( $name ), $keys );

			if ( 1 !== preg_match( self::KEY_PATTERN, $key ) ) {
				$errors[ $field . '.key' ] = __( 'Use lower-case letters, numbers and underscores.', 'editorialorbit' );
				continue;
			}
			if ( in_array( $key, $keys, true ) ) {
				$errors[ $field . '.key' ] = __( 'Two templates have the same key.', 'editorialorbit' );
				continue;
			}
			$keys[] = $key;

			$standard = self::STANDARD === $key;
			if ( ! $standard && '' === $name ) {
				$errors[ $field . '.name' ] = __( 'Give the template a name.', 'editorialorbit' );
			} elseif ( mb_strlen( $name ) > self::MAX_NAME ) {
				/* translators: %d: most characters. */
				$errors[ $field . '.name' ] = sprintf( __( 'Keep it under %d characters.', 'editorialorbit' ), self::MAX_NAME );
			}

			$target = ! $standard && isset( $template['target'] ) && 'campaign' === $template['target'] ? 'campaign' : 'task';
			if ( isset( $template['target'] ) && ! in_array( $template['target'], array( 'task', 'campaign' ), true ) ) {
				$errors[ $field . '.target' ] = __( 'Choose task or campaign.', 'editorialorbit' );
			}

			$post_types = array();
			$sent_types = $template['post_types'] ?? array();
			if ( ! is_array( $sent_types ) ) {
				$errors[ $field . '.post_types' ] = __( 'Send a list of content types.', 'editorialorbit' );
			} elseif ( ! $standard ) {
				foreach ( $sent_types as $type ) {
					if ( ! is_string( $type ) || ! post_type_exists( $type ) ) {
						$errors[ $field . '.post_types' ] = __( 'Choose content types that exist on this site.', 'editorialorbit' );
						break;
					}
					if ( isset( $taken[ $target . ':' . $type ] ) ) {
						$errors[ $field . '.post_types' ] = __( 'Each content type can follow only one brief template.', 'editorialorbit' );
						break;
					}
					$taken[ $target . ':' . $type ] = $index;
					$post_types[]                   = $type;
				}
			}

			$sections = $this->clean_template_sections( $template['sections'] ?? null, $field . '.sections', $errors );

			$clean[] = array(
				'key'        => $key,
				'name'       => $standard ? '' : $name,
				'post_types' => array_values( array_unique( $post_types ) ),
				'target'     => $target,
				'sections'   => $sections,
			);
		}

		if ( array() === $errors && ! in_array( self::STANDARD, $keys, true ) ) {
			$errors['templates'] = __( 'The Standard brief is built in and can\'t be deleted.', 'editorialorbit' );
		}

		if ( array() !== $errors ) {
			self::fail( $errors );
		}

		update_option( self::OPTION, $clean, false );

		return $this->all();
	}

	/**
	 * Validate one template's sections: every standard section once (missing ones are added,
	 * hidden), custom sections with a label, Objective always shown and required.
	 *
	 * @param mixed                 $raw    Sent sections.
	 * @param string                $field  Error key prefix.
	 * @param array<string, string> $errors Field errors, added to.
	 * @return list<TemplateSection>
	 */
	private function clean_template_sections( $raw, string $field, array &$errors ): array {
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) ) {
			$errors[ $field ] = __( 'Send a list of sections.', 'editorialorbit' );
			return array();
		}

		$standard = array();
		foreach ( $this->standard_sections() as $section ) {
			$standard[ $section['key'] ] = $section;
		}

		$out    = array();
		$seen   = array();
		$custom = 0;
		foreach ( $raw as $index => $section ) {
			$at = $field . '.' . $index;
			if ( ! is_array( $section ) ) {
				$errors[ $at ] = __( 'Each section must be an object.', 'editorialorbit' );
				continue;
			}

			$key   = isset( $section['key'] ) && is_string( $section['key'] ) ? $section['key'] : '';
			$label = isset( $section['label'] ) && is_string( $section['label'] ) ? trim( sanitize_text_field( $section['label'] ) ) : '';
			$help  = isset( $section['help'] ) && is_string( $section['help'] ) ? trim( sanitize_text_field( $section['help'] ) ) : '';

			if ( isset( $standard[ $key ] ) ) {
				if ( isset( $seen[ $key ] ) ) {
					$errors[ $at . '.key' ] = __( 'This section is listed twice.', 'editorialorbit' );
					continue;
				}
				$seen[ $key ] = true;
				$objective    = self::OBJECTIVE === $key;
				$out[]        = array(
					'key'      => $key,
					'label'    => $standard[ $key ]['label'],
					'help'     => $standard[ $key ]['help'],
					'required' => $objective || ! empty( $section['required'] ),
					'enabled'  => $objective || ! isset( $section['enabled'] ) || (bool) $section['enabled'],
					'position' => 0,
					'custom'   => false,
				);
				continue;
			}

			if ( '' !== $key && 1 !== preg_match( self::CUSTOM_PATTERN, $key ) ) {
				$errors[ $at . '.key' ] = __( 'This section doesn\'t exist.', 'editorialorbit' );
				continue;
			}
			if ( '' === $label ) {
				$errors[ $at . '.label' ] = __( 'Give the section a label.', 'editorialorbit' );
				continue;
			}
			if ( mb_strlen( $label ) > self::MAX_LABEL ) {
				/* translators: %d: most characters. */
				$errors[ $at . '.label' ] = sprintf( __( 'Keep it under %d characters.', 'editorialorbit' ), self::MAX_LABEL );
				continue;
			}
			if ( mb_strlen( $help ) > self::MAX_HELP ) {
				/* translators: %d: most characters. */
				$errors[ $at . '.help' ] = sprintf( __( 'Keep it under %d characters.', 'editorialorbit' ), self::MAX_HELP );
				continue;
			}
			if ( ++$custom > self::MAX_CUSTOM ) {
				/* translators: %d: most custom sections. */
				$errors[ $at ] = sprintf( __( 'Add up to %d custom sections.', 'editorialorbit' ), self::MAX_CUSTOM );
				continue;
			}

			if ( '' === $key ) {
				$key = self::unique_key( 'custom_' . substr( self::slug( $label ), 0, 50 ), array_keys( $seen ) );
			}
			if ( isset( $seen[ $key ] ) ) {
				$errors[ $at . '.key' ] = __( 'This section is listed twice.', 'editorialorbit' );
				continue;
			}
			$seen[ $key ] = true;
			$out[]        = array(
				'key'      => $key,
				'label'    => $label,
				'help'     => $help,
				'required' => ! empty( $section['required'] ),
				'enabled'  => ! isset( $section['enabled'] ) || (bool) $section['enabled'],
				'position' => 0,
				'custom'   => true,
			);
		}

		foreach ( $standard as $key => $section ) {
			if ( ! isset( $seen[ $key ] ) ) {
				$out[] = array_merge(
					$section,
					array(
						'required' => self::OBJECTIVE === $key,
						'enabled'  => self::OBJECTIVE === $key,
					)
				);
			}
		}

		foreach ( $out as $position => $section ) {
			$out[ $position ]['position'] = $position;
		}

		return $out;
	}

	/**
	 * Stored sections with the standard ones' own label and help, Objective always shown and
	 * required, and standard sections the template doesn't list added hidden (links shown:
	 * templates saved before links became a section showed them).
	 *
	 * @param array $sections Stored sections.
	 * @phpstan-param list<TemplateSection> $sections
	 * @return list<TemplateSection>
	 */
	private function with_standard( array $sections ): array {
		if ( array() === $sections ) {
			return $sections;
		}

		$standard = array();
		foreach ( $this->standard_sections() as $section ) {
			$standard[ $section['key'] ] = $section;
		}

		$out  = array();
		$seen = array();
		foreach ( $sections as $section ) {
			$key = $section['key'];
			if ( isset( $seen[ $key ] ) || ( ! isset( $standard[ $key ] ) && 1 !== preg_match( self::CUSTOM_PATTERN, $key ) ) ) {
				continue;
			}
			$seen[ $key ] = true;
			if ( isset( $standard[ $key ] ) ) {
				$section['label']  = $standard[ $key ]['label'];
				$section['help']   = $standard[ $key ]['help'];
				$section['custom'] = false;
			} else {
				$section['custom'] = true;
			}
			if ( self::OBJECTIVE === $key ) {
				$section['required'] = true;
				$section['enabled']  = true;
			}
			$out[] = $section;
		}

		$last = array() === $out ? 0 : max( array_column( $out, 'position' ) );
		foreach ( $standard as $key => $section ) {
			if ( ! isset( $seen[ $key ] ) ) {
				$section['enabled']  = in_array( $key, array( self::LINKS, self::OBJECTIVE ), true );
				$section['required'] = self::OBJECTIVE === $key;
				$section['position'] = ++$last;
				$out[]               = $section;
			}
		}

		return $out;
	}

	/**
	 * The required sections of the brief's template that have no answer (EO-BRF-004 AC2).
	 *
	 * @param array $template Template.
	 * @phpstan-param Template $template
	 * @param Brief $brief    Brief.
	 * @return list<array{type: string, key: string, label: string}>
	 */
	public function missing_required( array $template, Brief $brief ): array {
		$missing = array();
		foreach ( $this->enabled_sections( $template ) as $section ) {
			if ( ! $section['required'] ) {
				continue;
			}
			$filled = self::LINKS === $section['key']
				? array() !== $brief->links
				: '' !== trim( (string) ( $brief->sections[ $section['key'] ] ?? '' ) );
			if ( ! $filled ) {
				$missing[] = array(
					'type'  => 'section',
					'key'   => $section['key'],
					'label' => $section['label'],
				);
			}
		}

		return $missing;
	}

	/**
	 * A key-safe version of a name: "Landing page brief" → "landing_page_brief".
	 *
	 * @param string $text Text.
	 */
	private static function slug( string $text ): string {
		$slug = trim( (string) preg_replace( '/[^a-z0-9]+/', '_', strtolower( remove_accents( $text ) ) ), '_' );

		return '' === $slug ? 'template' : substr( $slug, 0, 50 );
	}

	/**
	 * A key not in the list yet: `key`, `key_2`, `key_3`…
	 *
	 * @param string   $key   Wanted key.
	 * @param string[] $taken Keys in use.
	 */
	private static function unique_key( string $key, array $taken ): string {
		$candidate = $key;
		$n         = 2;
		while ( in_array( $candidate, $taken, true ) ) {
			$candidate = $key . '_' . $n;
			++$n;
		}

		return $candidate;
	}

	/**
	 * `400 rest_invalid_param`.
	 *
	 * @param array<string, string> $errors Field => message.
	 * @throws RestError Always.
	 */
	private static function fail( array $errors ): never {
		throw new RestError(
			'rest_invalid_param',
			/* translators: %s: comma-separated field names. */
			sprintf( __( 'Invalid parameter(s): %s', 'editorialorbit' ), implode( ', ', array_keys( $errors ) ) ),
			400,
			array( 'params' => $errors )
		);
	}

	/**
	 * Normalise stored or filtered sections.
	 *
	 * @param array<mixed> $sections Raw sections.
	 * @return list<TemplateSection>
	 */
	private static function clean_sections( array $sections ): array {
		$clean = array();

		foreach ( array_values( $sections ) as $index => $section ) {
			if ( ! is_array( $section ) || ! isset( $section['key'] ) || ! is_string( $section['key'] ) || '' === $section['key'] ) {
				continue;
			}

			$clean[] = array(
				'key'      => $section['key'],
				'label'    => isset( $section['label'] ) && is_string( $section['label'] ) ? $section['label'] : $section['key'],
				'help'     => isset( $section['help'] ) && is_string( $section['help'] ) ? $section['help'] : '',
				'required' => ! empty( $section['required'] ),
				'enabled'  => ! isset( $section['enabled'] ) || (bool) $section['enabled'],
				'position' => isset( $section['position'] ) && is_numeric( $section['position'] ) ? (int) $section['position'] : $index,
				'custom'   => ! empty( $section['custom'] ),
			);
		}

		return $clean;
	}
}

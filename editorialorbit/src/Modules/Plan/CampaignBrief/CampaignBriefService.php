<?php
/**
 * Campaign brief rules (EO-BRF-008, M1-T107): one brief per campaign, from a brief template,
 * written, or an uploaded PDF or DOCX.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Plan\CampaignBrief;

use EditorialOrbit\Core\Activity\ActivityLogger;
use EditorialOrbit\Core\Capabilities\MetaCaps;
use EditorialOrbit\Core\Rest\RestError;
use EditorialOrbit\Modules\Briefs\BriefTemplates;
use EditorialOrbit\Modules\Plan\Tasks\Task;
use EditorialOrbit\Modules\Plan\Campaigns\Campaign;
use EditorialOrbit\Modules\Plan\Campaigns\CampaignRepository;
use EditorialOrbit\Support\Dates;
use EditorialOrbit\Support\Url;
use WP_Post;
use WP_User;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- RestError messages go out as JSON; the screens escape them where they show them.

/**
 * - **From a template**: `kind = structured`, a brief template whose target is `campaign`, or
 *   the built-in Standard brief; the same section rules as task briefs (BRF rule 4: up to
 *   10,000 characters per section, Objective required, up to 20 reference links).
 * - **Write a brief**: `kind = document` with `document_html` (headings, lists, links and
 *   emphasis; kses'd), up to 10,000 characters of text (BRF rule 4).
 * - **Upload a document**: `kind = document` with `document_attachment_id`, a PDF or DOCX in
 *   the Media Library (uploaded through `POST /wp/v2/media`) no larger than the site's upload
 *   size; `415 eorb_file_type` or `413 eorb_file_too_large` otherwise (TC-BRF-008d). A DOCX
 *   is converted to read-only HTML (DocxConverter).
 *
 * Every change writes `campaign.brief_updated` on the campaign with the whole previous brief
 * in `before` (null when added) and the new one in `after`; a replaced document stays in the
 * Media Library (EO-BRF-008 AC4, TC-BRF-008f). Saving the same brief again changes nothing.
 *
 * @phpstan-import-type Template from BriefTemplates
 * @phpstan-import-type BriefData from CampaignBriefRepository
 */
class CampaignBriefService {

	/** Most characters per section and of written text (BRF rule 4). */
	public const MAX_TEXT = 10000;

	/** Most reference links (BRF rule 4). */
	public const MAX_LINKS = 20;

	/** Most characters in a link label. */
	private const MAX_LABEL = 200;

	/** Most words in "Target word count". */
	private const MAX_WORD_COUNT = 100000;

	/** File types an uploaded brief may have. */
	public const MIME_TYPES = array(
		'application/pdf',
		'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
	);

	/** Activity action of every change. */
	public const ACTION = 'campaign.brief_updated';

	/**
	 * Build the service.
	 *
	 * @param CampaignBriefRepository $briefs    Storage.
	 * @param BriefTemplates          $templates Brief templates (free Briefs module).
	 * @param CampaignRepository      $campaigns Campaigns.
	 * @param ActivityLogger          $activity  History.
	 * @param DocxConverter           $docx      DOCX → HTML.
	 */
	public function __construct(
		private CampaignBriefRepository $briefs,
		private BriefTemplates $templates,
		private CampaignRepository $campaigns,
		private ActivityLogger $activity,
		private DocxConverter $docx
	) {}

	/**
	 * The brief of a campaign.
	 *
	 * @param int $campaign_id Campaign.
	 */
	public function find( int $campaign_id ): ?CampaignBrief {
		return $this->briefs->find_by_campaign( $campaign_id );
	}

	/**
	 * The templates a campaign brief can start from: those with target `campaign`, then the
	 * built-in Standard brief.
	 *
	 * @return list<array{key: string, name: string, sections: list<array<string, mixed>>}>
	 */
	public function templates(): array {
		$out      = array();
		$standard = null;
		foreach ( $this->templates->all() as $template ) {
			$item = array(
				'key'      => $template['key'],
				'name'     => $template['name'],
				'sections' => $this->templates->enabled_sections( $template ),
			);
			if ( BriefTemplates::STANDARD === $template['key'] ) {
				$standard = $item;
			} elseif ( 'campaign' === $template['target'] ) {
				$out[] = $item;
			}
		}
		if ( null !== $standard ) {
			$out[] = $standard;
		}

		return $out;
	}

	/**
	 * Add or replace the brief (`PUT /campaigns/{id}/brief`).
	 *
	 * @param Campaign             $campaign The campaign.
	 * @param array<string, mixed> $input    `kind`, then `template_key` + `sections` + `links`, `document_html`, or `document_attachment_id`.
	 * @param int                  $user_id  Who saves.
	 * @param string               $origin   `manual`, or `template` when a campaign template adds it.
	 * @return array{brief: CampaignBrief, created: bool, changed: bool}
	 * @throws RestError 400, 409, 413 or 415.
	 */
	public function save( Campaign $campaign, array $input, int $user_id, string $origin = 'manual' ): array {
		$existing = $this->briefs->find_by_campaign( $campaign->id );
		$data     = $this->clean( $input, $existing );

		if ( null !== $existing && self::same( $existing, $data ) ) {
			return array(
				'brief'   => $existing,
				'created' => false,
				'changed' => false,
			);
		}

		$created = false;
		if ( null === $existing ) {
			$created = $this->briefs->insert( $campaign->id, $data, $user_id );
			if ( ! $created ) {
				// Someone added one meanwhile: replace theirs (one brief per campaign).
				$this->briefs->forget();
				$existing = $this->briefs->find_by_campaign( $campaign->id );
			}
		}
		if ( ! $created && ( null === $existing || ! $this->briefs->update( $existing, $data, $user_id ) ) ) {
			throw new RestError( 'eorb_conflict', __( 'Someone else changed this brief. Reload to see their changes.', 'editorialorbit' ), 409 );
		}

		$this->briefs->forget();
		$brief = $this->briefs->find_by_campaign( $campaign->id );
		if ( null === $brief ) {
			throw new RestError( 'eorb_conflict', __( 'The brief couldn\'t be saved. Try again.', 'editorialorbit' ), 409 );
		}

		$this->activity->log(
			self::ACTION,
			'campaign',
			$campaign->id,
			array(
				'campaign_id' => $campaign->id,
				'actor_id'    => $user_id,
				'before'      => null === $existing ? null : $existing->contents(),
				'after'       => $brief->contents(),
				'meta'        => array(
					'created'  => null === $existing,
					'source'   => $brief->source(),
					'version'  => $brief->version,
					'origin'   => $origin,
					'filename' => null === $brief->document_attachment_id ? null : self::filename( $brief->document_attachment_id ),
				),
			)
		);

		return array(
			'brief'   => $brief,
			'created' => null === $existing,
			'changed' => true,
		);
	}

	/**
	 * The REST shape (rest-api.md `GET /campaigns/{id}/brief`, plus what the Brief tab shows).
	 *
	 * @param CampaignBrief $brief The brief.
	 * @return array<string, mixed>
	 */
	public function prepare( CampaignBrief $brief ): array {
		$template = null;
		$sections = array();
		$other    = array();
		if ( CampaignBrief::KIND_STRUCTURED === $brief->kind ) {
			$found    = $this->templates->get( $brief->template_key ) ?? $this->templates->get( BriefTemplates::STANDARD );
			$enabled  = null === $found ? array() : $this->templates->enabled_sections( $found );
			$keys     = array_column( $enabled, 'key' );
			$template = null === $found ? null : array(
				'key'      => $found['key'],
				'name'     => $found['name'],
				'sections' => $enabled,
			);
			foreach ( $brief->sections as $key => $value ) {
				if ( in_array( $key, $keys, true ) ) {
					$sections[ $key ] = $value;
				} else {
					$other[ $key ] = $value;
				}
			}
		}

		return array(
			'id'             => $brief->id,
			'campaign_id'    => $brief->campaign_id,
			'kind'           => $brief->kind,
			'source'         => $brief->source(),
			'template'       => $template,
			'sections'       => (object) $sections,
			'other_sections' => (object) $other,
			'links'          => CampaignBrief::KIND_STRUCTURED === $brief->kind ? $brief->links : array(),
			'document_html'  => CampaignBrief::KIND_DOCUMENT === $brief->kind ? $brief->document_html : null,
			'document_note'  => $this->document_note( $brief ),
			'document'       => null === $brief->document_attachment_id ? null : self::document( $brief->document_attachment_id ),
			'version'        => $brief->version,
			'author'         => self::person( $brief->author_id ),
			'updated_by'     => self::person( $brief->updated_by ),
			'created_at'     => Dates::to_iso( $brief->created_at ),
			'updated_at'     => Dates::to_iso( $brief->updated_at ),
			'can_edit'       => current_user_can( 'eorb_manage_campaigns' ),
		);
	}

	/**
	 * The nearest campaign brief for a task: its campaign's, else the closest parent's that has
	 * one and the user can see (EO-BRF-008 AC3).
	 *
	 * @param Task $task The task.
	 * @return array{campaign_id: int, ref: string, title: string, url: string}|null
	 */
	public function nearest_for_task( Task $task ): ?array {
		if ( null === $task->campaign_id ) {
			return null;
		}
		$campaign = $this->campaigns->get( $task->campaign_id );
		if ( null === $campaign ) {
			return null;
		}

		$chain = array_merge( array( $campaign->id ), array_reverse( $campaign->ancestor_ids() ) );
		$with  = $this->briefs->campaigns_with_brief( $chain );
		foreach ( $chain as $id ) {
			if ( ! in_array( $id, $with, true ) ) {
				continue;
			}
			if ( ! current_user_can( 'eorb_manage_campaigns' ) && ! current_user_can( MetaCaps::VIEW_CAMPAIGN, $id ) ) {
				continue;
			}
			$owner = $id === $campaign->id ? $campaign : $this->campaigns->get( $id );
			if ( null === $owner ) {
				continue;
			}

			return array(
				'campaign_id' => $owner->id,
				'ref'         => $owner->ref(),
				'title'       => $owner->title,
				'url'         => Url::admin(
					'eorb-campaigns',
					array(
						'campaign' => $owner->id,
						'tab'      => 'brief',
					)
				),
			);
		}

		return null;
	}

	/**
	 * What a campaign template keeps of the brief (`node.brief`, R204): the request a later
	 * `save()` takes.
	 *
	 * @param CampaignBrief $brief The brief.
	 * @return array<string, mixed>
	 */
	public static function template_payload( CampaignBrief $brief ): array {
		if ( CampaignBrief::KIND_STRUCTURED === $brief->kind ) {
			return array(
				'kind'         => CampaignBrief::KIND_STRUCTURED,
				'template_key' => $brief->template_key,
				'sections'     => $brief->sections,
				'links'        => $brief->links,
			);
		}
		if ( null !== $brief->document_attachment_id ) {
			return array(
				'kind'                   => CampaignBrief::KIND_DOCUMENT,
				'document_attachment_id' => $brief->document_attachment_id,
			);
		}

		return array(
			'kind'          => CampaignBrief::KIND_DOCUMENT,
			'document_html' => $brief->document_html,
		);
	}

	/**
	 * Check a request and turn it into row values.
	 *
	 * @param array<string, mixed> $input    Request.
	 * @param CampaignBrief|null   $existing The brief now.
	 * @phpstan-return BriefData
	 * @throws RestError 400, 413 or 415.
	 */
	private function clean( array $input, ?CampaignBrief $existing ): array {
		$kind = $input['kind'] ?? null;
		if ( CampaignBrief::KIND_STRUCTURED === $kind ) {
			return $this->clean_structured( $input, $existing );
		}
		if ( CampaignBrief::KIND_DOCUMENT !== $kind ) {
			self::fail( array( 'kind' => __( 'Choose a template, write the brief or upload a document.', 'editorialorbit' ) ) );
		}

		if ( isset( $input['document_attachment_id'] ) && null !== $input['document_attachment_id'] && '' !== $input['document_attachment_id'] ) {
			return $this->clean_upload( $input['document_attachment_id'] );
		}

		$raw  = isset( $input['document_html'] ) && is_string( $input['document_html'] ) ? $input['document_html'] : '';
		$html = trim( wp_kses( $raw, self::written_tags() ) );
		$text = trim( html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( '' === $text ) {
			self::fail( array( 'document_html' => __( 'Write the brief.', 'editorialorbit' ) ) );
		}
		if ( mb_strlen( $text ) > self::MAX_TEXT ) {
			/* translators: %s: maximum number of characters. */
			self::fail( array( 'document_html' => sprintf( __( 'Keep it under %s characters.', 'editorialorbit' ), number_format_i18n( self::MAX_TEXT ) ) ) );
		}

		return array(
			'kind'                   => CampaignBrief::KIND_DOCUMENT,
			'template_key'           => '',
			'sections'               => array(),
			'links'                  => array(),
			'document_attachment_id' => null,
			'document_html'          => $html,
		);
	}

	/**
	 * A brief from a template.
	 *
	 * @param array<string, mixed> $input    Request.
	 * @param CampaignBrief|null   $existing The brief now.
	 * @phpstan-return BriefData
	 * @throws RestError 400.
	 */
	private function clean_structured( array $input, ?CampaignBrief $existing ): array {
		$errors = array();

		$key = isset( $input['template_key'] ) && is_string( $input['template_key'] ) && '' !== $input['template_key']
			? $input['template_key']
			: ( null !== $existing && CampaignBrief::KIND_STRUCTURED === $existing->kind && '' !== $existing->template_key ? $existing->template_key : BriefTemplates::STANDARD );

		$template = null;
		foreach ( $this->templates() as $item ) {
			if ( $item['key'] === $key ) {
				$template = $item;
			}
		}
		if ( null === $template ) {
			self::fail( array( 'template_key' => __( 'Choose a campaign brief template.', 'editorialorbit' ) ) );
		}

		$sections = array();
		$raw      = $input['sections'] ?? array();
		if ( ! is_array( $raw ) ) {
			$errors['sections'] = __( 'Sections must be an object.', 'editorialorbit' );
			$raw                = array();
		}
		foreach ( $raw as $section => $value ) {
			if ( ! is_string( $section ) || 1 !== preg_match( '/^[a-z0-9_]{1,64}$/', $section ) || BriefTemplates::LINKS === $section ) {
				continue;
			}
			if ( BriefTemplates::WORD_COUNT === $section ) {
				if ( null === $value || '' === $value ) {
					continue;
				}
				if ( ! is_numeric( $value ) || (int) $value != $value || (int) $value < 0 || (int) $value > self::MAX_WORD_COUNT ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- "1200" and 1200 are the same number.
					$errors[ 'sections.' . $section ] = __( 'Enter a whole number of words.', 'editorialorbit' );
					continue;
				}
				$sections[ $section ] = (int) $value;
				continue;
			}
			if ( ! is_string( $value ) ) {
				$errors[ 'sections.' . $section ] = __( 'Enter text.', 'editorialorbit' );
				continue;
			}
			$text = trim( sanitize_textarea_field( $value ) );
			if ( mb_strlen( $text ) > self::MAX_TEXT ) {
				/* translators: %s: maximum number of characters. */
				$errors[ 'sections.' . $section ] = sprintf( __( 'Keep it under %s characters.', 'editorialorbit' ), number_format_i18n( self::MAX_TEXT ) );
				continue;
			}
			if ( '' !== $text ) {
				$sections[ $section ] = $text;
			}
		}
		if ( ! isset( $sections[ BriefTemplates::OBJECTIVE ] ) && ! isset( $errors[ 'sections.' . BriefTemplates::OBJECTIVE ] ) ) {
			$errors[ 'sections.' . BriefTemplates::OBJECTIVE ] = __( 'Add the objective.', 'editorialorbit' );
		}

		$links = self::clean_links( $input['links'] ?? null, $errors );

		if ( array() !== $errors ) {
			self::fail( $errors );
		}

		return array(
			'kind'                   => CampaignBrief::KIND_STRUCTURED,
			'template_key'           => $template['key'],
			'sections'               => $sections,
			'links'                  => $links,
			'document_attachment_id' => null,
			'document_html'          => '',
		);
	}

	/**
	 * An uploaded PDF or DOCX.
	 *
	 * @param mixed $raw Attachment ID.
	 * @phpstan-return BriefData
	 * @throws RestError 400, 413 or 415.
	 */
	private function clean_upload( $raw ): array {
		$id   = is_numeric( $raw ) ? (int) $raw : 0;
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post instanceof WP_Post || 'attachment' !== $post->post_type || ! current_user_can( 'read_post', $id ) ) {
			self::fail( array( 'document_attachment_id' => __( 'Choose a file that exists.', 'editorialorbit' ) ) );
		}

		if ( ! in_array( (string) $post->post_mime_type, self::MIME_TYPES, true ) ) {
			throw new RestError( 'eorb_file_type', self::file_message(), 415 );
		}

		$path = get_attached_file( $id );
		$size = is_string( $path ) && is_file( $path ) ? (int) filesize( $path ) : 0;
		if ( $size > wp_max_upload_size() ) {
			throw new RestError( 'eorb_file_too_large', self::file_message(), 413 );
		}

		$is_docx = self::MIME_TYPES[1] === $post->post_mime_type;

		return array(
			'kind'                   => CampaignBrief::KIND_DOCUMENT,
			'template_key'           => '',
			'sections'               => array(),
			'links'                  => array(),
			'document_attachment_id' => $id,
			'document_html'          => $is_docx && is_string( $path ) ? $this->docx->to_html( $path ) : '',
		);
	}

	/**
	 * Why an uploaded Word document has no text here: a PHP extension this server doesn't have.
	 *
	 * @param CampaignBrief $brief The brief.
	 */
	private function document_note( CampaignBrief $brief ): ?string {
		$is_docx = get_post_mime_type( (int) $brief->document_attachment_id ) === self::MIME_TYPES[1];
		if ( 'upload' !== $brief->source() || '' !== $brief->document_html || ! $is_docx ) {
			return null;
		}

		return $this->docx->unavailable_message();
	}

	/**
	 * "This file can't be used as a brief. Upload a PDF or DOCX under 20 MB." (SCR-PLAN-08).
	 */
	public static function file_message(): string {
		return sprintf(
			/* translators: %s: the site's upload size, e.g. "20 MB". */
			__( 'This file can\'t be used as a brief. Upload a PDF or DOCX under %s.', 'editorialorbit' ),
			size_format( wp_max_upload_size() )
		);
	}

	/**
	 * Reference links, as for task briefs (BriefService::clean_links()).
	 *
	 * @param mixed                 $raw    Links.
	 * @param array<string, string> $errors Errors so far.
	 * @return list<array{url: string, label: string}>
	 */
	private static function clean_links( $raw, array &$errors ): array {
		if ( null === $raw ) {
			return array();
		}
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) ) {
			$errors['links'] = __( 'Links must be a list.', 'editorialorbit' );
			return array();
		}
		if ( count( $raw ) > self::MAX_LINKS ) {
			/* translators: %d: maximum number of links. */
			$errors['links'] = sprintf( __( 'Add up to %d links.', 'editorialorbit' ), self::MAX_LINKS );
			return array();
		}

		$links = array();
		foreach ( $raw as $index => $link ) {
			$url    = is_array( $link ) && isset( $link['url'] ) && is_string( $link['url'] ) ? trim( $link['url'] ) : '';
			$label  = is_array( $link ) && isset( $link['label'] ) && is_string( $link['label'] ) ? trim( sanitize_text_field( $link['label'] ) ) : '';
			$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
			$host   = (string) wp_parse_url( $url, PHP_URL_HOST );
			if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === $host || esc_url_raw( $url, array( 'http', 'https' ) ) !== $url ) {
				$errors[ 'links.' . $index . '.url' ] = __( 'Enter a valid URL.', 'editorialorbit' );
				continue;
			}
			if ( mb_strlen( $label ) > self::MAX_LABEL ) {
				/* translators: %d: maximum number of characters. */
				$errors[ 'links.' . $index . '.label' ] = sprintf( __( 'Keep it under %d characters.', 'editorialorbit' ), self::MAX_LABEL );
				continue;
			}
			$links[] = array(
				'url'   => $url,
				'label' => $label,
			);
		}

		return $links;
	}

	/**
	 * The tags a written brief keeps: headings, paragraphs, lists, links and emphasis.
	 *
	 * @return array<string, array<string, bool>>
	 */
	private static function written_tags(): array {
		$plain = array();

		return array(
			'h2'         => $plain,
			'h3'         => $plain,
			'h4'         => $plain,
			'p'          => $plain,
			'br'         => $plain,
			'ul'         => $plain,
			'ol'         => $plain,
			'li'         => $plain,
			'strong'     => $plain,
			'b'          => $plain,
			'em'         => $plain,
			'i'          => $plain,
			'blockquote' => $plain,
			'a'          => array(
				'href'   => true,
				'target' => true,
				'rel'    => true,
			),
		);
	}

	/**
	 * Whether new row values equal the brief's.
	 *
	 * @param CampaignBrief $brief The brief now.
	 * @param array         $data  New values.
	 * @phpstan-param BriefData $data
	 */
	private static function same( CampaignBrief $brief, array $data ): bool {
		return $brief->kind === $data['kind']
			&& $brief->template_key === $data['template_key']
			&& $brief->sections === $data['sections']
			&& $brief->links === $data['links']
			&& $brief->document_attachment_id === $data['document_attachment_id']
			&& $brief->document_html === $data['document_html'];
	}

	/**
	 * The uploaded file: `{attachment_id, mime, url, filename, title, size}`; null when it was
	 * deleted from the Media Library.
	 *
	 * @param int $id Attachment.
	 * @return array<string, mixed>|null
	 */
	private static function document( int $id ): ?array {
		$post = get_post( $id );
		if ( ! $post instanceof WP_Post || 'attachment' !== $post->post_type ) {
			return null;
		}
		$path = get_attached_file( $id );

		return array(
			'attachment_id' => $id,
			'mime'          => (string) $post->post_mime_type,
			'url'           => (string) wp_get_attachment_url( $id ),
			'filename'      => self::filename( $id ),
			'title'         => get_the_title( $post ),
			'size'          => is_string( $path ) && is_file( $path ) ? (int) filesize( $path ) : 0,
		);
	}

	/**
	 * File name of an attachment.
	 *
	 * @param int $id Attachment.
	 */
	private static function filename( int $id ): string {
		$path = get_attached_file( $id );

		return is_string( $path ) && '' !== $path ? wp_basename( $path ) : '';
	}

	/**
	 * `{id, name, avatar}`, or null.
	 *
	 * @param int $user_id User.
	 * @return array{id: int, name: string, avatar: string}|null
	 */
	private static function person( int $user_id ): ?array {
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;
		if ( ! $user instanceof WP_User ) {
			return null;
		}

		return array(
			'id'     => $user->ID,
			'name'   => $user->display_name,
			'avatar' => (string) get_avatar_url( $user->ID ),
		);
	}

	/**
	 * Throw `400 rest_invalid_param`.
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
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

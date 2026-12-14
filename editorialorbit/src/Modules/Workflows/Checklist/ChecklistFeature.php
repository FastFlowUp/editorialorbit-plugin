<?php
/**
 * Checklist gates (EO-WF-015, M1-T45): the built-in rules, the "before publish" part of the
 * publish gate and advisory logging on publish.
 *
 * @package EditorialOrbit\Pro
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Workflows\Checklist;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Core\Labels\LabelTypeRegistry;
use EditorialOrbit\Modules\Plan\Tasks\TaskRepository;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistRegistry;
use EditorialOrbit\Modules\Workflows\Checklist\ChecklistService;
use EditorialOrbit\Modules\Workflows\Gate\GateResult;
use EditorialOrbit\Core\Fields\FieldRepository;
use EditorialOrbit\Modules\Workflows\Checklist\Rules\BriefAttachedRule;
use EditorialOrbit\Modules\Workflows\Checklist\Rules\ExcerptRule;
use EditorialOrbit\Modules\Workflows\Checklist\Rules\FeaturedImageAltRule;
use EditorialOrbit\Modules\Workflows\Checklist\Rules\FeaturedImageRule;
use EditorialOrbit\Modules\Workflows\Checklist\Rules\FocusKeywordRule;
use EditorialOrbit\Modules\Workflows\Checklist\Rules\ImageAltRule;
use EditorialOrbit\Modules\Workflows\Checklist\Rules\RequiredFieldsRule;
use EditorialOrbit\Modules\Workflows\Checklist\Rules\RequiredLabelsRule;
use EditorialOrbit\Modules\Workflows\Checklist\Rules\GeoScoreRule;
use EditorialOrbit\Modules\Workflows\Checklist\Rules\SeoScoreRule;
use EditorialOrbit\Modules\Workflows\Checklist\Rules\WordCountRule;
use Throwable;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Part of MultiStepExtension. The free plugin owns the contract (ChecklistRule,
 * ChecklistRegistry, ChecklistService) and refuses an approval while a blocking "before
 * approval" rule fails; this feature supplies the rules and closes the publish gate while a
 * blocking "before publish" rule fails (`checklist:<rule>`, TC-WF-015c). A valid override
 * (R19) skips the checklist like it skips the approval.
 *
 * Its boot() only adds hooks; services are resolved when the hooks run.
 */
final class ChecklistFeature {

	/**
	 * The built-in rules, in the builder's order.
	 *
	 * @var array<string, class-string>
	 */
	public const RULES = array(
		'featured_image'     => FeaturedImageRule::class,
		'featured_image_alt' => FeaturedImageAltRule::class,
		'alt_text'           => ImageAltRule::class,
		'excerpt'            => ExcerptRule::class,
		'word_count'         => WordCountRule::class,
		'required_labels'    => RequiredLabelsRule::class,
		'required_fields'    => RequiredFieldsRule::class,
		'brief_attached'     => BriefAttachedRule::class,
		'focus_keyword'      => FocusKeywordRule::class,
		'seo_score'          => SeoScoreRule::class,
		'geo_score'          => GeoScoreRule::class,
	);

	/**
	 * The plugin container.
	 *
	 * @var Container|null
	 */
	private ?Container $container = null;

	/**
	 * Keep the container.
	 *
	 * @param Container $container The plugin container.
	 */
	public function register( Container $container ): void {
		$this->container = $container;
	}

	/**
	 * Hook the rules, the gate and advisory logging.
	 */
	public function boot(): void {
		add_filter( 'eorb_checklist_rules', array( $this, 'rules' ) );
		add_filter( 'eorb_gate_check', array( $this, 'gate_check' ), 10, 4 );
		add_action( 'eorb_gate_passed', array( $this, 'gate_passed' ), 10, 3 );
	}

	/**
	 * `eorb_checklist_rules`: add the built-in rules.
	 *
	 * @param mixed $rules Key => class name.
	 * @return mixed
	 */
	public function rules( $rules ) {
		return ( is_array( $rules ) ? $rules : array() ) + self::RULES;
	}

	/**
	 * `eorb_gate_check`: a failing blocking "before publish" rule closes the gate.
	 *
	 * @param mixed $result  GateResult so far.
	 * @param mixed $post    The post.
	 * @param mixed $user_id Acting user.
	 * @param mixed $path    Path.
	 * @return mixed
	 */
	public function gate_check( $result, $post = null, $user_id = 0, $path = '' ) {
		unset( $user_id, $path );
		if ( ! $result instanceof GateResult || ! $result->applies || null !== $result->override || ! $post instanceof WP_Post || $post->ID <= 0 ) {
			return $result;
		}

		foreach ( $this->failing( $post, ChecklistRegistry::BLOCKING ) as $failed ) {
			$result = $result->with_reason( 'checklist:' . (string) $failed['rule'], (string) $failed['label'] );
		}

		return $result;
	}

	/**
	 * `eorb_gate_passed`: log failing advisory "before publish" rules (TC-WF-015d).
	 *
	 * @param mixed $post    The post.
	 * @param mixed $user_id Acting user.
	 * @param mixed $path    Path.
	 */
	public function gate_passed( $post, $user_id = 0, $path = '' ): void {
		unset( $user_id, $path );
		if ( ! $post instanceof WP_Post || $post->ID <= 0 ) {
			return;
		}

		$task = $this->container()->get( TaskRepository::class )->find_by_post( $post->ID );
		if ( null !== $task ) {
			$this->container()->get( ChecklistService::class )->log_advisory( $task, $this->failing( $post, ChecklistRegistry::ADVISORY ), 'publish' );
		}
	}

	/**
	 * Failing "before publish" results of one mode for a post's task.
	 *
	 * @param WP_Post $post Post.
	 * @param string  $mode `blocking` or `advisory`.
	 * @return list<array<string, mixed>>
	 */
	private function failing( WP_Post $post, string $mode ): array {
		$container = $this->container();
		if ( ! $container->has( ChecklistService::class ) ) {
			return array();
		}
		$task = $container->get( TaskRepository::class )->find_by_post( $post->ID );
		if ( null === $task ) {
			return array();
		}

		return ChecklistRegistry::failing( $container->get( ChecklistService::class )->check( $task, ChecklistRegistry::BEFORE_PUBLISH ), $mode );
	}

	/**
	 * What the builder needs: the rules, label types and custom fields.
	 *
	 * @return array{rules: list<array<string, mixed>>, labelTypes: list<array{slug: string, name: string}>, fields: list<array{key: string, label: string}>, max: int}
	 */
	public static function builder_data(): array {
		$container = \EditorialOrbit\Plugin::instance()->container();
		$rules     = $container->has( ChecklistRegistry::class ) ? $container->get( ChecklistRegistry::class )->catalogue() : array();

		$types = array();
		foreach ( self::label_type_names() as $slug => $name ) {
			$types[] = array(
				'slug' => $slug,
				'name' => $name,
			);
		}
		$fields = array();
		foreach ( self::field_names() as $key => $label ) {
			$fields[] = array(
				'key'   => $key,
				'label' => $label,
			);
		}

		return array(
			'rules'      => $rules,
			'labelTypes' => $types,
			'fields'     => $fields,
			'max'        => ChecklistRegistry::MAX_RULES,
		);
	}

	/**
	 * Label types: slug → name.
	 *
	 * @return array<string, string>
	 */
	public static function label_type_names(): array {
		$container = \EditorialOrbit\Plugin::instance()->container();
		if ( ! $container->has( LabelTypeRegistry::class ) ) {
			return array();
		}

		$names = array();
		try {
			foreach ( $container->get( LabelTypeRegistry::class )->all() as $type ) {
				$names[ $type->slug ] = $type->name;
			}
		} catch ( Throwable $error ) {
			unset( $error ); // No table yet.
		}

		return $names;
	}

	/**
	 * Active custom fields: key → label.
	 *
	 * @return array<string, string>
	 */
	public static function field_names(): array {
		$container = \EditorialOrbit\Plugin::instance()->container();
		if ( ! $container->has( FieldRepository::class ) ) {
			return array();
		}

		$names = array();
		try {
			foreach ( $container->get( FieldRepository::class )->all() as $field ) {
				if ( $field->is_active ) {
					$names[ $field->key ] = $field->label;
				}
			}
		} catch ( Throwable $error ) {
			unset( $error );
		}

		return $names;
	}

	/**
	 * The container.
	 */
	private function container(): Container {
		if ( null === $this->container ) {
			$this->container = \EditorialOrbit\Plugin::instance()->container();
		}

		return $this->container;
	}
}

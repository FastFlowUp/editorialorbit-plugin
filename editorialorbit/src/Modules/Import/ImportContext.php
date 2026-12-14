<?php
/**
 * What every importer needs during a run.
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Modules\Import;

use EditorialOrbit\Core\Container;
use EditorialOrbit\Modules\Import\Bundle\Bundle;
use RuntimeException;
use WP_User;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- messages go to the report and REST JSON; screens escape them where they show them.

/**
 * The run, its bundle, the ID map, the report, services from the container and the user map
 * (users matched by email only, never created: IMP rule 5).
 */
final class ImportContext {

	/**
	 * Source user ID => WordPress user ID (null = no match).
	 *
	 * @var array<string, int|null>|null
	 */
	private ?array $users = null;

	/**
	 * Source user ID => name.
	 *
	 * @var array<string, string>
	 */
	private array $user_names = array();

	/**
	 * Build the context.
	 *
	 * @param ImportRun    $run       The run.
	 * @param Bundle       $bundle    The unpacked bundle.
	 * @param IdMap        $map       ID map.
	 * @param ImportReport $report    Report.
	 * @param Container    $container Services.
	 */
	public function __construct(
		public readonly ImportRun $run,
		public readonly Bundle $bundle,
		public readonly IdMap $map,
		public readonly ImportReport $report,
		private Container $container
	) {
	}

	/**
	 * Source platform.
	 */
	public function platform(): string {
		return $this->bundle->platform();
	}

	/**
	 * Test run.
	 */
	public function dry_run(): bool {
		return $this->run->dry_run;
	}

	/**
	 * Source wins over local edits.
	 */
	public function overwrite(): bool {
		return $this->run->overwrite;
	}

	/**
	 * The user the import runs as.
	 */
	public function run_as(): int {
		return $this->run->run_as_user_id;
	}

	/**
	 * A service.
	 *
	 * @template T of object
	 * @phpstan-param class-string<T> $id
	 * @param string $id Class (class-string<T>).
	 * @return T
	 * @throws RuntimeException When the service isn't there (its module is off).
	 */
	public function get( string $id ) {
		if ( ! $this->container->has( $id ) ) {
			throw new RuntimeException( esc_html( sprintf( 'Service %s is not available.', $id ) ) );
		}

		return $this->container->get( $id );
	}

	/**
	 * Whether a service is there.
	 *
	 * @param string $id Class.
	 */
	public function has( string $id ): bool {
		return $this->container->has( $id );
	}

	/**
	 * The local ID of an imported record.
	 *
	 * @param string          $entity    Map entity.
	 * @param string|int|null $source_id Source ID.
	 */
	public function local( string $entity, $source_id ): ?int {
		if ( null === $source_id || '' === $source_id ) {
			return null;
		}

		return $this->map->local_id( $this->platform(), $entity, (string) $source_id );
	}

	/**
	 * The WordPress user of a source user (matched by email), or null.
	 *
	 * @param string|null $source_id Source user ID.
	 */
	public function user( ?string $source_id ): ?int {
		if ( null === $source_id || '' === $source_id ) {
			return null;
		}

		return $this->users()[ $source_id ] ?? null;
	}

	/**
	 * The source name of a user ("Imported user: name" when unmatched).
	 *
	 * @param string|null $source_id Source user ID.
	 * @param string|null $fallback  Name from the record.
	 */
	public function user_label( ?string $source_id, ?string $fallback = null ): ?string {
		$this->users();
		$name = null !== $source_id && isset( $this->user_names[ $source_id ] ) ? $this->user_names[ $source_id ] : (string) $fallback;
		if ( '' === trim( $name ) ) {
			return null;
		}

		/* translators: %s: person's name in the source system. */
		return mb_substr( sprintf( __( 'Imported user: %s', 'editorialorbit' ), $name ), 0, 191 );
	}

	/**
	 * Source user ID => WordPress user ID.
	 *
	 * @return array<string, int|null>
	 */
	public function users(): array {
		if ( null === $this->users ) {
			$this->users = array();
			foreach ( $this->bundle->records( 'users' ) as $record ) {
				$id    = (string) ( $record['source_id'] ?? '' );
				$email = is_string( $record['email'] ?? null ) ? strtolower( trim( $record['email'] ) ) : '';
				$user  = '' === $email ? false : get_user_by( 'email', $email );

				$this->users[ $id ]      = $user instanceof WP_User ? (int) $user->ID : null;
				$this->user_names[ $id ] = is_string( $record['name'] ?? null ) ? $record['name'] : $email;
			}
		}

		return $this->users;
	}

	/**
	 * The author for new records: the mapped user, else the user the import runs as (IMP rule 3).
	 *
	 * @param string|null $source_id Source user ID.
	 */
	public function author( ?string $source_id ): int {
		return $this->user( $source_id ) ?? $this->run_as();
	}
}

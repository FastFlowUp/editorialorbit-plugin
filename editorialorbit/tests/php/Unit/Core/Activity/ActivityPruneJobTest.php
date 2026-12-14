<?php
/**
 * `eorb_activity_prune` with a fake repository (R137).
 *
 * @package EditorialOrbit\Tests
 */

declare(strict_types=1);

namespace EditorialOrbit\Tests\Unit\Core\Activity;

use EditorialOrbit\Core\Activity\ActivityPruneJob;
use EditorialOrbit\Core\Activity\ActivityRepository;
use EditorialOrbit\Core\Activity\ActivityRetention;
use EditorialOrbit\Tests\Unit\TestCase;
use InvalidArgumentException;

/**
 * Only entries older than the chosen period go, in batches; Forever deletes nothing.
 */
final class ActivityPruneJobTest extends TestCase {

	private const NOW = 1796083200; // 2026-12-01 00:00:00 UTC.

	protected function set_up(): void {
		parent::set_up();

		defined( 'DAY_IN_SECONDS' ) || define( 'DAY_IN_SECONDS', 86400 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress core constant.
	}

	/**
	 * One year deletes only entries written more than 365 days ago.
	 *
	 * @covers TC-CORE-007g
	 */
	public function test_one_year_deletes_only_entries_older_than_a_year(): void {
		$repository = new FakePruneRepository(
			array(
				1 => $this->days_ago( 400 ),
				2 => $this->days_ago( 366 ),
				3 => $this->days_ago( 364 ),
				4 => $this->days_ago( 1 ),
			)
		);

		$deleted = ( new ActivityPruneJob( $repository, static fn(): int => 365 ) )->run( array(), self::NOW );

		$this->assertSame( 2, $deleted );
		$this->assertSame( array( 3, 4 ), array_keys( $repository->rows ) );
		$this->assertSame( array( gmdate( 'Y-m-d H:i:s', self::NOW - 365 * 86400 ) ), array_unique( $repository->cutoffs ) );
	}

	/**
	 * Two years keeps a 400-day-old entry.
	 *
	 * @covers TC-CORE-007g
	 */
	public function test_two_years_keeps_entries_younger_than_two_years(): void {
		$repository = new FakePruneRepository(
			array(
				1 => $this->days_ago( 800 ),
				2 => $this->days_ago( 400 ),
			)
		);

		$deleted = ( new ActivityPruneJob( $repository, static fn(): int => 730 ) )->run( array(), self::NOW );

		$this->assertSame( 1, $deleted );
		$this->assertSame( array( 2 ), array_keys( $repository->rows ) );
	}

	/**
	 * Forever never touches the table.
	 *
	 * @covers TC-CORE-007h
	 */
	public function test_forever_deletes_nothing(): void {
		$repository = new FakePruneRepository( array( 1 => $this->days_ago( 5000 ) ) );

		$deleted = ( new ActivityPruneJob( $repository, static fn(): int => ActivityRetention::FOREVER ) )->run( array(), self::NOW );

		$this->assertSame( 0, $deleted );
		$this->assertSame( array(), $repository->cutoffs );
		$this->assertCount( 1, $repository->rows );
	}

	/**
	 * A stored value that isn't a choice reads as Forever.
	 *
	 * @covers TC-CORE-007h
	 */
	public function test_an_unknown_period_reads_as_forever(): void {
		$repository = new FakePruneRepository( array( 1 => $this->days_ago( 5000 ) ) );

		$deleted = ( new ActivityPruneJob( $repository, static fn(): int => 30 ) )->run( array(), self::NOW );

		$this->assertSame( 0, $deleted );
		$this->assertSame( array(), $repository->cutoffs );
	}

	/**
	 * Old entries go in batches of 1,000 until a short batch.
	 *
	 * @covers TC-CORE-007g
	 */
	public function test_old_entries_go_in_batches(): void {
		$rows = array();
		for ( $id = 1; $id <= 2500; $id++ ) {
			$rows[ $id ] = $this->days_ago( 800 );
		}
		$repository = new FakePruneRepository( $rows );

		$deleted = ( new ActivityPruneJob( $repository, static fn(): int => 365 ) )->run( array(), self::NOW );

		$this->assertSame( 2500, $deleted );
		$this->assertCount( 3, $repository->cutoffs );
		$this->assertSame( array(), $repository->rows );
	}

	/**
	 * The setting accepts 0, 365 and 730 only.
	 */
	public function test_the_setting_accepts_forever_one_year_and_two_years_only(): void {
		\Brain\Monkey\Functions\when( '__' )->returnArg();

		$this->assertSame( 0, ActivityRetention::validate( 0 ) );
		$this->assertSame( 365, ActivityRetention::validate( '365' ) );
		$this->assertSame( 730, ActivityRetention::validate( 730 ) );
		$this->assertSame( ActivityRetention::FOREVER, ActivityRetention::normalize( 'soon' ) );

		$this->expectException( InvalidArgumentException::class );
		ActivityRetention::validate( 90 );
	}

	/**
	 * UTC datetime some days before NOW.
	 *
	 * @param int $days Days.
	 */
	private function days_ago( int $days ): string {
		return gmdate( 'Y-m-d H:i:s', self::NOW - $days * 86400 );
	}
}

/**
 * In-memory activity rows: id => created_at.
 */
final class FakePruneRepository extends ActivityRepository {

	/**
	 * Rows left.
	 *
	 * @var array<int, string>
	 */
	public array $rows;

	/**
	 * Cut-off of each batch call.
	 *
	 * @var list<string>
	 */
	public array $cutoffs = array();

	/**
	 * Build it.
	 *
	 * @param array<int, string> $rows id => created_at.
	 */
	public function __construct( array $rows ) {
		$this->rows = $rows;
	}

	public function delete_older_than( string $before, int $limit ): int {
		$this->cutoffs[] = $before;
		$deleted         = 0;

		foreach ( $this->rows as $id => $created_at ) {
			if ( $deleted >= $limit ) {
				break;
			}
			if ( $created_at < $before ) {
				unset( $this->rows[ $id ] );
				++$deleted;
			}
		}

		return $deleted;
	}
}

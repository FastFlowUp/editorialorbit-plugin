<?php
/**
 * An export type whose header row depends on the request (chart CSVs, the report builder).
 *
 * @package EditorialOrbit
 */

declare(strict_types=1);

namespace EditorialOrbit\Core\Exports;

defined( 'ABSPATH' ) || exit;

/**
 * The job asks columns_for() instead of columns() for the header row (R481).
 */
interface ParamColumns {

	/**
	 * The header row for these parameters.
	 *
	 * @param array<string, mixed> $params The stored export parameters.
	 * @return list<string>
	 */
	public function columns_for( array $params ): array;
}

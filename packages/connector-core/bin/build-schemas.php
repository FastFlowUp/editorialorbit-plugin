<?php
/**
 * Regenerates src/Schema/Documents.php from schemas/v1/*.json.
 *
 * Strauss copies only PHP autoload paths into each plugin's vendor-prefixed/ folder, so the
 * JSON Schemas ship inside a generated class. The JSON files stay the source of truth (the main
 * site, the docs and the contract tests read them); DocumentsTest fails when the class is stale.
 *
 *   php bin/build-schemas.php
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

$editorialorbit_root  = dirname( __DIR__ );
$editorialorbit_files = glob( $editorialorbit_root . '/schemas/v1/*.json' );
sort( $editorialorbit_files );

$editorialorbit_entries = '';
$editorialorbit_width   = max( array_map( static fn( string $f ): int => strlen( basename( $f, '.json' ) ) + 2, $editorialorbit_files ) );
foreach ( $editorialorbit_files as $editorialorbit_file ) {
	$editorialorbit_json = json_decode( (string) file_get_contents( $editorialorbit_file ), true, 512, JSON_THROW_ON_ERROR );
	$editorialorbit_min  = json_encode( $editorialorbit_json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
	$editorialorbit_name = basename( $editorialorbit_file, '.json' );

	$editorialorbit_entries .= "\t\t\t" . str_pad( var_export( $editorialorbit_name, true ), $editorialorbit_width ) . ' => ' . var_export( $editorialorbit_min, true ) . ",\n";
}

$editorialorbit_php = <<<PHP
<?php
/**
 * The JSON Schemas of protocol v1, generated from schemas/v1/*.json by bin/build-schemas.php.
 * Don't edit by hand.
 *
 * @package EditorialOrbit\ConnectorCore
 */

declare(strict_types=1);

namespace EditorialOrbit\ConnectorCore\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Minified schema JSON by name (file name without `.json`).
 */
final class Documents {

	/**
	 * Every schema.
	 *
	 * @return array<string, string>
	 */
	public static function all(): array {
		return array(
{$editorialorbit_entries}		);
	}
}

PHP;

file_put_contents( $editorialorbit_root . '/src/Schema/Documents.php', $editorialorbit_php );
echo 'Wrote ' . count( $editorialorbit_files ) . " schemas.\n";

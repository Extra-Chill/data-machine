<?php
/**
 * Command-level smoke test for processed-items clear --dry-run.
 *
 * @package DataMachine\Tests
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile,Universal.Files.SeparateFunctionsFromOO,Generic.CodeAnalysis.UnusedFunctionParameter -- Keep the standalone WordPress test doubles together.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped,WordPress.WP.GlobalVariablesOverride.Prohibited -- Stub the database global and report failures to the CLI only.

use DataMachine\Cli\Commands\ProcessedItemsCommand;

require_once __DIR__ . '/../vendor/autoload.php';

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );

class WP_CLI_Command {}

class WP_CLI {
	public static array $messages = array();

	public static function log( string $message ): void {
		self::$messages[] = $message;
	}

	public static function error( string $message ): void {
		throw new RuntimeException( $message );
	}

	public static function confirm( string $message ): void {
		throw new RuntimeException( 'Dry run prompted for confirmation: ' . $message );
	}
}

// Keep the real clear ability callable on main without booting the abilities API.
function doing_action( string $hook ): bool {
	return false;
}

function did_action( string $hook ): int {
	return 0;
}

function add_action( string $hook, callable $callback ): void {}

class ProcessedItemsClearSmokeDatabase {
	public string $prefix = 'wp_';

	/** Processed flow_step_ids (`{pipeline_step_id}_{flow_id}`). */
	private array $flow_step_ids = array( 'ps1_858', 'ps2_858', 'ps1_859', 'ps1_58' );

	public function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}

	public function prepare( string $sql, ...$values ): array {
		return array( $sql, $values );
	}

	public function get_results( array $query, string $output ): array {
		[ $sql, $values ] = $query;
		if ( 'SELECT * FROM %i WHERE pipeline_id = %d ORDER BY flow_id ASC' !== $sql || 'wp_datamachine_flows' !== $values[0] ) {
			throw new RuntimeException( 'Unexpected flow lookup.' );
		}

		$ids = match ( $values[1] ) {
			12 => array( 858, 859 ),
			5 => array( 58 ),
			99 => array(),
			default => throw new RuntimeException( 'Unexpected pipeline.' ),
		};

		return array_map(
			static fn ( int $id ): array => array(
				'flow_id'           => $id,
				'flow_config'       => '{}',
				'scheduling_config' => '{}',
			),
			$ids
		);
	}

	public function get_var( array $query ): int {
		[ $sql, $values ] = $query;
		if ( 'wp_datamachine_processed_items' !== array_shift( $values ) ) {
			throw new RuntimeException( 'Unexpected count table.' );
		}

		if ( preg_match( '/^SELECT COUNT\(\*\) FROM %i WHERE \(?flow_step_id LIKE %s( OR flow_step_id LIKE %s)*\)?$/', rtrim( $sql ) ) ) {
			return count( array_filter( $this->flow_step_ids, fn ( string $id ): bool => (bool) array_filter( $values, fn ( string $pattern ): bool => self::mysql_like( $id, $pattern ) ) ) );
		}

		return match ( array( rtrim( $sql ), $values ) ) {
			array( 'SELECT COUNT(*) FROM %i WHERE source_type = %s', array( 'rss' ) ) => 4,
			array( 'SELECT COUNT(*) FROM %i WHERE processed_timestamp >= %s AND processed_timestamp <= %s', array( '2025-01-01', '2025-02-01' ) ) => 5,
			array( 'SELECT COUNT(*) FROM %i', array() ) => 6,
			array( 'SELECT COUNT(*) FROM %i WHERE 1 = 0', array() ) => 0,
			default => throw new RuntimeException( 'Unexpected count scope: ' . $sql ),
		};
	}

	/** MySQL LIKE semantics: `%` any run, `_` one character, backslash escapes. */
	private static function mysql_like( string $value, string $pattern ): bool {
		$regex = preg_replace_callback(
			'/\\\\(.)|(%)|(_)|(.)/s',
			static fn ( array $m ): string => match ( true ) {
				'' !== $m[1] => preg_quote( $m[1], '/' ),
				isset( $m[2] ) && '' !== $m[2] => '.*',
				isset( $m[3] ) && '' !== $m[3] => '.',
				default => preg_quote( $m[4], '/' ),
			},
			$pattern
		);

		return 1 === preg_match( '/^' . $regex . '$/s', $value );
	}

	public function query( array $query ): never {
		throw new RuntimeException( 'Dry run attempted a write: ' . $query[0] );
	}
}

$wpdb    = new ProcessedItemsClearSmokeDatabase();
$command = new ProcessedItemsCommand();
$cases   = array(
	array( array( 'flow' => '858' ), 2 ),
	array( array( 'flow' => '58' ), 1 ),
	array( array( 'pipeline' => '12' ), 3 ),
	array( array( 'pipeline' => '5' ), 1 ),
	array( array( 'handler' => 'rss' ), 4 ),
	array(
		array(
			'after'  => '2025-01-01',
			'before' => '2025-02-01',
		),
		5,
	),
	array( array( 'all' => true ), 6 ),
	array( array( 'flow' => '999' ), 0 ),
	array( array( 'pipeline' => '99' ), 0 ),
);

foreach ( $cases as [ $scope, $count ] ) {
	foreach ( array( array( 'yes' => true ), array() ) as $confirmation ) {
		WP_CLI::$messages = array();
		$command->clear( array(), $scope + $confirmation + array( 'dry-run' => true ) );

		if ( 1 !== count( WP_CLI::$messages ) || ! str_starts_with( WP_CLI::$messages[0], "DRY RUN: Would delete {$count} processed items matching:" ) ) {
			throw new RuntimeException( 'Wrong dry-run preview for ' . implode( ', ', array_keys( $scope ) ) );
		}
	}
}

echo "Processed items clear dry-run smoke checks passed.\n";

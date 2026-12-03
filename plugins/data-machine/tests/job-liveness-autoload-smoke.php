<?php
/** Smoke test for the jobs liveness CLI adapter and diagnostics ability. */

define( 'ABSPATH', __DIR__ . '/' );

define( 'ARRAY_A', 'ARRAY_A' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );

class WP_CLI_Command {}

class WP_CLI {
	public static array $output = array();

	public static function print_value( array $value, array $options ): void {
		self::$output = $value;
	}
}

function __( string $message, string $domain ): string {
	return $message;
}

function apply_filters( string $hook, $value ) {
	return $value;
}

function doing_action( string $hook ): bool {
	return 'wp_abilities_api_init' === $hook;
}

function wp_register_ability( string $name, array $definition ): void {
	$GLOBALS['test_abilities'][ $name ] = $definition;
}

function wp_get_ability( string $name ): object {
	return new class( $GLOBALS['test_abilities'][ $name ]['execute_callback'] ) {
		public function __construct( private array $callback ) {}

		public function execute( array $input ): array {
			return ( $this->callback )( $input );
		}
	};
}

function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}

$wpdb = new class() {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public array $queries = array();
	public bool $fail_evidence = false;

	public function prepare( string $sql, ...$args ): array {
		return array( $sql, $args );
	}

	public function get_results( array $query, string $format ): array {
		$this->queries[] = $query;
		if ( str_contains( $query[0], 'COALESCE(extended_args, args)' ) ) {
			$this->last_error = $this->fail_evidence ? 'scheduler query failed' : '';
			return array();
		}
		$this->last_error = '';
		return array(
			array( 'job_id' => 10, 'status' => 'pending', 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'engine_data' => '{' ),
			array( 'job_id' => 11, 'status' => 'processing', 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'engine_data' => '{}' ),
		);
	}
};

require_once dirname( __DIR__ ) . '/vendor/composer/ClassLoader.php';

$loader = new Composer\Autoload\ClassLoader();
$loader->addPsr4( 'DataMachine\\', dirname( __DIR__ ) . '/inc/' );
$loader->register();

use DataMachine\Cli\Commands\JobsCommand;
use DataMachine\Core\Jobs\JobLiveness;

$failures = 0;

$assert = static function ( string $label, bool $condition ) use ( &$failures ): void {
	if ( $condition ) {
		echo "PASS: {$label}\n";
		return;
	}

	++$failures;
	echo "FAIL: {$label}\n";
};

$assert( 'classifier autoloads from its Core namespace', class_exists( JobLiveness::class ) );
new \DataMachine\Abilities\Job\JobDiagnosticsAbility();
( new JobsCommand() )->liveness( array(), array( 'flow' => '7', 'limit' => '2', 'overdue-minutes' => '15', 'format' => 'json' ) );
$result = WP_CLI::$output;
$assert( 'the CLI passes flow, limit and threshold to the registered ability', array( 'wp_datamachine_jobs', 7, 7, 2 ) === $wpdb->queries[0][1] && 15 === $result['overdue_minutes'] );
$assert( 'the active job query includes pending and processing rows', str_contains( $wpdb->queries[0][0], "status IN ('processing', 'pending')" ) );
$assert( 'one scheduler evidence query classifies both jobs', 2 === count( $wpdb->queries ) && 2 === $result['summary'][ JobLiveness::NO_SCHEDULER_PATH ] );
$assert( 'JSON output retains both diagnostic rows', array( 10, 11 ) === array_column( $result['jobs'], 'id' ) );

$wpdb->fail_evidence = true;
( new JobsCommand() )->liveness( array(), array( 'format' => 'json' ) );
$assert( 'scheduler query failure does not imply missing scheduler paths', 2 === WP_CLI::$output['summary'][ JobLiveness::EVIDENCE_INCOMPLETE ] );

exit( $failures > 0 ? 1 : 0 );

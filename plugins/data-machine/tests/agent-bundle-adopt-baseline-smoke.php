<?php
/**
 * Smoke test for preserving local edits when adopting a bundle (#3589).
 *
 * @package DataMachine\Tests
 */

use DataMachine\Core\Agents\AgentBundler;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Core\Database\Pipelines\Pipelines;
use DataMachine\Engine\Bundle\AgentBundleAbilityService;

require_once __DIR__ . '/agents-api-smoke-helpers.php';
require_once dirname( __DIR__ ) . '/vendor/autoload.php';
agents_api_smoke_require_module();

const ARRAY_A = 'ARRAY_A';

function current_time( $type, $gmt = false ): string {
	return '2026-09-27 15:07:00';
}

function get_option( $option, $default = false ) {
	return $default;
}

function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}

function dbDelta( $sql ): void {} // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid -- WordPress stub.

$wpdb = new class() {
	public string $prefix = 'wp_';
	public array $rows = array();

	public function get_charset_collate(): string {
		return '';
	}

	public function prepare( string $query, ...$args ): string {
		return $query;
	}

	public function get_var( string $query ): ?string {
		return null;
	}

	public function replace( string $table, array $row, array $format ): int {
		$this->rows[ $row['artifact_type'] ] = $row;
		return 1;
	}

	public function get_results( string $query, string $output ): array {
		return array_values( $this->rows );
	}
};

$agents = new class() extends Agents {
	private array $agent = array( 'agent_id' => 1, 'agent_slug' => 'events', 'agent_config' => array() );

	public function __construct() {}

	public function get_by_slug( string $agent_slug ): ?array {
		return $this->agent;
	}

	public function update_agent( int $agent_id, array $data ): bool {
		$this->agent = array_replace( $this->agent, $data );
		return true;
	}
};

$pipelines = new class() extends Pipelines {
	private array $row = array(
		'pipeline_id'     => 20,
		'pipeline_name'   => 'Events',
		'pipeline_config' => array( '20_publish' => array( 'pipeline_step_id' => '20_publish' ) ),
	);

	public function __construct() {}

	public function get_all_pipelines( ?int $user_id = null, ?int $agent_id = null, ?string $search = null, ?int $per_page = null, int $offset = 0 ): array {
		return array( $this->row );
	}

	public function update_pipeline( int $pipeline_id, array $pipeline_data ): bool {
		$this->row = array_replace( $this->row, $pipeline_data );
		return true;
	}
};

$flows = new class() extends Flows {
	private array $row = array(
		'flow_id'     => 30,
		'pipeline_id' => 20,
		'flow_name'   => 'Publish Events',
		'flow_config' => array(
			'20_publish_30' => array(
				'pipeline_step_id' => '20_publish',
				'handler_config'   => array( 'post_status' => 'publish' ),
			),
		),
	);

	public function __construct() {}

	public function get_all_flows( ?int $user_id = null, ?int $agent_id = null ): array {
		return array( $this->row );
	}

	public function update_flow( int $flow_id, array $flow_data ): bool {
		$this->row = array_replace( $this->row, $flow_data );
		return true;
	}
};

$bundle = array(
	'bundle_slug'    => 'events',
	'bundle_version' => '1.0.0',
	'agent'          => array( 'agent_slug' => 'events' ),
	'pipelines'      => array(
		array(
			'original_id'     => 2,
			'pipeline_name'   => 'Events',
			'pipeline_config' => array( '2_publish' => array( 'pipeline_step_id' => '2_publish' ) ),
		),
	),
	'flows'          => array(
		array(
			'original_pipeline_id' => 2,
			'flow_name'            => 'Publish Events',
			'flow_config'          => array(
				'2_publish_3' => array(
					'pipeline_step_id' => '2_publish',
					'handler_config'   => array( 'post_status' => 'draft' ),
				),
			),
		),
	),
);

$bundler = new class() extends AgentBundler {
	public function __construct() {} // Only the stateless JSON reader is used.
};
$service = new AgentBundleAbilityService( $agents, $pipelines, $flows, $bundler );
$source  = sys_get_temp_dir() . '/dm-adopt-' . uniqid() . '.json';
file_put_contents( $source, wp_json_encode( $bundle ) );
try {
	$adopt   = $service->adopt( array( 'source' => $source ) );
	$upgrade = $service->upgrade( array( 'source' => $source, 'dry_run' => true ) );
} finally {
	unlink( $source );
}

$failures = array();
$passes   = 0;
$ledger   = $wpdb->rows['flow'] ?? array();
$baseline = json_decode( $ledger['installed_payload'] ?? '', true );
$approval = array_column( $upgrade['plan']['needs_approval'], null, 'artifact_key' );
$no_op    = array_column( $upgrade['plan']['no_op'], 'reason', 'artifact_key' );

agents_api_smoke_assert_equals( true, $adopt['success'], 'adopt succeeds', $failures, $passes );
agents_api_smoke_assert_equals( 'draft', $baseline['flow_config']['publish']['handler_config']['post_status'], 'installed payload comes from the bundle', $failures, $passes );
agents_api_smoke_assert_equals( 'publish', $flows->get_all_flows()[0]['flow_config']['20_publish_30']['handler_config']['post_status'], 'adopt leaves the live flow unchanged', $failures, $passes );
agents_api_smoke_assert_equals( false, $ledger['installed_hash'] === $ledger['current_hash'], 'ledger distinguishes installed and live hashes', $failures, $passes );
agents_api_smoke_assert_equals( 'local_modified', $approval['flow:publish-events']['reason'] ?? null, 'upgrade requires approval for the live flow edit', $failures, $passes );
agents_api_smoke_assert_equals( $approval['flow:publish-events']['current_hash'] ?? null, $ledger['current_hash'], 'upgrade and adoption agree on the live hash', $failures, $passes );
agents_api_smoke_assert_equals( $wpdb->rows['pipeline']['current_hash'], $wpdb->rows['pipeline']['installed_hash'], 'remapped pipeline IDs do not create false ledger drift', $failures, $passes );
agents_api_smoke_assert_equals( 'already_matches_target', $no_op['pipeline:events'] ?? null, 'upgrade leaves the matching pipeline alone', $failures, $passes );
agents_api_smoke_finish( 'agent-bundle-adopt-baseline-smoke', $failures, $passes );

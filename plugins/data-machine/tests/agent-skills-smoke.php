<?php
/**
 * End-to-end agent skills smoke with real repositories, private files and bundles.
 *
 * @package DataMachine\Tests
 */

// phpcs:disable WordPress.DB, WordPress.Security, WordPress.WP.AlternativeFunctions, WordPress.NamingConventions, Generic.Files.OneObjectStructurePerFile, Universal.Files.SeparateFunctionsFromOO, PEAR.NamingConventions.ValidClassName, Generic.CodeAnalysis.UnusedFunctionParameter, WordPress.WP.GlobalVariablesOverride -- Standalone WordPress host and SQLite adapter.

define( 'DB_ENGINE', 'sqlite' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'WP_CLI', true );
require_once __DIR__ . '/agents-api-smoke-helpers.php';
require_once __DIR__ . '/private-files-stubs.php';
require_once dirname( __DIR__ ) . '/vendor/autoload.php';
agents_api_smoke_require_module();

use AgentsAPI\AI\Abilities\WP_Agent_Ability_Dispatcher;
use AgentsAPI\AI\Connectors\WP_Agent_Default_Chat_Handler;
use AgentsAPI\AI\Tools\WP_Agent_Tool_Executor_Registry;
use DataMachine\Abilities\AgentAbilities;
use DataMachine\Core\Agents\AgentBundler;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Core\FilesRepository\DirectoryManager;
use DataMachine\Core\FilesRepository\FilesystemHelper;
use DataMachine\Core\FilesRepository\PrivateFilesStreamWrapper;
use DataMachine\Engine\Agents\PersistedAgentGraphProjector;
use DataMachine\Engine\AI\Tools\AgentSkillTool;

// Stub the WordPress host, not any Data Machine storage, bundle or tool code.
function get_option( $key, $fallback = false ) { return $fallback; }
function dbDelta( $sql ) { /* The test schema is installed by wpdb below. */ }
function wp_cache_add_global_groups( ...$args ) {}
function wp_cache_delete( ...$args ) {}
function wp_cache_get( ...$args ) { return false; }
function wp_cache_set( ...$args ) {}
function get_user_meta( ...$args ) { return 'existing-agent'; }
function get_current_user_id() { return 1; }
function get_user_by( $field, $value ) { return (object) array( 'ID' => $value ); }
function current_user_can( ...$args ) { return true; }
function wp_get_current_user() { return get_user_by( 'id', 1 ); }
function sanitize_key( $key ) { return strtolower( $key ); }
function absint( $value ) { return abs( (int) $value ); }
function trailingslashit( $path ) { return rtrim( $path, '/' ) . '/'; }
function wp_normalize_path( $path ) { return str_replace( '\\', '/', $path ); }
function wp_delete_file( $path ) { unlink( $path ); }
function wp_upload_dir( ...$args ) { return array( 'basedir' => DATAMACHINE_PRIVATE_FILES_DIR . '/uploads' ); }
function wp_generate_password( $length = 12, ...$args ) { return substr( bin2hex( random_bytes( $length ) ), 0, $length ); }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function wp_get_abilities() { return $GLOBALS['skill_abilities'] ?? array(); }
function wp_get_ability( $name ) { return wp_get_abilities()[ $name ] ?? null; }
function wp_has_ability( $name ) { return isset( wp_get_abilities()[ $name ] ); }
function wp_register_ability( $name, $args ) {
	$GLOBALS['skill_abilities'][ $name ] = new WP_Ability( $args );
	return wp_get_ability( $name );
}
function current_time( $type, ...$args ) { return gmdate( 'Y-m-d H:i:s' ); }

class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private mixed $data = null ) {}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}

class WP_Ability {
	public function __construct( private array $args ) {}
	public function get_description() { return $this->args['description']; }
	public function get_input_schema() { return $this->args['input_schema']; }
	public function execute( $input ) {
		$allowed = ( $this->args['permission_callback'] )( $input );
		return true === $allowed ? ( $this->args['execute_callback'] )( $input ) : $allowed;
	}
}

class wpdb {
	public string $prefix      = 'wp_';
	public string $base_prefix = 'wp_';
	public string $last_error  = '';
	public int $insert_id      = 0;
	public PDO $pdo;

	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->exec( '
			CREATE TABLE wp_datamachine_agents (agent_id INTEGER PRIMARY KEY, agent_slug TEXT UNIQUE, agent_name TEXT, owner_id INT, instance_key TEXT, instance_key_hash TEXT, site_scope INT, agent_config TEXT);
			CREATE TABLE wp_datamachine_agent_access (id INTEGER PRIMARY KEY, agent_id INT, user_id INT, role TEXT, granted_at TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE(agent_id,user_id));
			CREATE TABLE wp_datamachine_agent_principal_access (id INTEGER PRIMARY KEY, agent_id INT, principal_type TEXT, principal_id TEXT, role TEXT, granted_at TEXT);
			CREATE TABLE wp_datamachine_pipelines (pipeline_id INTEGER PRIMARY KEY, agent_id INT, updated_at TEXT);
			CREATE TABLE wp_datamachine_flows (flow_id INTEGER PRIMARY KEY, pipeline_id INT, agent_id INT);
			CREATE TABLE wp_datamachine_bundle_artifacts (artifact_record_id INTEGER PRIMARY KEY, agent_id INT, bundle_slug TEXT, bundle_version TEXT, artifact_type TEXT, artifact_id TEXT, source_path TEXT, installed_hash TEXT, current_hash TEXT, installed_payload TEXT, local_status TEXT, installed_at TEXT, updated_at TEXT);
			CREATE TABLE wp_datamachine_private_files (id INTEGER PRIMARY KEY, blog_id INT, path_hash TEXT, parent_hash TEXT, path TEXT, name TEXT, type TEXT, encoding TEXT, content TEXT, size INT, mtime INT, UNIQUE(blog_id,path_hash));
		' );
	}

	public function prepare( $sql, ...$args ) {
		$args = is_array( $args[0] ?? null ) ? $args[0] : $args;
		return preg_replace_callback( '/%[isd]/', function ( $placeholder ) use ( &$args ) {
			$value = array_shift( $args );
			return match ( $placeholder[0] ) {
				'%i' => '"' . $value . '"',
				'%d' => (string) (int) $value,
				default => $this->pdo->quote( (string) $value ),
			};
		}, $sql );
	}
	public function query( $sql ) { return $this->pdo->exec( 'START TRANSACTION' === $sql ? 'BEGIN' : $sql ); }
	public function get_row( $sql, ...$args ) {
		$row = $this->pdo->query( $sql )->fetch( PDO::FETCH_ASSOC );
		return false === $row ? null : $row;
	}
	public function get_var( $sql ) {
		$value = $this->pdo->query( $sql )->fetchColumn();
		return false === $value ? null : $value;
	}
	public function get_col( $sql ) { return $this->pdo->query( $sql )->fetchAll( PDO::FETCH_COLUMN ); }
	public function get_results( $sql, ...$args ) { return $this->pdo->query( $sql )->fetchAll( PDO::FETCH_ASSOC ); }
	public function esc_like( $text ) { return $text; }
	public function get_charset_collate() { return ''; }
	public function insert( $table, $data, ...$args ) {
		return $this->write_row( 'INSERT', $table, $data );
	}
	public function replace( $table, $data, ...$args ) {
		return $this->write_row( 'INSERT OR REPLACE', $table, $data );
	}
	private function write_row( $operation, $table, $data ) {
		$marks           = implode( ',', array_fill( 0, count( $data ), '?' ) );
		$cols            = implode( ',', array_keys( $data ) );
		$result          = $this->pdo->prepare( "{$operation} INTO {$table} ({$cols}) VALUES ({$marks})" )->execute( array_values( $data ) );
		$this->insert_id = (int) $this->pdo->lastInsertId();
		return $result ? 1 : false;
	}
	public function update( $table, $data, $where, ...$args ) {
		$set        = implode( ',', array_map( static fn( $key ) => "$key = ?", array_keys( $data ) ) );
		$conditions = implode( ' AND ', array_map( static fn( $key ) => "$key = ?", array_keys( $where ) ) );
		$stmt       = $this->pdo->prepare( "UPDATE {$table} SET {$set} WHERE {$conditions}" );
		try {
			$stmt->execute( array_merge( array_values( $data ), array_values( $where ) ) );
		} catch ( PDOException $error ) {
			$this->last_error = $error->getMessage();
			return false;
		}
		return $stmt->rowCount();
	}
	public function delete( $table, $where, ...$args ) {
		$conditions = implode( ' AND ', array_map( static fn( $key ) => "$key = ?", array_keys( $where ) ) );
		$stmt       = $this->pdo->prepare( "DELETE FROM {$table} WHERE {$conditions}" );
		return $stmt->execute( array_values( $where ) ) ? $stmt->rowCount() : false;
	}
}

$wpdb     = new wpdb();
$agents   = new Agents();
$failures = array();
$passes   = 0;
$check    = static function ( $expected, $actual, string $label ) use ( &$failures, &$passes ): void {
	agents_api_smoke_assert_equals( $expected, $actual, $label, $failures, $passes );
};

new AgentAbilities();
AgentSkillTool::register();
add_filter( 'agents_api_enable_default_conversation_store', static fn() => false );
do_action( 'wp_abilities_api_init' );
do_action( 'init' );

$chat_request = array();
$chat_turn = 0;
$chat_skill = '';
add_filter( 'wp_agent_provider_turn_dispatch', static function () use ( &$chat_request, &$chat_turn, &$chat_skill ) {
	return static function ( array $payload ) use ( &$chat_request, &$chat_turn, &$chat_skill ) {
		if ( 0 === $chat_turn++ ) {
			$chat_request = $payload;
			if ( '' !== $chat_skill ) {
				return array( 'tool_calls' => array( array( 'name' => 'datamachine/get-agent-skill', 'parameters' => array( 'name' => $chat_skill ), 'id' => 'skill-call' ) ) );
			}
		}
		return new class() {
			public function toText(): string { return 'Done'; }
		};
	};
} );
$call = static fn( $action, $agent, $input = array() ) => wp_get_ability( 'datamachine/' . $action )->execute( array( 'agent' => $agent ) + $input );
$save = static fn( $agent, $name, $body ) => $call( 'save-agent-skill', $agent, array(
	'name'         => $name,
	'description'  => 'Prepare: "a draft"',
	'instructions' => $body,
) );
$read = static fn( $agent, $name ) => $call( 'get-agent-skill', $agent, array( 'name' => $name ) );

$registered = true;
add_filter( 'datamachine_shared_skills', static function ( $skills ) use ( &$registered ) {
	return $registered ? $skills + array(
		'compose' => array(
			'description' => 'Shared description',
			'read'        => static fn() => 'Shared instructions',
		),
	) : $skills;
} );

$backend = 'disk';
add_filter( 'datamachine_private_files_backend', static function ( $fallback ) use ( &$backend ) {
	return 'database' === $backend ? array( 'type' => 'database' ) : $fallback;
} );
foreach ( array( 'disk', 'database' ) as $backend ) {
	DirectoryManager::reset_private_base_cache();
	$check( 'database' === $backend, PrivateFilesStreamWrapper::owns( ( new DirectoryManager() )->get_private_base_directory() ), "$backend private backend selected" );
	$a  = "writer-{$backend}";
	$b  = "reviewer-{$backend}";
	$id = $agents->create_if_missing( $a, 'Writer', 1 );
	$agents->create_if_missing( $b, 'Reviewer', 1 );
	$check( array( 'name' => 'draft' ), $save( $a, 'draft', 'First draft' ), "$backend save" );
	$check( array( 'name' => 'draft' ), $save( $a, 'draft', 'Updated draft' ), "$backend replace" );
	$check( array( 'name' => 'review' ), $save( $b, 'review', 'Review instructions' ), "$backend second agent save" );
	$check( array( 'draft' ), array_column( $call( 'list-agent-skills', $a )['own'], 'name' ), "$backend list only own" );
	$check( array( 'review' ), array_column( $call( 'list-agent-skills', $b )['own'], 'name' ), "$backend reciprocal list isolation" );
	$check( 'Updated draft', $read( $a, 'draft' )['instructions'] ?? null, "$backend read" );
	$check( true, is_wp_error( $read( $a, 'review' ) ) && is_wp_error( $read( $b, 'draft' ) ), "$backend reciprocal read isolation" );
	$check( true, is_wp_error( WP_Agent_Ability_Dispatcher::dispatch_for_model( 'datamachine/list-agent-skills', array( 'agent' => $b ), WP_Agent_Ability_Dispatcher::CALLER_TOOL_EXECUTOR, $a ) ), "$backend tool cannot target another agent" );
	$check( true, PersistedAgentGraphProjector::project( $a )['success'], "$backend recorded hashes verify" );

	$wpdb->query( 'CREATE TRIGGER refuse_skill_update BEFORE UPDATE ON wp_datamachine_agents BEGIN SELECT RAISE(ABORT, \'write refused\'); END' );
	$check( true, is_wp_error( $save( $a, 'draft', 'Failed replacement' ) ), "$backend failed config write rejects replacement" );
	$wpdb->query( 'DROP TRIGGER refuse_skill_update' );
	$check( 'Updated draft', $read( $a, 'draft' )['instructions'] ?? null, "$backend rollback preserves the old skill" );

	$skill_root = ( new DirectoryManager() )->get_agent_identity_directory( $a ) . '/skills';
	$config     = $agents->get_agent( $id )['agent_config'];
	foreach ( array(
		'draft/example.txt' => 'example',
		'legacy.md'         => "---\nname: renamed\ndescription: >\n  A legacy\n  skill\n---\nLegacy instructions",
		'plain.md'          => 'Plain instructions',
	) as $path => $body ) {
		FilesystemHelper::put_private_contents( $skill_root . '/' . $path, $body );
		$config['datamachine_subagent']['skills'][ $path ] = hash( 'sha256', $body );
	}
	$agents->update_agent( $id, array( 'agent_config' => $config ) );
	$check( 'A legacy skill', $read( $a, 'renamed' )['description'] ?? null, "$backend flat skill uses front matter" );
	$check( 'Plain instructions', $read( $a, 'plain' )['instructions'] ?? null, "$backend flat skill falls back to file name" );
	$save( $a, 'draft', 'Updated draft' );
	$check( array( 'example.txt' ), $read( $a, 'draft' )['files'] ?? null, "$backend replacement preserves companion files" );

	foreach ( array( array( true, false ), array( true, true ), array( false, true ) ) as list( $registered, $picked ) ) {
		$call( 'update-agent', $a, array(
			'skill_policy' => array(
				'mode'    => 'explicit',
				'allowed' => $picked ? array( 'compose' ) : array(),
			),
		) );
		$shared = $call( 'list-agent-skills', $a )['shared'][0] ?? array();
		$check( array( $picked, $registered ), array( $shared['picked'] ?? null, $shared['available'] ?? null ), "$backend shared catalog status" );
		$skill = $read( $a, 'compose' );
		$check( $registered && $picked ? 'Shared instructions' : null, is_array( $skill ) ? $skill['instructions'] : null, "$backend shared read selection" );
	}
	$registered = true;
	$save( $a, 'compose', 'Owned instructions' );
	$check( 'Owned instructions', $read( $a, 'compose' )['instructions'] ?? null, "$backend own skill shadows shared" );

	// Exercise the chat handler's actual declaration resolution and policy boundary.
	$agent        = new WP_Agent( $a, array( 'label' => 'Writer' ) );
	$tools        = AgentSkillTool::declarations( array(), $agent );
	$registry     = new WP_Agent_Tool_Executor_Registry( AgentSkillTool::executors( array(), array( 'agent_slug' => $a ) ) );
	$resolve      = new ReflectionMethod( WP_Agent_Default_Chat_Handler::class, 'resolve_tool_declarations' );
	$config       = AgentSkillTool::config( array(), $agent );
	$declarations = $resolve->invoke( null, $config, $tools, $registry );
	$tool_name    = 'datamachine/get-agent-skill';
	$check( true, is_array( $declarations ) && str_contains( $declarations[ $tool_name ]['description'] ?? '', 'draft: Prepare: "a draft"' ), "$backend chat gets the owned catalog" );
	$tool     = $declarations[ $tool_name ];
	$executor = $registry->executorForTarget( WP_Agent_Tool_Executor_Registry::targetIdFromDeclaration( $tool ) );
	$check( 'Updated draft', $executor->executeWP_Agent_Tool_Call( array(
		'tool_name'  => $tool_name,
		'parameters' => array( 'name' => 'draft' ),
	), $tool )['result']['instructions'] ?? null, "$backend chat tool reads a skill" );
	$check( false, $executor->executeWP_Agent_Tool_Call( array(
		'tool_name'  => $tool_name,
		'parameters' => array( 'name' => 'review' ),
	), $tool )['success'], "$backend chat tool refuses another agent's skill" );
	$policy = new WP_Agent_Tool_Policy();
	$check( array(), $policy->resolve( $declarations, array(
		'agent_config' => array(
			'tool_policy' => array(
				'mode'  => 'deny',
				'tools' => array( $tool_name ),
			),
		),
	) ), "$backend chat tool respects tool policy" );

	WP_Agents_Registry::get_instance()->register( $a, array(
		'label' => 'Writer',
		'default_config' => array( 'provider' => 'test-provider', 'model' => 'test-model', 'system_prompt' => 'Existing prompt' ),
	) );
	foreach ( array( 'draft' => 'succeeded', 'review' => 'failed' ) as $chat_skill => $status ) {
		$chat_turn = 0;
		$chat = WP_Agent_Default_Chat_Handler::execute( array( 'agent' => $a, 'message' => 'Read the skill.', 'context_sections' => '' ) );
		$check( $status, is_array( $chat ) ? ( $chat['metadata']['agents_api']['tool_observability']['calls'][0]['status'] ?? null ) : $chat->get_error_message(), "$backend mediated chat tool: $chat_skill" );
	}

	$position = $agents->get_agent( $id )['agent_config'];
	$edited   = $position;
	$edited['datamachine_subagent']['skills']['../outside.md'] = hash( 'sha256', 'outside' );
	$agents->update_agent( $id, array( 'agent_config' => $edited ) );
	$check( true, is_wp_error( $read( $a, 'draft' ) ), "$backend edited traversal path is refused" );
	$agents->update_agent( $id, array( 'agent_config' => $position ) );

	$bundler = new AgentBundler();
	$export  = $bundler->export( $a );
	$check( true, $export['success'], "$backend bundle exports" );
	$import = $bundler->import( $export['bundle'] ?? array(), "imported-{$backend}", 1 );
	$check( true, is_array( $import ) && ! empty( $import['success'] ), "$backend bundle imports: " . ( is_wp_error( $import ) ? $import->get_error_message() : ( $import['error'] ?? 'ok' ) ) );
	$imported = $read( "imported-{$backend}", 'draft' );
	$check( 'Updated draft', is_array( $imported ) ? $imported['instructions'] : null, "$backend saved skill round-trips" );

	$check( array( 'name' => 'draft' ), $call( 'delete-agent-skill', $a, array( 'name' => 'draft' ) ), "$backend delete" );
	$check( false, file_exists( $skill_root . '/draft' ), "$backend deleted skill and companions are gone" );
	$check( true, is_wp_error( $read( $a, 'draft' ) ) && PersistedAgentGraphProjector::project( $a )['success'], "$backend deleted hashes are gone" );
	foreach ( array( 'compose', 'renamed', 'plain' ) as $name ) {
		$call( 'delete-agent-skill', $a, array( 'name' => $name ) );
	}
	$check( 'Shared instructions', $executor->executeWP_Agent_Tool_Call( array(
		'tool_name'  => $tool_name,
		'parameters' => array( 'name' => 'compose' ),
	), $tool )['result']['instructions'] ?? null, "$backend chat tool reads a picked shared skill" );
	$call( 'update-agent', $a, array( 'skill_policy' => array() ) );
	$check( array( 'system_prompt' => 'Existing prompt' ), AgentSkillTool::config( array( 'system_prompt' => 'Existing prompt' ), $agent ), "$backend no skills leaves prompt and tools unchanged" );
	$check( array(), AgentSkillTool::declarations( array(), $agent ), "$backend no skill tool declaration" );
	$check( false, $executor->executeWP_Agent_Tool_Call( array(
		'tool_name'  => $tool_name,
		'parameters' => array( 'name' => 'compose' ),
	), $tool )['success'], "$backend chat tool rechecks current selection" );
	$chat_skill = '';
	$chat_turn = 0;
	$chat_request = array();
	WP_Agent_Default_Chat_Handler::execute( array( 'agent' => $a, 'message' => 'Hello.', 'context_sections' => '' ) );
	$check( 'Existing prompt', $chat_request['system_prompt'] ?? null, "$backend skill-free chat prompt is unchanged" );
	$check( array(), isset( $chat_request['request'] ) ? $chat_request['request']->toolDeclarations() : null, "$backend skill-free chat has no tools" );
}

agents_api_smoke_finish( 'Agent skills', $failures, $passes );

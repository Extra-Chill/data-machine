<?php
/**
 * Behavior smoke for agent ownership boundaries in create-agent and
 * import-agent.
 *
 *   php tests/agent-import-ownership-smoke.php
 *
 * Covers:
 * - import-agent permission requires owner capability, not token scope alone;
 * - non-administrators cannot upgrade agents they do not administer, cannot
 *   choose the owner, and cannot import from a source path/URL;
 * - slug-conflict responses only carry agent IDs the caller can access;
 * - self-service create-agent keeps descriptive config only and pins the
 *   site scope.
 *
 * Refs BET-197, BET-211, BET-212.
 *
 * @package DataMachine\Tests
 */

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', sys_get_temp_dir() . '/datamachine-import-ownership-' . uniqid() . '/' );
	}

	class WP_Error {
		public function __construct( private string $code = '', private string $message = '', private mixed $data = null ) {}
		public function get_error_code(): string {
			return $this->code;
		}
		public function get_error_message(): string {
			return $this->message;
		}
		public function get_error_data(): mixed {
			return $this->data;
		}
	}

	function __( $text, $domain = 'default' ) {
		unset( $domain );
		return $text;
	}

	function sanitize_title( $title ) {
		return trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( trim( (string) $title ) ) ) ?? '', '-' );
	}

	function sanitize_key( $key ) {
		return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $key ) ?? '' );
	}

	function sanitize_text_field( $value ) {
		return trim( strip_tags( (string) $value ) );
	}

	function get_current_user_id(): int {
		return (int) ( $GLOBALS['datamachine_test_current_user_id'] ?? 0 );
	}

	function get_option( $name, $default_value = false ) {
		unset( $name );
		return $default_value;
	}

	function apply_filters( $hook, $value, ...$args ) {
		unset( $hook, $args );
		return $value;
	}

	function is_wp_error( $thing ): bool {
		return $thing instanceof WP_Error;
	}

	function get_user_by( $field, $value ) {
		unset( $field );
		return (object) array( 'ID' => (int) $value );
	}

	function is_multisite(): bool {
		return (bool) ( $GLOBALS['datamachine_test_multisite'] ?? false );
	}

	function get_current_blog_id(): int {
		return 3;
	}
}

namespace DataMachine\Abilities {
	class PermissionHelper {
		public static function is_limited_to_site(): bool {
			return false;
		}
		public static bool $can_manage         = false;
		public static bool $can_administer     = false;
		public static bool $in_agent_context   = false;
		public static bool $can_use_ability    = true;
		public static bool $explicit_ability   = false;
		public static bool $owner_can_manage   = false;
		public static int $acting_user_id      = 0;
		public static array $agent_access      = array(); // agent_id => role ('viewer'|'admin').

		public static function can_manage(): bool {
			return self::$can_manage;
		}
		public static function can( string $action ): bool {
			return 'create_own_agent' === $action || ( 'manage_agents' === $action && self::$can_administer );
		}
		public static function can_administer_agents(): bool {
			return self::$can_administer;
		}
		public static function in_agent_context(): bool {
			return self::$in_agent_context;
		}
		public static function can_use_ability( string $slug, string $category = '' ): bool {
			unset( $slug, $category );
			return self::$can_use_ability;
		}
		public static function token_explicitly_allows_ability( string $slug ): bool {
			unset( $slug );
			return self::$explicit_ability;
		}
		public static function agent_owner_can( string $action ): bool {
			unset( $action );
			return self::$owner_can_manage;
		}
		public static function acting_user_id(): int {
			return self::$acting_user_id;
		}
		public static function can_access_agent( int $agent_id, string $minimum_role = 'viewer' ): bool {
			$role = self::$agent_access[ $agent_id ] ?? null;
			if ( null === $role ) {
				return false;
			}
			return 'viewer' === $minimum_role || 'admin' === $role;
		}
	}

	class File_ScaffoldStub {}
}

namespace DataMachine\Abilities\File {
	class ScaffoldAbilities {
		public static function get_ability() {
			return null;
		}
	}
}

namespace DataMachine\Core\Agents {
	class AgentBundler {
		public static array $last_import = array();

		public function import( array $bundle, ?string $new_slug = null, int $owner_id = 0, bool $dry_run = false, array $options = array() ): array {
			self::$last_import = compact( 'bundle', 'new_slug', 'owner_id', 'dry_run', 'options' );
			return array(
				'success' => true,
				'summary' => array(
					'agent_id'   => 500,
					'agent_slug' => (string) ( $bundle['agent']['agent_slug'] ?? '' ),
				),
			);
		}
	}
}

namespace DataMachine\Core\Database\Agents {
	class Agents {
		public static array $by_slug     = array();
		public static array $by_owner    = array();
		public static array $last_create = array();

		public function get_by_slug( string $slug ): ?array {
			return self::$by_slug[ $slug ] ?? null;
		}
		public function get_by_owner_id( int $owner_id ): ?array {
			return self::$by_owner[ $owner_id ] ?? null;
		}
		public function keep_only_agent_active( int $owner_id ): void {}

		public function create_if_missing( string $slug, string $name, int $owner_id, array $config = array(), $site_scope = false ): int {
			self::$last_create = compact( 'slug', 'name', 'owner_id', 'config', 'site_scope' );
			return 900;
		}
	}

	class AgentAccess {
		public function bootstrap_owner_access( int $agent_id, int $owner_id ): void {
			unset( $agent_id, $owner_id );
		}
	}
}

namespace DataMachine\Core\FilesRepository {
	class DirectoryManager {
		public function get_agent_identity_directory( string $slug ): string {
			return '/tmp/agents/' . $slug;
		}
		public function ensure_directory_exists( string $dir ): bool {
			unset( $dir );
			return true;
		}
	}
}

namespace {
	require_once dirname( __DIR__ ) . '/inc/Abilities/AgentAbilities.php';

	use DataMachine\Abilities\AgentAbilities;
	use DataMachine\Abilities\PermissionHelper;
	use DataMachine\Core\Agents\AgentBundler;
	use DataMachine\Core\Database\Agents\Agents;

	$failures = 0;
	$assert   = static function ( bool $condition, string $message ) use ( &$failures ): void {
		echo ( $condition ? 'PASS' : 'FAIL' ) . ": {$message}\n";
		if ( ! $condition ) {
			++$failures;
		}
	};

	$reset = static function (): void {
		PermissionHelper::$can_manage       = false;
		PermissionHelper::$can_administer   = false;
		PermissionHelper::$in_agent_context = false;
		PermissionHelper::$can_use_ability  = true;
		PermissionHelper::$explicit_ability = false;
		PermissionHelper::$owner_can_manage = false;
		PermissionHelper::$acting_user_id   = 0;
		PermissionHelper::$agent_access     = array();
		AgentBundler::$last_import          = array();
		Agents::$by_slug                    = array();
		Agents::$by_owner                   = array();
		Agents::$last_create                = array();
		$GLOBALS['datamachine_test_current_user_id'] = 0;
		$GLOBALS['datamachine_test_multisite']       = false;
	};

	$bundle = static function ( string $slug, array $extra = array() ): array {
		return array_merge(
			array(
				'bundle_version' => '1',
				'bundle_slug'    => 'x',
				'agent'          => array( 'agent_slug' => $slug ),
				'pipelines'      => array(),
				'flows'          => array(),
				'user_template'  => 'hello',
			),
			$extra
		);
	};

	echo "[1] import-agent permission\n";
	$reset();
	PermissionHelper::$in_agent_context = true;
	PermissionHelper::$can_use_ability  = true;
	$assert( ! AgentAbilities::canImportAgent(), 'token scope alone does not grant import-agent' );

	PermissionHelper::$explicit_ability = true;
	$assert( ! AgentAbilities::canImportAgent(), 'explicit token grant still requires an owner who can manage agents' );

	PermissionHelper::$owner_can_manage = true;
	$assert( AgentAbilities::canImportAgent(), 'explicit token grant with a managing owner passes' );

	PermissionHelper::$can_use_ability = false;
	PermissionHelper::$can_manage      = true;
	$assert( ! AgentAbilities::canImportAgent(), 'token deny-list blocks import-agent even for managers' );

	$reset();
	PermissionHelper::$can_manage = true;
	$assert( AgentAbilities::canImportAgent(), 'managers can import outside agent context' );

	echo "\n[2] Non-administrator import cannot overwrite other agents\n";
	$reset();
	PermissionHelper::$acting_user_id = 5;
	Agents::$by_slug['admin-agent']   = array(
		'agent_id' => 1,
		'owner_id' => 1,
	);

	$result = AgentAbilities::importAgent(
		array(
			'bundle'      => $bundle( 'admin-agent' ),
			'on_conflict' => 'upgrade',
			'owner_id'    => 1,
		)
	);
	$assert( is_wp_error( $result ) && 'agent_slug_conflict' === $result->get_error_code(), 'upgrade into an agent the caller cannot administer is refused' );
	$assert( is_wp_error( $result ) && ! isset( $result->get_error_data()['agent_id'] ), 'refusal does not carry the other agent ID' );
	$assert( array() === AgentBundler::$last_import, 'refused upgrade writes nothing' );

	PermissionHelper::$agent_access = array( 1 => 'viewer' );
	$result                         = AgentAbilities::importAgent(
		array(
			'bundle'      => $bundle( 'admin-agent' ),
			'on_conflict' => 'upgrade',
		)
	);
	$assert( is_wp_error( $result ) && array() === AgentBundler::$last_import, 'viewer grant is not enough to upgrade' );

	PermissionHelper::$agent_access = array();
	Agents::$by_slug['own-agent']   = array(
		'agent_id' => 20,
		'owner_id' => 5,
	);
	Agents::$by_slug['admin-child'] = array(
		'agent_id' => 2,
		'owner_id' => 1,
	);
	PermissionHelper::$agent_access = array( 20 => 'admin' );
	$result                         = AgentAbilities::importAgent(
		array(
			'bundle'      => $bundle( 'own-agent', array( 'subagents' => array( array( 'slug' => 'admin-child' ) ) ) ),
			'on_conflict' => 'upgrade',
		)
	);
	$assert( is_wp_error( $result ) && array() === AgentBundler::$last_import, 'subagent targets the caller cannot administer are refused' );

	$result = AgentAbilities::importAgent(
		array(
			'bundle'      => $bundle( 'own-agent' ),
			'on_conflict' => 'upgrade',
			'owner_id'    => 1,
		)
	);
	$assert( ! is_wp_error( $result ) && ! empty( $result['success'] ), 'upgrade into an agent the caller administers succeeds' );
	$assert( 5 === ( AgentBundler::$last_import['owner_id'] ?? 0 ), 'non-administrator owner_id input is ignored in favor of the acting user' );

	echo "\n[3] Source imports are reserved for administrators\n";
	$reset();
	PermissionHelper::$acting_user_id = 5;
	$result                           = AgentAbilities::importAgent( array( 'source' => '/etc/bundle.json' ) );
	$assert( is_wp_error( $result ) && 'agent_import_source_forbidden' === $result->get_error_code(), 'non-administrator source import is refused' );
	$result = AgentAbilities::importAgent(
		array(
			'bundle'    => $bundle( 'fresh' ),
			'token_env' => 'GITHUB_TOKEN',
		)
	);
	$assert( is_wp_error( $result ) && 'agent_import_source_forbidden' === $result->get_error_code(), 'non-administrator token_env is refused' );

	echo "\n[4] Skip and conflict responses only reveal accessible agent IDs\n";
	$reset();
	PermissionHelper::$acting_user_id = 5;
	Agents::$by_slug['admin-agent']   = array(
		'agent_id' => 1,
		'owner_id' => 1,
	);
	$result = AgentAbilities::importAgent(
		array(
			'bundle'      => $bundle( 'admin-agent' ),
			'on_conflict' => 'skip',
		)
	);
	$assert( is_array( $result ) && ! empty( $result['skipped'] ) && ! array_key_exists( 'agent_id', $result ), 'skip omits an inaccessible agent ID' );
	$result = AgentAbilities::importAgent( array( 'bundle' => $bundle( 'admin-agent' ) ) );
	$assert( is_wp_error( $result ) && ! isset( $result->get_error_data()['agent_id'] ), 'conflict omits an inaccessible agent ID' );

	PermissionHelper::$agent_access = array( 1 => 'viewer' );
	$result                         = AgentAbilities::importAgent(
		array(
			'bundle'      => $bundle( 'admin-agent' ),
			'on_conflict' => 'skip',
		)
	);
	$assert( is_array( $result ) && 1 === ( $result['agent_id'] ?? 0 ), 'skip keeps an accessible agent ID' );

	echo "\n[5] Administrators keep full import behavior\n";
	$reset();
	PermissionHelper::$can_manage     = true;
	PermissionHelper::$can_administer = true;
	Agents::$by_slug['admin-agent']   = array(
		'agent_id' => 1,
		'owner_id' => 1,
	);
	$result = AgentAbilities::importAgent(
		array(
			'bundle'      => $bundle( 'admin-agent' ),
			'on_conflict' => 'upgrade',
			'owner_id'    => 9,
		)
	);
	$assert( ! is_wp_error( $result ) && 9 === ( AgentBundler::$last_import['owner_id'] ?? 0 ), 'administrator upgrade honors owner_id' );
	$GLOBALS['datamachine_test_current_user_id'] = 1;
	$result = AgentAbilities::importAgent( array( 'bundle' => $bundle( 'admin-agent' ) ) );
	$assert( is_wp_error( $result ) && 1 === ( $result->get_error_data()['agent_id'] ?? 0 ), 'administrator conflict keeps the agent ID' );

	echo "\n[6] Self-service create-agent\n";
	$reset();
	PermissionHelper::$acting_user_id       = 5;
	$GLOBALS['datamachine_test_multisite']  = true;
	$result                                 = AgentAbilities::createAgent(
		array(
			'agent_slug' => 'mine',
			'owner_id'   => 1,
			'site_scope' => 1,
			'config'     => array(
				'description'           => 'My agent',
				'allowed_redirect_uris' => array( 'https://example.test/*' ),
				'default_scope'         => 'full_owner_ceiling',
				'tool_policy'           => array( 'mode' => 'allow' ),
				'datamachine_bundle'    => array( 'bundle_slug' => 'x' ),
			),
		)
	);
	$assert( ! is_wp_error( $result ) && ! empty( $result['success'] ), 'self-service create succeeds' );
	$assert( array( 'description' => 'My agent' ) === Agents::$last_create['config'], 'self-service config keeps descriptive keys only' );
	$assert( 5 === Agents::$last_create['owner_id'], 'self-service owner is the acting user' );
	$assert( 3 === Agents::$last_create['site_scope'], 'self-service site scope is pinned to the current site' );

	$reset();
	PermissionHelper::$acting_user_id = 5;
	$result                           = AgentAbilities::createAgent(
		array(
			'agent_slug' => 'mine',
			'site_scope' => 2,
		)
	);
	$assert( false === Agents::$last_create['site_scope'], 'single-site self-service create ignores site_scope input' );

	$reset();
	PermissionHelper::$acting_user_id = 5;
	Agents::$by_slug['admin-agent']   = array(
		'agent_id' => 1,
		'owner_id' => 1,
	);
	$result = AgentAbilities::createAgent( array( 'agent_slug' => 'admin-agent' ) );
	$assert( is_wp_error( $result ) && 'agent_slug_conflict' === $result->get_error_code(), 'self-service slug conflict is reported' );
	$assert( is_wp_error( $result ) && ! isset( $result->get_error_data()['agent_id'] ) && ! str_contains( $result->get_error_message(), 'ID:' ), 'self-service slug conflict omits the other agent ID' );

	$reset();
	PermissionHelper::$can_manage     = true;
	PermissionHelper::$can_administer = true;
	PermissionHelper::$acting_user_id = 1;
	Agents::$by_slug['admin-agent']   = array(
		'agent_id' => 1,
		'owner_id' => 1,
	);
	$result = AgentAbilities::createAgent( array( 'agent_slug' => 'admin-agent' ) );
	$assert( is_wp_error( $result ) && 1 === ( $result->get_error_data()['agent_id'] ?? 0 ), 'administrator slug conflict keeps the agent ID' );

	$reset();
	PermissionHelper::$can_manage     = true;
	PermissionHelper::$can_administer = true;
	$result                           = AgentAbilities::createAgent(
		array(
			'agent_slug' => 'ops',
			'owner_id'   => 4,
			'site_scope' => 2,
			'config'     => array( 'allowed_redirect_uris' => array( 'https://example.test/*' ) ),
		)
	);
	$assert( array( 'allowed_redirect_uris' => array( 'https://example.test/*' ), 'human_facing' => true ) === Agents::$last_create['config'] && 2 === Agents::$last_create['site_scope'], 'administrator create keeps full config and site scope' );

	echo "\n" . ( 0 === $failures ? 'All assertions passed.' : "{$failures} assertion(s) failed." ) . "\n";
	exit( $failures > 0 ? 1 : 0 );
}

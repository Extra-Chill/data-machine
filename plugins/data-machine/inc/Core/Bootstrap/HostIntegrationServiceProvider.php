<?php
/**
 * Agents API and WordPress host integration service provider.
 *
 * @package DataMachine\Core\Bootstrap
 */

namespace DataMachine\Core\Bootstrap;

defined( 'ABSPATH' ) || exit;

use AgentsAPI\Core\FilesRepository\WP_Agent_Memory_Store;
use DataMachine\Abilities\AbilityScopePermissionFilter;
use DataMachine\Abilities\AgentAbilities;
use DataMachine\Core\Agents\ChatIdentityLinks;
use DataMachine\Core\Auth\AgentAccessFilterBridge;
use DataMachine\Core\Auth\AgentAccessStoreAdapter;
use DataMachine\Core\Content\ContentFormat;
use DataMachine\Core\Database\Agents\AgentAccess;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Core\FilesRepository\DiskAgentMemoryStore;
use DataMachine\Core\Identity\AgentIdentityStoreAdapter;
use DataMachine\Core\OAuth\HttpBasicAuthProvider;
use DataMachine\Core\PluginSettings;
use DataMachine\Core\Steps\Fetch\Handlers\Email\EmailAuth;
use DataMachine\Engine\AI\Actions\PendingActionScope;
use DataMachine\Engine\AI\Actions\PendingActionStore;
use DataMachine\Engine\AI\Actions\ResolvePendingActionAbility;
use DataMachine\Engine\AI\AgentModeRegistry;
use DataMachine\Engine\AI\IterationBudgetRegistry;
use DataMachine\Engine\AI\WpAiClientCache;

/**
 * Registers always-on integrations with WordPress and the Agents API.
 */
final class HostIntegrationServiceProvider {

	/**
	 * Register integrations in the historical bootstrap order.
	 */
	public static function register(): void {
		self::register_memory_store();
		add_action( 'plugins_loaded', array( WpAiClientCache::class, 'install' ), 20 );
		AbilityScopePermissionFilter::register();
		ContentFormat::register();

		add_filter( 'wp_agent_runtime_import_bundle', array( AgentAbilities::class, 'importRuntimeAgentBundle' ), 5, 4 );
		add_filter( 'wp_agent_runtime_run_bundle', array( AgentAbilities::class, 'runRuntimeAgentBundle' ), 10, 4 );
		add_filter( 'wp_agent_runtime_package_run_handler', array( AgentAbilities::class, 'runtimePackageRunHandler' ), 10, 3 );
		add_filter( 'datamachine_auth_providers', array( self::class, 'register_auth_provider' ) );
		add_filter( 'datamachine_auth_encrypted_fields', array( self::class, 'register_auth_encrypted_fields' ), 10, 2 );

		// These adapter classes implement interfaces provided by the selected copy.
		if ( did_action( 'agents_api_loaded' ) ) {
			AgentAccessStoreAdapter::register();
			AgentIdentityStoreAdapter::register();
		} else {
			add_action( 'agents_api_loaded', array( AgentAccessStoreAdapter::class, 'register' ) );
			add_action( 'agents_api_loaded', array( AgentIdentityStoreAdapter::class, 'register' ) );
		}
		AgentAccessFilterBridge::register();
		add_action( 'remove_user_from_blog', array( AgentAccess::class, 'revoke_for_site' ), 10, 2 );
		add_action( 'deleted_user', array( AgentAccess::class, 'revoke_for_deleted_user' ) );
		add_filter( 'agents_api_identity_links', array( ChatIdentityLinks::class, 'append_agents_api_identity_links' ), 10, 2 );
		add_filter( 'agents_api_principal_agent_slug', array( self::class, 'principal_agent_slug' ) );

		add_filter( 'wp_agent_pending_action_store', array( self::class, 'pending_action_store' ) );
		add_filter( 'wp_agent_pending_action_resolver', array( self::class, 'pending_action_resolver' ) );
		add_filter( 'agents_pending_action_permission', array( self::class, 'pending_action_permission' ) );
		add_filter( 'wp_register_ability_args', array( PendingActionScope::class, 'scope_canonical_ability' ), 10, 2 );
		add_filter( 'datamachine/image_generation/templates', array( self::class, 'register_image_templates' ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName

		IterationBudgetRegistry::register(
			'conversation_turns',
			array(
				'default' => PluginSettings::DEFAULT_MAX_TURNS,
				'min'     => 1,
				'max'     => 200,
				'setting' => 'max_turns',
			)
		);
		IterationBudgetRegistry::register(
			'chain_depth',
			array(
				'default' => 3,
				'min'     => 1,
				'max'     => 10,
				'setting' => 'max_chain_depth',
			)
		);

		add_action( 'init', array( self::class, 'register_agent_modes' ), 0 );

		if ( did_action( 'agents_api_loaded' ) ) {
			datamachine_register_default_memory_files();
		} else {
			add_action( 'agents_api_loaded', 'datamachine_register_default_memory_files' );
		}

		add_action( 'init', array( \DataMachine\Engine\AI\ComposableFileInvalidation::class, 'register_hooks' ) );
	}

	/** Map Data Machine's numeric agent identity to the Agents API slug. */
	public static function principal_agent_slug( mixed $slug ): mixed {
		if ( ! is_string( $slug ) ) {
			return $slug;
		}

		$id = str_starts_with( $slug, 'agent:' ) ? substr( $slug, 6 ) : $slug;
		if ( ! ctype_digit( $id ) ) {
			return $slug;
		}

		$agent = ( new Agents() )->get_agent( (int) $id );
		return $agent['agent_slug'] ?? $slug;
	}

	/** Register Data Machine's disk-backed default through the canonical store seam. */
	public static function register_memory_store(): void {
		if ( false === has_filter( 'wp_agent_memory_store', array( self::class, 'memory_store' ) ) ) {
			add_filter( 'wp_agent_memory_store', array( self::class, 'memory_store' ), PHP_INT_MAX, 2 );
		}
	}

	/** @param array<string,mixed> $context Resolver context. */
	public static function memory_store( $store, array $context ): WP_Agent_Memory_Store {
		unset( $context );
		return $store instanceof WP_Agent_Memory_Store ? $store : new DiskAgentMemoryStore();
	}

	/** @param array<string, object> $providers Authentication providers. */
	public static function register_auth_provider( array $providers ): array {
		$providers[ HttpBasicAuthProvider::PROVIDER_SLUG ] ??= new HttpBasicAuthProvider();
		return $providers;
	}

	/** @param array<int, string> $fields Encrypted fields. */
	public static function register_auth_encrypted_fields( array $fields, string $provider_slug ): array {
		if ( HttpBasicAuthProvider::PROVIDER_SLUG === $provider_slug ) {
			$fields[] = 'password';
		}
		if ( EmailAuth::PROVIDER_SLUG === $provider_slug ) {
			$fields = array_merge( $fields, EmailAuth::SECRET_FIELDS );
		}
		return $fields;
	}

	/** Return the Agents API pending-action store adapter. */
	public static function pending_action_store() {
		return PendingActionStore::adapter();
	}

	/** Return the Agents API pending-action resolver adapter. */
	public static function pending_action_resolver() {
		return ResolvePendingActionAbility::adapter();
	}

	/** Check pending-action permission. */
	public static function pending_action_permission(): bool {
		return \DataMachine\Abilities\PermissionHelper::can( 'use_tools' ) || \DataMachine\Abilities\PermissionHelper::can_manage();
	}

	/** @param array<string, class-string> $templates Image template classes. */
	public static function register_image_templates( array $templates ): array {
		$templates['flow_diagram'] ??= \DataMachine\Abilities\Media\Templates\FlowDiagramTemplate::class;
		$templates['poster']       ??= \DataMachine\Abilities\Media\Templates\PosterTemplate::class;
		$templates['stack']        ??= \DataMachine\Abilities\Media\Templates\StackTemplate::class;
		return $templates;
	}

	/** Register core agent modes. */
	public static function register_agent_modes(): void {
		// `agent` is a model key, not a runtime surface: it selects the default
		// model for agents Data Machine provisions (Agents API registrations and
		// per-user default agents). No tool or directive targets it.
		AgentModeRegistry::register( 'agent', 10, array(
			'label'       => __( 'Default Agent', 'data-machine' ),
			'description' => __( 'Default model for agents Data Machine provisions. Runtimes that call these agents use this model unless they choose their own.', 'data-machine' ),
		) );
		AgentModeRegistry::register( 'pipeline', 20, array(
			'label'           => __( 'Pipeline Agent', 'data-machine' ),
			'description'     => __( 'Structured workflow execution. Operates within defined steps — efficient models work well.', 'data-machine' ),
			'memory_contexts' => array( 'agent_identity', 'agent_memory' ),
		) );
		AgentModeRegistry::register( 'system', 30, array(
			'label'       => __( 'System Agent', 'data-machine' ),
			'description' => __( 'Background tasks like alt text generation and issue creation.', 'data-machine' ),
		) );
	}
}

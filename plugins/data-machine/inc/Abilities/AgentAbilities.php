<?php
/**
 * Agent Abilities
 *
 * WordPress 6.9 Abilities API primitives for agent identity operations.
 * Provides rename functionality for first-class agent identities.
 *
 * @package DataMachine\Abilities
 * @since 0.38.0
 */

namespace DataMachine\Abilities;

use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Agents\AgentBundler;
use DataMachine\Core\Agents\AgentIdentityResolver;
use DataMachine\Core\Agents\AgentSkills;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Core\Database\Agents\AgentAccess;
use DataMachine\Core\FilesRepository\DirectoryManager;
use DataMachine\Core\FilesRepository\FilesystemHelper;
use DataMachine\Engine\Agents\AgentSubagentGraph;
use DataMachine\Engine\Bundle\AgentBundleDirectory;
use DataMachine\Engine\Bundle\AgentBundleAbilityService;
use DataMachine\Engine\Bundle\AgentBundleArrayAdapter;
use DataMachine\Engine\Bundle\AgentBundleArtifactRebase;
use DataMachine\Engine\Bundle\AgentBundleRunner;
use DataMachine\Engine\Bundle\BundleSource;
use DataMachine\Engine\Bundle\BundleSourceAuth;
use DataMachine\Engine\Bundle\BundleValidationException;

defined( 'ABSPATH' ) || exit;

class AgentAbilities {

	private static bool $registered     = false;
	private const ACTIVE_AGENT_META_KEY = 'datamachine_active_agent_slug';

	/**
	 * Register an ability, supporting late registration in headless runtimes.
	 *
	 * The public `wp_register_ability()` helper only works while
	 * `wp_abilities_api_init` is firing. That is the right path for normal
	 * requests, where this class hooks `registerAbilities()` onto the action
	 * before it fires.
	 *
	 * Some headless runtimes load Data Machine after WordPress has already
	 * booted through `wp-load.php` — which fires `init` and lazily initializes
	 * the abilities registry, completing the one-shot `wp_abilities_api_init`
	 * action — and only THEN include the plugin file. By the time this class is
	 * instantiated, the public registration window has already closed, so
	 * `wp_register_ability()` would `_doing_it_wrong()` and return null,
	 * leaving `datamachine/run-agent-bundle` unregistered for the runs that
	 * need it.
	 *
	 * WordPress core only enforces the lifecycle in the `wp_register_ability()`
	 * wrapper; `WP_Abilities_Registry::register()` itself has no such guard and
	 * is safe to call once the registry exists (after `init`). So when the
	 * action has already completed, register through the registry instance
	 * directly. The `is_registered()` guard keeps this idempotent.
	 *
	 * @param string $name Ability name.
	 * @param array  $args Ability arguments.
	 * @return \WP_Ability|null Registered ability, or null when registration is not currently possible.
	 */
	private static function registerAbility( string $name, array $args ): ?\WP_Ability {
		$args = AbilityRegistration::with_lazy_runtime( array( $name => $args ) )[ $name ];

		if ( doing_action( 'wp_abilities_api_init' ) ) {
			return \wp_register_ability( $name, $args );
		}

		// Late path: the init action has already fired (headless runtime
		// load order). Register through the registry instance directly, which
		// WordPress core permits any time after `init`.
		if ( ! did_action( 'wp_abilities_api_init' ) ) {
			return null;
		}

		$registry = \WP_Abilities_Registry::get_instance();
		if ( null === $registry || $registry->is_registered( $name ) ) {
			return null;
		}

		return $registry->register( $name, $args );
	}

	public function __construct() {
		if ( self::$registered ) {
			return;
		}

		if ( doing_action( 'wp_abilities_api_init' ) ) {
			// In-lifecycle: register now.
			$this->registerAbilities();
			self::$registered = true;
		} elseif ( ! did_action( 'wp_abilities_api_init' ) ) {
			// Pre-lifecycle: hook the init action.
			add_action( 'wp_abilities_api_init', array( $this, 'registerAbilities' ) );
			self::$registered = true;
		} else {
			// Post-lifecycle (headless runtime load order): the
			// init action has already fired before this plugin file was
			// included, so neither the in-lifecycle nor the hook path will run.
			// Register immediately via the late path in registerAbility().
			$this->registerAbilities();
			self::$registered = true;
		}
	}

	public function registerAbilities(): void {
		if ( class_exists( AbilityCategories::class ) ) {
			AbilityCategories::ensure_registered();
		}

		$register_callback = function () {
			AgentSkillAbilities::register( self::registerAbility( ... ) );

			self::registerAbility(
				'datamachine/export-agent',
				array(
					'label'               => 'Export Agent',
					'description'         => 'Export an agent as a portable bundle: a directory, a ZIP archive, or the bundle itself in the result.',
					'category'            => 'datamachine-agent',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'agent'        => array(
								'type'        => 'string',
								'description' => 'Agent slug or ID to export. Slugs are preferred.',
							),
							'agent_slug'   => array(
								'type'        => 'string',
								'description' => 'Agent slug to export. Prefer agent for new callers.',
							),
							'agent_id'     => array(
								'type'        => 'integer',
								'description' => 'Agent ID to export. Supported for compatibility; prefer agent slug.',
							),
							'profile'      => array(
								'type'        => 'string',
								'enum'        => array( 'share', 'move', 'backup', 'fork' ),
								'description' => 'What the bundle carries. share: identity, config, pipelines and flows. move: share plus memory, daily memory and the owner\'s USER.md, without saved credentials. backup: move plus saved credentials. fork: share without handler settings. Defaults to share.',
							),
							'destination'  => array(
								'type'        => 'string',
								'description' => 'Destination directory or ZIP file path. Defaults to <agent-slug>-bundle.',
							),
							'format'       => array(
								'type'        => 'string',
								'enum'        => array( 'directory', 'zip', 'inline' ),
								'description' => 'Output format. inline returns the bundle in the result, as datamachine/import-agent accepts it, and writes no file; it is not available for the backup profile, which carries saved credentials. Defaults to directory.',
							),
							'reproducible' => array(
								'type'        => 'boolean',
								'description' => 'Use stable export metadata and archive entry timestamps so unchanged state produces identical output.',
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success'      => array( 'type' => 'boolean' ),
							'path'         => array( 'type' => 'string' ),
							'format'       => array( 'type' => 'string' ),
							'bundle'       => array( 'type' => 'object' ),
							'profile'      => array( 'type' => 'string' ),
							'manifest'     => array( 'type' => 'object' ),
							'agent_id'     => array( 'type' => 'integer' ),
							'agent_slug'   => array( 'type' => 'string' ),
							'reproducible' => array( 'type' => 'boolean' ),
							'error'        => array( 'type' => 'string' ),
						),
					),
					'execute_callback'    => array( self::class, 'exportAgent' ),
					'permission_callback' => fn() => PermissionHelper::can( 'manage_agents' ),
					'meta'                => array(
						'show_in_rest'         => true,
						'datamachine_internal' => true,
					),
				)
			);

			self::registerAbility(
				'datamachine/rename-agent',
				array(
					'label'               => 'Rename Agent',
					'description'         => 'Rename an agent slug — updates database and moves filesystem directory',
					'category'            => 'datamachine-agent',
					'input_schema'        => array(
						'type'       => 'object',
						'required'   => array( 'old_slug', 'new_slug' ),
						'properties' => array(
							'old_slug' => array(
								'type'        => 'string',
								'description' => 'Current agent slug.',
							),
							'new_slug' => array(
								'type'        => 'string',
								'description' => 'New agent slug (sanitized automatically).',
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success'  => array( 'type' => 'boolean' ),
							'message'  => array( 'type' => 'string' ),
							'old_slug' => array( 'type' => 'string' ),
							'new_slug' => array( 'type' => 'string' ),
							'old_path' => array( 'type' => 'string' ),
							'new_path' => array( 'type' => 'string' ),
						),
					),
					'execute_callback'    => array( self::class, 'renameAgent' ),
					'permission_callback' => array( self::class, 'canRenameAgent' ),
					'meta'                => array(
						'show_in_rest'         => true,
						'datamachine_internal' => true,
					),
				)
			);

			self::registerAbility(
				'datamachine/list-agents',
				array(
					'label'               => 'List Agents',
					'description'         => 'List agents accessible to the caller. Defaults to the caller\'s own accessible agents; admins can escalate to all agents or query other users.',
					'category'            => 'datamachine-agent',
					'input_schema'        => array(
						'type'       => 'object',
						'default'    => array(),
						'properties' => array(
							'scope'        => array(
								'type'        => 'string',
								'enum'        => array( 'mine', 'all' ),
								'description' => '"mine" (default) returns agents the caller can access (owned + granted). "all" returns every agent on the site (admin-only).',
							),
							'user_id'      => array(
								'type'        => 'integer',
								'description' => 'Resolve accessible agents for this user instead of the caller. Non-admins are forced to themselves. Ignored when scope=all.',
							),
							'site_id'      => array(
								'type'        => 'integer',
								'description' => 'Filter by site_scope. Matches the exact site OR network-wide (NULL) agents. Defaults to current blog. 0 for the agents of every site.',
							),
							'include_role' => array(
								'type'        => 'boolean',
								'description' => 'When true, enriches each row with the resolved user\'s role on that agent.',
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success'           => array( 'type' => 'boolean' ),
							'active_agent_slug' => array( 'anyOf' => array( array( 'type' => 'string' ), array( 'type' => 'null' ) ) ),
							'agents'            => array(
								'type'  => 'array',
								'items' => array(
									'type'       => 'object',
									'properties' => array(
										'agent_id'    => array( 'type' => 'integer' ),
										'agent_slug'  => array( 'type' => 'string' ),
										'agent_name'  => array( 'type' => 'string' ),
										'owner_id'    => array( 'type' => 'integer' ),
										'site_scope'  => array( 'anyOf' => array( array( 'type' => 'integer' ), array( 'type' => 'null' ) ) ),
										'description' => array( 'type' => 'string' ),
										'is_owner'    => array( 'type' => 'boolean' ),
										'is_active'   => array( 'type' => 'boolean' ),
										'user_role'   => array( 'anyOf' => array( array( 'type' => 'string' ), array( 'type' => 'null' ) ) ),
									),
								),
							),
						),
					),
					'execute_callback'    => array( self::class, 'listAgents' ),
					'permission_callback' => fn() => PermissionHelper::can( 'use_tools' ) || PermissionHelper::can( 'create_own_agent' ) || PermissionHelper::can_manage(),
					'meta'                => array(
						'show_in_rest'         => true,
						'datamachine_internal' => true,
						'annotations'          => array( 'readonly' => true ),
					),
				)
			);

			self::registerAbility(
				'datamachine/get-active-agent',
				array(
					'label'               => 'Get Active Agent',
					'description'         => 'Return the current user\'s persisted active Data Machine agent preference, falling back to an unambiguous accessible agent.',
					'category'            => 'datamachine-agent',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'user_id' => array(
								'type'        => 'integer',
								'description' => 'Resolve active agent for this user. Non-admins are forced to themselves.',
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success'      => array( 'type' => 'boolean' ),
							'agent'        => array( 'anyOf' => array( array( 'type' => 'object' ), array( 'type' => 'null' ) ) ),
							'agent_slug'   => array( 'anyOf' => array( array( 'type' => 'string' ), array( 'type' => 'null' ) ) ),
							'source'       => array( 'type' => 'string' ),
							'needs_choice' => array( 'type' => 'boolean' ),
							'error'        => array( 'type' => 'string' ),
						),
					),
					'execute_callback'    => array( self::class, 'getActiveAgent' ),
					'permission_callback' => fn() => PermissionHelper::can( 'use_tools' ) || PermissionHelper::can( 'create_own_agent' ) || PermissionHelper::can_manage(),
					'meta'                => array(
						'show_in_rest'         => true,
						'datamachine_internal' => true,
					),
				)
			);

			self::registerAbility(
				'datamachine/set-active-agent',
				array(
					'label'               => 'Set Active Agent',
					'description'         => 'Persist the active Data Machine agent preference for a user after validating access.',
					'category'            => 'datamachine-agent',
					'input_schema'        => array(
						'type'       => 'object',
						'required'   => array( 'agent' ),
						'properties' => array(
							'agent'   => array(
								'type'        => 'string',
								'description' => 'Agent slug or ID to make active.',
							),
							'user_id' => array(
								'type'        => 'integer',
								'description' => 'Set active agent for this user. Non-admins are forced to themselves.',
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success'    => array( 'type' => 'boolean' ),
							'agent'      => array( 'type' => 'object' ),
							'agent_slug' => array( 'type' => 'string' ),
							'user_id'    => array( 'type' => 'integer' ),
							'error'      => array( 'type' => 'string' ),
						),
					),
					'execute_callback'    => array( self::class, 'setActiveAgent' ),
					'permission_callback' => fn() => PermissionHelper::can( 'use_tools' ) || PermissionHelper::can( 'create_own_agent' ) || PermissionHelper::can_manage(),
					'meta'                => array(
						'show_in_rest'         => true,
						'datamachine_internal' => true,
					),
				)
			);

			self::registerAbility(
				'datamachine/create-agent',
				array(
					'label'               => 'Create Agent',
					'description'         => 'Create a new agent identity with filesystem directory and owner access. Admins can create agents for any user. Non-admins with create_own_agent can create one agent for themselves.',
					'category'            => 'datamachine-agent',
					'input_schema'        => array(
						'type'       => 'object',
						'required'   => array( 'agent_slug' ),
						'properties' => array(
							'agent_slug' => array(
								'type'        => 'string',
								'description' => 'Unique agent slug (sanitized automatically).',
							),
							'agent_name' => array(
								'type'        => 'string',
								'description' => 'Display name (defaults to slug if omitted).',
							),
							'owner_id'   => array(
								'type'        => 'integer',
								'description' => 'WordPress user ID of the agent owner. Non-admins can only create agents for themselves (this field is ignored).',
							),
							'config'     => array(
								'type'        => 'object',
								'description' => 'Agent configuration object. Set human_facing to false to keep the agent out of chat apps and public discovery; it defaults to true for agents an administrator creates.',
							),
							'site_scope' => array(
								'anyOf'       => array( array( 'type' => 'integer' ), array( 'type' => 'null' ) ),
								'description' => 'Site scope for the agent. Omit or null for network-wide (resolves on every site); a blog ID scopes the agent to that single site. Default network-wide.',
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success'    => array( 'type' => 'boolean' ),
							'agent_id'   => array( 'type' => 'integer' ),
							'agent_slug' => array( 'type' => 'string' ),
							'agent_name' => array( 'type' => 'string' ),
							'owner_id'   => array( 'type' => 'integer' ),
							'agent_dir'  => array( 'type' => 'string' ),
							'site_scope' => array( 'anyOf' => array( array( 'type' => 'integer' ), array( 'type' => 'null' ) ) ),
							'message'    => array( 'type' => 'string' ),
							'error'      => array( 'type' => 'string' ),
						),
					),
					'execute_callback'    => array( self::class, 'createAgent' ),
					'permission_callback' => fn() => PermissionHelper::can_manage() || PermissionHelper::can( 'create_own_agent' ),
					'meta'                => array(
						'show_in_rest'         => true,
						'datamachine_internal' => true,
					),
				)
			);

			self::registerAbility(
				'datamachine/import-agent',
				array(
					'label'               => 'Import Agent',
					'description'         => 'Materialize a portable agent bundle from a local bundle directory, JSON file, or ZIP archive.',
					'category'            => 'datamachine-agent',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'source'      => array(
								'type'        => 'string',
								'description' => 'Bundle source: local path (directory, .zip, .json) or remote URL (HTTPS to a .zip/.json or a GitHub blob/tree/archive URL).',
							),
							'bundle'      => array(
								'anyOf'       => array( array( 'type' => 'object' ), array( 'type' => 'array' ) ),
								'description' => 'Already-parsed portable Data Machine agent bundle array.',
							),
							'slug'        => array(
								'type'        => 'string',
								'description' => 'Optional target agent slug override.',
							),
							'on_conflict' => array(
								'type'        => 'string',
								'enum'        => array( 'error', 'skip', 'upgrade' ),
								'description' => 'How to handle an existing target agent slug.',
							),
							'owner_id'    => array(
								'type'        => 'integer',
								'description' => 'WordPress user ID that should own the imported agent.',
							),
							'dry_run'     => array(
								'type'        => 'boolean',
								'description' => 'Validate and summarize without writing.',
							),
							'token'       => array(
								'type'        => 'string',
								'description' => 'Auth token for private archive downloads (e.g. GitHub PAT, GHE PAT). Used for this single resolve(); never persisted, never logged. Prefer token_env for repeated use.',
							),
							'token_env'   => array(
								'type'        => 'string',
								'description' => 'Environment variable (or PHP constant) name to read the auth token from. Used for this single resolve(); never persisted, never logged.',
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success'       => array( 'type' => 'boolean' ),
							'skipped'       => array( 'type' => 'boolean' ),
							'agent_id'      => array( 'type' => 'integer' ),
							'agent_slug'    => array( 'type' => 'string' ),
							'imported'      => array( 'type' => 'object' ),
							'auth_warnings' => array( 'type' => 'array' ),
							'summary'       => array( 'type' => 'object' ),
							'error'         => array( 'type' => 'string' ),
						),
					),
					'execute_callback'    => array( self::class, 'importAgent' ),
					'permission_callback' => array( self::class, 'canImportAgent' ),
					'meta'                => array(
						'show_in_rest'         => true,
						'datamachine_internal' => true,
					),
				)
			);

			self::registerAbility(
				'datamachine/list-agent-bundles',
				array(
					'label'               => 'List Agent Bundles',
					'description'         => 'List installed bundle-backed agents with template/source metadata.',
					'category'            => 'datamachine-agent',
					'input_schema'        => array(
						'type'    => 'object',
						'default' => array(),
					),
					'output_schema'       => array( 'type' => 'object' ),
					'execute_callback'    => array( self::class, 'listAgentBundles' ),
					'permission_callback' => fn() => PermissionHelper::can_manage(),
					'meta'                => array(
						'datamachine_internal' => true,
						'show_in_rest'         => true,
						'annotations'          => array(
							'readonly'   => true,
							'idempotent' => true,
						),
					),
				)
			);

			self::registerAbility(
				'datamachine/project-agent-graph',
				array(
					'label'               => 'Project Agent Graph',
					'description'         => 'Return the persisted coordinator graph, identity paths, and generic child runtime policy.',
					'category'            => 'datamachine-agent',
					'input_schema'        => array(
						'type'       => 'object',
						'required'   => array( 'slug' ),
						'properties' => array( 'slug' => array( 'type' => 'string' ) ),
					),
					'output_schema'       => array( 'type' => 'object' ),
					'execute_callback'    => array( self::class, 'projectAgentGraph' ),
					'permission_callback' => fn() => PermissionHelper::can( 'manage_agents' ),
					'meta'                => array(
						'datamachine_internal' => true,
						'show_in_rest'         => true,
						'annotations'          => array(
							'readonly'   => true,
							'idempotent' => true,
						),
					),
				)
			);

			self::registerAbility(
				'datamachine/inspect-agent-bundle',
				array(
					'label'               => 'Inspect Agent Bundle',
					'description'         => 'Load an agent bundle without writing and return projected package metadata plus host compatibility.',
					'category'            => 'datamachine-agent',
					'input_schema'        => self::bundleLifecycleInputSchema(),
					'output_schema'       => array( 'type' => 'object' ),
					'execute_callback'    => array( self::class, 'inspectAgentBundle' ),
					'permission_callback' => array( self::class, 'canAdministerAgents' ),
					'meta'                => array(
						'datamachine_internal' => true,
						'show_in_rest'         => true,
						'annotations'          => array(
							'readonly'   => true,
							'idempotent' => true,
						),
					),
				)
			);

			self::registerAbility(
				'datamachine/validate-agent-bundle',
				array(
					'label'               => 'Validate Agent Bundle',
					'description'         => 'Validate an agent bundle without writing and report unsupported host capabilities or artifact requirements.',
					'category'            => 'datamachine-agent',
					'input_schema'        => self::bundleLifecycleInputSchema(),
					'output_schema'       => array( 'type' => 'object' ),
					'execute_callback'    => array( self::class, 'validateAgentBundle' ),
					'permission_callback' => array( self::class, 'canAdministerAgents' ),
					'meta'                => array(
						'datamachine_internal' => true,
						'show_in_rest'         => true,
						'annotations'          => array(
							'readonly'   => true,
							'idempotent' => true,
						),
					),
				)
			);

			self::registerAbility(
				'datamachine/get-agent-bundle-status',
				array(
					'label'               => 'Get Agent Bundle Status',
					'description'         => 'Return installed bundle source/version metadata and tracked artifact state for an agent or bundle slug.',
					'category'            => 'datamachine-agent',
					'input_schema'        => array(
						'type'       => 'object',
						'required'   => array( 'slug' ),
						'properties' => array(
							'slug' => array(
								'type'        => 'string',
								'description' => 'Agent slug or installed bundle slug.',
							),
						),
					),
					'output_schema'       => array( 'type' => 'object' ),
					'execute_callback'    => array( self::class, 'getAgentBundleStatus' ),
					'permission_callback' => fn() => PermissionHelper::can_manage(),
					'meta'                => array(
						'datamachine_internal' => true,
						'show_in_rest'         => true,
						'annotations'          => array(
							'readonly'   => true,
							'idempotent' => true,
						),
					),
				)
			);

			self::registerAbility(
				'datamachine/plan-agent-bundle-upgrade',
				array(
					'label'               => 'Plan Agent Bundle Upgrade',
					'description'         => 'Build the canonical bundle upgrade plan, including clean updates, local overrides, warnings, and runtime drift.',
					'category'            => 'datamachine-agent',
					'input_schema'        => self::bundleLifecycleInputSchema(),
					'output_schema'       => array( 'type' => 'object' ),
					'execute_callback'    => array( self::class, 'planAgentBundleUpgrade' ),
					'permission_callback' => array( self::class, 'canAdministerAgents' ),
					'meta'                => array(
						'datamachine_internal' => true,
						'show_in_rest'         => true,
						'annotations'          => array(
							'readonly'   => true,
							'idempotent' => true,
						),
					),
				)
			);

			self::registerAbility(
				'datamachine/rebase-agent-bundle-artifacts',
				array(
					'label'               => 'Rebase Agent Bundle Artifacts',
					'description'         => 'Preview 3-way rebases for locally modified bundle artifacts using a named policy.',
					'category'            => 'datamachine-agent',
					'input_schema'        => self::bundleLifecycleInputSchema( true ),
					'output_schema'       => array( 'type' => 'object' ),
					'execute_callback'    => array( self::class, 'rebaseAgentBundleArtifacts' ),
					'permission_callback' => array( self::class, 'canAdministerAgents' ),
					'meta'                => array(
						'datamachine_internal' => true,
						'show_in_rest'         => true,
						'annotations'          => array(
							'readonly'   => true,
							'idempotent' => true,
						),
					),
				)
			);

			self::registerAbility(
				'datamachine/apply-agent-bundle-upgrade',
				array(
					'label'               => 'Apply Agent Bundle Upgrade',
					'description'         => 'Apply clean bundle artifact updates and stage local overrides as PendingActions.',
					'category'            => 'datamachine-agent',
					'input_schema'        => self::bundleLifecycleInputSchema( true ),
					'output_schema'       => array( 'type' => 'object' ),
					'execute_callback'    => array( self::class, 'applyAgentBundleUpgrade' ),
					'permission_callback' => array( self::class, 'canAdministerAgents' ),
					'meta'                => array(
						'show_in_rest'         => true,
						'datamachine_internal' => true,
					),
				)
			);

			self::registerAbility(
				'datamachine/adopt-agent-bundle',
				array(
					'label'               => 'Adopt Agent Bundle',
					'description'         => 'Bind an already-live agent to a bundle without re-importing: backfill portable_slug, write the bundle header, and seed the artifact ledger from current live state so later upgrades diff cleanly instead of duplicating.',
					'category'            => 'datamachine-agent',
					'input_schema'        => self::bundleLifecycleInputSchema(),
					'output_schema'       => array( 'type' => 'object' ),
					'execute_callback'    => array( self::class, 'adoptAgentBundle' ),
					'permission_callback' => array( self::class, 'canAdministerAgents' ),
					'meta'                => array(
						'show_in_rest'         => true,
						'datamachine_internal' => true,
					),
				)
			);

			self::registerAbility(
				'datamachine/resolve-agent-bundle-upgrade-action',
				array(
					'label'               => 'Resolve Agent Bundle Upgrade Action',
					'description'         => 'Accept a staged bundle upgrade PendingAction through the canonical bundle ability surface.',
					'category'            => 'datamachine-agent',
					'input_schema'        => array(
						'type'       => 'object',
						'required'   => array( 'pending_action_id' ),
						'properties' => array(
							'pending_action_id' => array( 'type' => 'string' ),
						),
					),
					'output_schema'       => array( 'type' => 'object' ),
					'execute_callback'    => array( self::class, 'resolveAgentBundleUpgradeAction' ),
					'permission_callback' => array( self::class, 'canAdministerAgents' ),
					'meta'                => array(
						'show_in_rest'         => true,
						'datamachine_internal' => true,
					),
				)
			);

			self::registerAbility(
				'datamachine/run-agent-bundle',
				array(
					'label'               => 'Run Agent Bundle',
					'description'         => 'Run a flow from a portable agent bundle as a headless ephemeral workflow without requiring callers to synthesize Data Machine internals.',
					'category'            => 'datamachine-agent',
					'input_schema'        => self::runAgentBundleInputSchema(),
					'output_schema'       => self::runAgentBundleOutputSchema(),
					'execute_callback'    => array( self::class, 'runAgentBundle' ),
					'permission_callback' => array( self::class, 'canAdministerAgents' ),
					'meta'                => array(
						'datamachine_internal' => true,
						'show_in_rest'         => true,
						'annotations'          => array(
							'readonly'    => false,
							'destructive' => false,
							'idempotent'  => false,
						),
					),
				)
			);

			self::registerAbility(
				'datamachine/get-agent',
				array(
					'label'               => 'Get Agent',
					'description'         => 'Retrieve a single agent by slug or ID with access grants and directory info, or the acting principal\'s own agent via me',
					'category'            => 'datamachine-agent',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'agent_slug' => array(
								'type'        => 'string',
								'description' => 'Agent slug (provide this or agent_id).',
							),
							'agent_id'   => array(
								'type'        => 'integer',
								'description' => 'Agent ID (provide this or agent_slug).',
							),
							'me'         => array(
								'type'        => 'boolean',
								'description' => 'Resolve the acting principal\'s own agent (agent-token context, else the user\'s default agent) and include site metadata. Ignored when agent, agent_slug, or agent_id is provided.',
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success' => array( 'type' => 'boolean' ),
							'agent'   => array( 'type' => 'object' ),
							'site'    => array(
								'type'       => 'object',
								'properties' => array(
									'site_url'  => array( 'type' => 'string' ),
									'site_name' => array( 'type' => 'string' ),
								),
							),
							'error'   => array( 'type' => 'string' ),
						),
					),
					'execute_callback'    => array( self::class, 'getAgent' ),
					'permission_callback' => array( self::class, 'canReadAgent' ),
					'meta'                => array(
						'datamachine_internal' => true,
						'show_in_rest'         => true,
						'annotations'          => array(
							'readonly'   => true,
							'idempotent' => true,
						),
					),
				)
			);

			self::registerAbility(
				'datamachine/update-agent',
				array(
					'label'               => 'Update Agent',
					'description'         => 'Update an agent’s name, configuration, tool limits or shared skill selection. Returns the updated agent.',
					'category'            => 'datamachine-agent',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'agent'        => array(
								'type'        => 'string',
								'description' => 'Agent slug or ID to update. Slugs are preferred.',
							),
							'agent_slug'   => array(
								'type'        => 'string',
								'description' => 'Agent slug to update. Prefer agent for new callers.',
							),
							'agent_id'     => array(
								'type'        => 'integer',
								'description' => 'Agent ID to update. Supported for compatibility; prefer agent slug.',
							),
							'agent_name'   => array(
								'type'        => 'string',
								'description' => 'New display name.',
							),
							'agent_config' => array(
								'type'        => 'object',
								'description' => 'New agent configuration (replaces existing config).',
							),
							'skill_policy' => array(
								'type'                 => 'object',
								'description'          => 'Shared skill selection: mode explicit and a list of allowed skill slugs. An empty object or allowed list clears it.',
								'additionalProperties' => false,
								'properties'           => array(
									'mode'    => array(
										'type' => 'string',
										'enum' => array( 'explicit' ),
									),
									'allowed' => array(
										'type'  => 'array',
										'items' => array( 'type' => 'string' ),
									),
								),
							),
							'tool_policy'  => array(
								'type'                 => 'object',
								'description'          => 'Tools the agent may use: allow only, or deny, the named tools and categories. An empty object removes the limits. The rest of its configuration is kept.',
								'additionalProperties' => false,
								'properties'           => array(
									'mode'       => array(
										'type' => 'string',
										'enum' => array( 'allow', 'deny' ),
									),
									'tools'      => array(
										'type'  => 'array',
										'items' => array( 'type' => 'string' ),
									),
									'categories' => array(
										'type'  => 'array',
										'items' => array( 'type' => 'string' ),
									),
								),
							),
							'human_facing' => array(
								'type'        => 'boolean',
								'description' => 'Whether chat apps list the agent. Its name and description become public; chatting still requires access.',
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success' => array( 'type' => 'boolean' ),
							'agent'   => array( 'type' => 'object' ),
							'error'   => array( 'type' => 'string' ),
						),
					),
					'execute_callback'    => array( self::class, 'updateAgent' ),
					'permission_callback' => array( self::class, 'canAdministerTargetAgent' ),
					'meta'                => array(
						'show_in_rest'         => true,
						'datamachine_internal' => true,
					),
				)
			);

			self::registerAbility(
				'datamachine/delete-agent',
				array(
					'label'               => 'Delete Agent',
					'description'         => 'Delete an agent record and access grants, optionally removing filesystem directory',
					'category'            => 'datamachine-agent',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'agent'        => array(
								'type'        => 'string',
								'description' => 'Agent slug or ID to delete. Slugs are preferred.',
							),
							'agent_slug'   => array(
								'type'        => 'string',
								'description' => 'Agent slug to delete. Prefer agent for new callers.',
							),
							'agent_id'     => array(
								'type'        => 'integer',
								'description' => 'Agent ID to delete. Supported for compatibility; prefer agent slug.',
							),
							'delete_files' => array(
								'type'        => 'boolean',
								'description' => 'Also delete filesystem directory and contents.',
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success'       => array( 'type' => 'boolean' ),
							'agent_id'      => array( 'type' => 'integer' ),
							'agent_slug'    => array( 'type' => 'string' ),
							'files_deleted' => array( 'type' => 'boolean' ),
							'message'       => array( 'type' => 'string' ),
							'error'         => array( 'type' => 'string' ),
						),
					),
					'execute_callback'    => array( self::class, 'deleteAgent' ),
					'permission_callback' => array( self::class, 'canAdministerTargetAgent' ),
					'meta'                => array(
						'show_in_rest'         => true,
						'datamachine_internal' => true,
					),
				)
			);

			self::registerAbility(
				'datamachine/prune-agents',
				array(
					'label'               => 'Prune Agents',
					'description'         => 'List or remove agent rows with zero references (no sessions, jobs, grants, files, or bundle config).',
					'category'            => 'datamachine-agent',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'dry_run' => array(
								'type'        => 'boolean',
								'description' => 'When true (default), list candidates without deleting.',
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success'       => array( 'type' => 'boolean' ),
							'dry_run'       => array( 'type' => 'boolean' ),
							'total'         => array( 'type' => 'integer' ),
							'count'         => array( 'type' => 'integer' ),
							'deleted_count' => array( 'type' => 'integer' ),
							'candidates'    => array( 'type' => 'array' ),
							'deleted'       => array( 'type' => 'array' ),
							'error'         => array( 'type' => 'string' ),
						),
					),
					'execute_callback'    => array( self::class, 'pruneAgents' ),
					'permission_callback' => array( self::class, 'canAdministerAgents' ),
					'meta'                => array(
						'show_in_rest'         => true,
						'datamachine_internal' => true,
					),
				)
			);

			self::registerAbility(
				'datamachine/grant-agent-audience-access',
				array(
					'label'               => 'Grant Agent Audience Access',
					'description'         => 'Grant a selected agent to an explicit non-user audience principal such as audience:public.',
					'category'            => 'datamachine-agent',
					'input_schema'        => array(
						'type'       => 'object',
						'required'   => array( 'agent', 'principal_id' ),
						'properties' => array(
							'agent'          => array(
								'type'        => 'string',
								'description' => 'Agent slug or ID to grant.',
							),
							'principal_type' => array(
								'type'        => 'string',
								'description' => 'Principal type. Defaults to audience.',
							),
							'principal_id'   => array(
								'type'        => 'string',
								'description' => 'Principal identifier, such as public or organization-member.',
							),
							'role'           => array(
								'type'        => 'string',
								'enum'        => array( 'admin', 'operator', 'viewer' ),
								'description' => 'Access role. Defaults to operator.',
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success' => array( 'type' => 'boolean' ),
							'grant'   => array( 'type' => 'object' ),
							'error'   => array( 'type' => 'string' ),
						),
					),
					'execute_callback'    => array( self::class, 'grantAgentAudienceAccess' ),
					'permission_callback' => array( self::class, 'canAdministerTargetAgent' ),
					'meta'                => array(
						'show_in_rest'         => true,
						'datamachine_internal' => true,
					),
				)
			);
		};

		if ( doing_action( 'wp_abilities_api_init' ) ) {
			$register_callback();
		} elseif ( ! did_action( 'wp_abilities_api_init' ) ) {
			add_action( 'wp_abilities_api_init', $register_callback );
		} else {
			$register_callback();
		}
	}

	/**
	 * Rename an agent — update DB slug and move filesystem directory.
	 *
	 * @param array $input Input parameters with old_slug and new_slug.
	 * @return array Result.
	 */
	public static function renameAgent( array $input ): array|\WP_Error {
		$old_slug = sanitize_title( $input['old_slug'] );
		$new_slug = sanitize_title( $input['new_slug'] );

		if ( $old_slug === $new_slug ) {
			return new \WP_Error(
				'invalid_agent_slug',
				'Old and new slugs are identical.',
				array(
					'status'   => 400,
					'old_slug' => $old_slug,
					'new_slug' => $new_slug,
				)
			);
		}

		if ( empty( $new_slug ) ) {
			return new \WP_Error( 'invalid_agent_slug', 'New slug cannot be empty.', array( 'status' => 400 ) );
		}

		$agents_repo = new Agents();

		// Validate source exists.
		$existing = $agents_repo->get_by_slug( $old_slug );

		if ( ! $existing ) {
			return new \WP_Error(
				'agent_not_found',
				sprintf( 'Agent with slug "%s" not found.', $old_slug ),
				array(
					'status'   => 404,
					'old_slug' => $old_slug,
				)
			);
		}

		// Validate target is free.
		$conflict = $agents_repo->get_by_slug( $new_slug );

		if ( $conflict ) {
			return new \WP_Error(
				'agent_slug_conflict',
				sprintf( 'An agent with slug "%s" already exists.', $new_slug ),
				array(
					'status'   => 409,
					'new_slug' => $new_slug,
				)
			);
		}

		$agent_id          = (int) $existing['agent_id'];
		$directory_manager = new DirectoryManager();
		$old_path          = $directory_manager->get_agent_identity_directory( $old_slug );
		$new_path          = $directory_manager->get_agent_identity_directory( $new_slug );

		// Move directory first — easier to roll back than a DB change.
		$dir_moved = false;

		if ( is_dir( $old_path ) ) {
			if ( is_dir( $new_path ) ) {
				return new \WP_Error(
					'agent_directory_conflict',
					sprintf( 'Target directory "%s" already exists.', $new_path ),
					array(
						'status'   => 409,
						'old_slug' => $old_slug,
						'new_slug' => $new_slug,
						'old_path' => $old_path,
						'new_path' => $new_path,
					)
				);
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			$dir_moved = rename( $old_path, $new_path );

			if ( ! $dir_moved ) {
				return new \WP_Error(
					'agent_directory_move_failed',
					sprintf( 'Failed to move directory from "%s" to "%s".', $old_path, $new_path ),
					array(
						'status'   => 500,
						'old_slug' => $old_slug,
						'new_slug' => $new_slug,
						'old_path' => $old_path,
						'new_path' => $new_path,
					)
				);
			}
		}

		// Update database.
		$db_ok = $agents_repo->update_slug( $agent_id, $new_slug );

		if ( ! $db_ok ) {
			// Roll back directory move.
			if ( $dir_moved ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
				rename( $new_path, $old_path );
			}

			return new \WP_Error(
				'agent_rename_failed',
				'Database update failed. Directory change reverted.',
				array(
					'status'   => 500,
					'old_slug' => $old_slug,
					'new_slug' => $new_slug,
					'old_path' => $old_path,
					'new_path' => $new_path,
				)
			);
		}

		return array(
			'success'  => true,
			'message'  => sprintf(
				'Agent renamed from "%s" to "%s".%s',
				$old_slug,
				$new_slug,
				$dir_moved ? ' Directory moved.' : ' No directory to move.'
			),
			'old_slug' => $old_slug,
			'new_slug' => $new_slug,
			'old_path' => $old_path,
			'new_path' => $new_path,
		);
	}

	/**
	 * List registered agents, scoped to the current site.
	 *
	 * On multisite, returns agents with site_scope matching the current blog_id
	 * OR site_scope IS NULL (network-wide). This mirrors WordPress core's default
	 * of scoping user queries to the current site via wp_N_capabilities meta.
	 *
	 * @since 0.38.0
	 * @since 0.57.0 Added site_scope filtering and site_scope in output.
	 *
	 * @param array $input Input parameters (unused).
	 * @return array Result.
	 */
	public static function listAgents( array $input ): array|\WP_Error {
		// ---- Parameter resolution ----------------------------------------
		$scope             = isset( $input['scope'] ) ? (string) $input['scope'] : 'mine';
		$requested_user_id = isset( $input['user_id'] ) ? (int) $input['user_id'] : 0;
		$site_id           = isset( $input['site_id'] ) ? (int) $input['site_id'] : get_current_blog_id();
		$include_role      = ! empty( $input['include_role'] );
		$is_limited        = PermissionHelper::is_limited_to_site();
		if ( $is_limited ) {
			$site_id = get_current_blog_id();
		}

		if ( ! in_array( $scope, array( 'mine', 'all' ), true ) ) {
			return new \WP_Error(
				'invalid_agent_scope',
				'Invalid scope. Allowed values: "mine", "all".',
				array(
					'status' => 400,
					'scope'  => $scope,
				)
			);
		}

		$is_admin  = PermissionHelper::can_manage();
		$caller_id = PermissionHelper::acting_user_id();

		// ---- Escalation checks -------------------------------------------
		if ( 'all' === $scope && ! $is_admin ) {
			return new \WP_Error(
				'agent_scope_forbidden',
				'scope=all requires admin privileges.',
				array(
					'status' => 403,
					'scope'  => $scope,
				)
			);
		}

		// Non-admins are always forced to self. Admin omitting user_id also
		// defaults to self (the intuitive "show me MY accessible agents").
		if ( $requested_user_id > 0 && $requested_user_id !== $caller_id && ! $is_admin ) {
			return new \WP_Error(
				'agent_user_scope_forbidden',
				'Querying another user\'s agents requires admin privileges.',
				array(
					'status'  => 403,
					'user_id' => $requested_user_id,
				)
			);
		}

		$target_user_id = $requested_user_id > 0 ? $requested_user_id : $caller_id;

		$agents_repo = new Agents();
		$access_repo = new AgentAccess();

		// ---- Resolve candidate rows --------------------------------------
		if ( 'all' === $scope ) {
			// Admin firehose: all agents on the requested site.
			$candidates = $agents_repo->get_all( $site_id > 0 ? array( 'site_id' => $site_id ) : array() );
		} else {
			if ( $target_user_id <= 0 ) {
				return array(
					'success'           => true,
					'active_agent_slug' => null,
					'agents'            => array(),
				);
			}

			// Union of agents the target user OWNS plus agents they have
			// ACCESS GRANTS to. The owner relationship lives on
			// datamachine_agents.owner_id, not on agent_access, so merging
			// both sides is the only way to get the complete picture.
			$owned        = $agents_repo->get_all_by_owner_id( $target_user_id );
			$owned_ids    = array_map( static fn( $a ) => (int) $a['agent_id'], $owned );
			$granted_ids  = array_map( 'intval', $access_repo->get_agent_ids_for_user( $target_user_id ) );
			$extra_ids    = array_values( array_diff( $granted_ids, $owned_ids ) );
			$granted_rows = ! empty( $extra_ids ) ? $agents_repo->get_agents_by_ids( $extra_ids ) : array();

			$candidates = array_merge( $owned, $granted_rows );

			// Site scoping: match the requested site OR network-wide (NULL).
			$candidates = array_values(
				array_filter(
					$candidates,
					static function ( $row ) use ( $site_id ) {
						$scope_value = $row['site_scope'] ?? null;
						return $site_id <= 0 || null === $scope_value || (int) $scope_value === $site_id;
					}
				)
			);
		}

		// ---- Final access gate (mine only) -------------------------------
		//
		// When listing the caller's OWN agents, defence-in-depth: run each
		// row through can_access_agent() so the filter `datamachine_can_access_agent`
		// still has the final say. When the admin queries another user via
		// `user_id`, this gate is skipped — the admin permission check above
		// is authoritative and we must not accidentally filter out agents
		// the target user can actually access.
		// Someone who administers only this site is held to it for every listing.
		if ( $is_limited || ( 'mine' === $scope && $target_user_id === $caller_id ) ) {
			$candidates = array_values(
				array_filter(
					$candidates,
					static fn( $row ) => PermissionHelper::can_access_agent( (int) $row['agent_id'] )
				)
			);
		}

		$active            = self::resolve_active_agent_for_user( $target_user_id, $candidates, 'all' !== $scope );
		$active_agent_slug = $active['agent'] ? (string) $active['agent']['agent_slug'] : null;

		// ---- Role enrichment (optional) ----------------------------------
		// Computed against $target_user_id so `include_role=true` reflects
		// the resolved user's role even when an admin queries on their behalf.
		$agents = array();

		foreach ( $candidates as $row ) {
			$agent_id    = (int) $row['agent_id'];
			$owner_id    = (int) $row['owner_id'];
			$config      = is_array( $row['agent_config'] ?? null ) ? $row['agent_config'] : array();
			$description = isset( $config['description'] ) ? (string) $config['description'] : '';

			$item = array(
				'agent_id'    => $agent_id,
				'agent_slug'  => (string) $row['agent_slug'],
				'agent_name'  => (string) $row['agent_name'],
				'owner_id'    => $owner_id,
				'site_scope'  => isset( $row['site_scope'] ) ? (int) $row['site_scope'] : null,
				'description' => $description,
				'is_owner'    => $target_user_id > 0 && $owner_id === $target_user_id,
				'is_active'   => null !== $active_agent_slug && (string) $row['agent_slug'] === $active_agent_slug,
			);

			if ( $include_role ) {
				if ( $target_user_id > 0 && $owner_id === $target_user_id ) {
					$item['user_role'] = 'admin';
				} elseif ( $target_user_id > 0 ) {
					$grant             = $access_repo->get_access( (string) $agent_id, $target_user_id );
					$item['user_role'] = $grant instanceof \WP_Agent_Access_Grant ? $grant->role : null;
				} else {
					$item['user_role'] = null;
				}
			}

			$agents[] = $item;
		}

		return array(
			'success'           => true,
			'active_agent_slug' => $active_agent_slug,
			'agents'            => $agents,
		);
	}

	/**
	 * Return a user's active agent preference with safe fallback metadata.
	 *
	 * @param array $input Ability input.
	 * @return array<string,mixed>
	 */
	public static function getActiveAgent( array $input ): array|\WP_Error {
		$target_user_id = self::resolve_active_agent_user_id( isset( $input['user_id'] ) ? (int) $input['user_id'] : 0 );
		if ( is_wp_error( $target_user_id ) ) {
			return $target_user_id;
		}

		$active = self::resolve_active_agent_for_user( $target_user_id );

		return array(
			'success'      => true,
			'agent'        => $active['agent'] ? self::format_active_agent_row( $active['agent'], $target_user_id ) : null,
			'agent_slug'   => $active['agent'] ? (string) $active['agent']['agent_slug'] : null,
			'source'       => $active['source'],
			'needs_choice' => (bool) $active['needs_choice'],
		);
	}

	/**
	 * Persist a user's active agent preference after validating access.
	 *
	 * @param array $input Ability input.
	 * @return array<string,mixed>
	 */
	public static function setActiveAgent( array $input ): array|\WP_Error {
		$target_user_id = self::resolve_active_agent_user_id( isset( $input['user_id'] ) ? (int) $input['user_id'] : 0 );
		if ( is_wp_error( $target_user_id ) ) {
			return $target_user_id;
		}

		$agent_id = self::resolve_agent_input_id( array( 'agent' => (string) ( $input['agent'] ?? '' ) ) );
		if ( is_wp_error( $agent_id ) ) {
			return $agent_id;
		}

		$agents_repo = new Agents();
		$agent       = $agents_repo->get_agent( $agent_id );
		if ( ! $agent ) {
			return new \WP_Error(
				'agent_not_found',
				'Agent not found.',
				array(
					'status'   => 404,
					'agent_id' => $agent_id,
				)
			);
		}

		if ( ! self::user_can_access_agent_row( $target_user_id, $agent ) ) {
			return new \WP_Error(
				'agent_access_denied',
				sprintf( 'User %d cannot access agent "%s".', $target_user_id, (string) $agent['agent_slug'] ),
				array(
					'status'     => 403,
					'user_id'    => $target_user_id,
					'agent_id'   => $agent_id,
					'agent_slug' => (string) $agent['agent_slug'],
				)
			);
		}

		update_user_meta( $target_user_id, self::ACTIVE_AGENT_META_KEY, (string) $agent['agent_slug'] );

		return array(
			'success'    => true,
			'agent'      => self::format_active_agent_row( $agent, $target_user_id ),
			'agent_slug' => (string) $agent['agent_slug'],
			'user_id'    => $target_user_id,
		);
	}

	/**
	 * Resolve which user an active-agent ability may act on.
	 *
	 * @param int $requested_user_id Requested user ID, or zero for caller.
	 * @return int|\WP_Error
	 */
	private static function resolve_active_agent_user_id( int $requested_user_id ): int|\WP_Error {
		$caller_id = PermissionHelper::acting_user_id();
		$is_admin  = PermissionHelper::can_manage();

		if ( $requested_user_id > 0 && $requested_user_id !== $caller_id && ! $is_admin ) {
			return new \WP_Error(
				'forbidden_user',
				'Changing another user\'s active agent requires admin privileges.',
				array(
					'status'  => 403,
					'user_id' => $requested_user_id,
				)
			);
		}

		$target_user_id = $requested_user_id > 0 ? $requested_user_id : $caller_id;
		if ( $target_user_id <= 0 ) {
			return new \WP_Error( 'missing_user', 'Could not determine acting user.', array( 'status' => 403 ) );
		}

		return $target_user_id;
	}

	/**
	 * Resolve active agent row from persisted preference or safe fallback.
	 *
	 * A persisted slug that no longer resolves to an accessible agent is treated
	 * as "no active agent": the stale pointer is cleared so that later read paths
	 * (and any external resolver that reads this meta) cannot re-materialize a
	 * pruned agent identity.
	 *
	 * @param int        $user_id               User ID.
	 * @param array|null $candidates            Optional accessible agent rows.
	 * @param bool       $allow_single_fallback Whether a single candidate should become active by default.
	 * @return array{agent: array|null, source: string, needs_choice: bool}
	 */
	private static function resolve_active_agent_for_user( int $user_id, ?array $candidates = null, bool $allow_single_fallback = true ): array {
		$candidates = null === $candidates ? self::get_accessible_agent_rows_for_user( $user_id ) : array_values( $candidates );
		$stored     = self::get_active_agent_slug_for_user( $user_id );

		if ( '' !== $stored ) {
			$matched = false;
			foreach ( $candidates as $row ) {
				if ( (string) ( $row['agent_slug'] ?? '' ) === $stored && self::user_can_access_agent_row( $user_id, $row ) ) {
					$matched = true;
					return array(
						'agent'        => $row,
						'source'       => 'preference',
						'needs_choice' => false,
					);
				}
			}

			if ( ! $matched ) {
				self::clear_active_agent_slug_for_user( $user_id );
			}
		}

		if ( $allow_single_fallback && 1 === count( $candidates ) ) {
			return array(
				'agent'        => $candidates[0],
				'source'       => 'single_accessible_agent',
				'needs_choice' => false,
			);
		}

		return array(
			'agent'        => null,
			'source'       => '' !== $stored ? 'invalid_preference' : 'none',
			'needs_choice' => count( $candidates ) > 1,
		);
	}

	/**
	 * Read the persisted active agent slug for a user.
	 *
	 * Existence and access are validated by resolve_active_agent_for_user(),
	 * which also clears stale metadata while retaining its diagnostic source.
	 *
	 * @param int $user_id User ID.
	 * @return string
	 */
	private static function get_active_agent_slug_for_user( int $user_id ): string {
		$stored = get_user_meta( $user_id, self::ACTIVE_AGENT_META_KEY, true );
		$slug   = is_string( $stored ) ? sanitize_title( $stored ) : '';
		if ( '' === $slug ) {
			return '';
		}

		return $slug;
	}

	/**
	 * Clear a user's persisted active agent preference.
	 *
	 * @param int $user_id User ID.
	 * @return void
	 */
	private static function clear_active_agent_slug_for_user( int $user_id ): void {
		if ( $user_id > 0 ) {
			delete_user_meta( $user_id, self::ACTIVE_AGENT_META_KEY );
		}
	}

	/**
	 * Build accessible agent rows for a user from ownership plus grants.
	 *
	 * @param int $user_id User ID.
	 * @return array<int,array<string,mixed>>
	 */
	private static function get_accessible_agent_rows_for_user( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}

		$agents_repo  = new Agents();
		$access_repo  = new AgentAccess();
		$owned        = $agents_repo->get_all_by_owner_id( $user_id );
		$owned_ids    = array_map( static fn( $agent ) => (int) $agent['agent_id'], $owned );
		$granted_ids  = array_map( 'intval', $access_repo->get_agent_ids_for_user( $user_id ) );
		$extra_ids    = array_values( array_diff( $granted_ids, $owned_ids ) );
		$granted_rows = ! empty( $extra_ids ) ? $agents_repo->get_agents_by_ids( $extra_ids ) : array();

		return array_values( array_filter( array_merge( $owned, $granted_rows ), static fn( $row ) => is_array( $row ) ) );
	}

	/**
	 * Check whether a user can access an agent row without changing acting context.
	 *
	 * @param int   $user_id User ID.
	 * @param array $agent   Agent row.
	 * @return bool
	 */
	private static function user_can_access_agent_row( int $user_id, array $agent ): bool {
		$agent_id = (int) ( $agent['agent_id'] ?? 0 );
		if ( $user_id <= 0 || $agent_id <= 0 ) {
			return false;
		}

		if ( (int) ( $agent['owner_id'] ?? 0 ) === $user_id ) {
			return true;
		}

		$grant      = ( new AgentAccess() )->get_access( (string) $agent_id, $user_id );
		$can_access = $grant instanceof \WP_Agent_Access_Grant && $grant->role_meets( 'viewer' );

		return (bool) apply_filters( 'datamachine_can_access_agent', $can_access, $agent_id, $user_id, 'viewer' );
	}

	/**
	 * Format active agent payload for ability responses.
	 *
	 * @param array $agent   Agent row.
	 * @param int   $user_id User ID.
	 * @return array<string,mixed>
	 */
	private static function format_active_agent_row( array $agent, int $user_id ): array {
		$config = is_array( $agent['agent_config'] ?? null ) ? $agent['agent_config'] : array();

		return array(
			'agent_id'    => (int) $agent['agent_id'],
			'agent_slug'  => (string) $agent['agent_slug'],
			'agent_name'  => (string) $agent['agent_name'],
			'owner_id'    => (int) $agent['owner_id'],
			'site_scope'  => isset( $agent['site_scope'] ) ? (int) $agent['site_scope'] : null,
			'description' => isset( $config['description'] ) ? (string) $config['description'] : '',
			'is_owner'    => (int) $agent['owner_id'] === $user_id,
			'is_active'   => true,
		);
	}

	/**
	 * Import an agent bundle through the generic ability surface.
	 *
	 * @param array $input Import parameters.
	 * @return array<string,mixed>
	 */
	public static function importAgent( array $input ): array|\WP_Error {
		$has_inline_bundle = isset( $input['bundle'] ) && is_array( $input['bundle'] );
		$source            = trim( (string) ( $input['source'] ?? '' ) );
		$is_agent_admin    = PermissionHelper::can_administer_agents();

		// Reading local paths, remote archives, and environment-held
		// credentials is reserved for agent administrators. Everyone else
		// imports an inline bundle.
		if ( ! $is_agent_admin && ( ( ! $has_inline_bundle && '' !== $source ) || '' !== trim( (string) ( $input['token_env'] ?? '' ) ) || '' !== trim( (string) ( $input['token'] ?? '' ) ) ) ) {
			return new \WP_Error(
				'agent_import_source_forbidden',
				'Importing from a bundle source requires agent administrator access. Pass an inline bundle instead.',
				array( 'status' => 403 )
			);
		}
		if ( ! $has_inline_bundle && '' === $source ) {
			return new \WP_Error(
				'invalid_agent_bundle_source',
				'Bundle source or inline bundle is required.',
				array(
					'status'      => 400,
					'source'      => $source,
					'diagnostics' => self::bundle_source_import_diagnostics( $source ),
				)
			);
		}

		$resolved = null;
		$revision = null;
		$bundle   = $has_inline_bundle ? $input['bundle'] : null;
		if ( ! $has_inline_bundle ) {
			$context  = self::build_resolve_context( $input );
			$resolved = BundleSource::resolve( $source, $context );
			if ( is_wp_error( $resolved ) ) {
				return new \WP_Error(
					$resolved->get_error_code(),
					$resolved->get_error_message(),
					array_merge(
						array(
							'status'      => 400,
							'source'      => $source,
							'diagnostics' => self::bundle_source_import_diagnostics( $source ),
						),
						is_array( $resolved->get_error_data() ) ? $resolved->get_error_data() : array()
					)
				);
			}

			// Snapshot the revision before any nested resolve() call could
			// reset it.
			$revision = BundleSource::is_remote( $source ) ? BundleSource::last_resolved_revision() : null;
		}

		$on_conflict = (string) ( $input['on_conflict'] ?? 'error' );
		if ( ! in_array( $on_conflict, array( 'error', 'skip', 'upgrade' ), true ) ) {
			if ( null !== $resolved ) {
				BundleSource::cleanup( $resolved, $source );
			}
			return new \WP_Error(
				'invalid_agent_conflict_mode',
				'on_conflict must be one of: error, skip, upgrade.',
				array(
					'status'      => 400,
					'on_conflict' => $on_conflict,
				)
			);
		}

		// Only agent administrators choose the owner; everyone else imports
		// as themselves (which also scopes any USER.md template to them).
		$owner_id = $is_agent_admin
			? self::resolve_import_owner_id( isset( $input['owner_id'] ) ? (int) $input['owner_id'] : 0 )
			: PermissionHelper::acting_user_id();
		if ( $owner_id <= 0 ) {
			if ( null !== $resolved ) {
				BundleSource::cleanup( $resolved, $source );
			}
			return new \WP_Error(
				'agent_owner_unresolved',
				'Unable to resolve import owner. Pass owner_id, authenticate as a user, or set datamachine_default_owner_id.',
				array(
					'status'   => 403,
					'owner_id' => $owner_id,
				)
			);
		}

		$bundler = new AgentBundler();
		if ( null !== $resolved ) {
			$bundle = self::load_import_bundle( $bundler, $resolved );

			// from_zip() extracts to its own tempdir and from_json() reads
			// the file into memory, so the resolver's temp file is safe to
			// remove now (success or failure of parse).
			BundleSource::cleanup( $resolved, $source );
		}

		if ( ! is_array( $bundle ) ) {
			return new \WP_Error(
				'agent_bundle_parse_failed',
				'Failed to parse bundle. Use a bundle directory, .json file, or .zip archive.',
				array(
					'status'      => 400,
					'source'      => $source,
					'diagnostics' => $has_inline_bundle ? array() : self::bundle_source_import_diagnostics( $source ),
				)
			);
		}

		// Stamp the original remote source so installed bundle metadata
		// records where this came from. source_revision is best-effort
		// from the response ETag for GitHub archives (#1830).
		if ( ! $has_inline_bundle && BundleSource::is_remote( $source ) && empty( $bundle['source_ref'] ) ) {
			$bundle['source_ref'] = $source;
		}
		if ( null !== $revision && empty( $bundle['source_revision'] ) ) {
			$bundle['source_revision'] = $revision;
		}

		$slug = sanitize_title( (string) ( $bundle['agent']['agent_slug'] ?? '' ) );
		if ( isset( $input['slug'] ) && '' !== trim( (string) $input['slug'] ) ) {
			$slug = sanitize_title( (string) $input['slug'] );
		}
		if ( isset( $input['slug'] ) && '' !== $slug ) {
			$bundle['agent']['agent_slug'] = $slug;
		}
		$existing = $slug ? ( new Agents() )->get_by_slug( $slug ) : null;

		$auth_resolution = self::resolve_import_auth_refs( $bundle );
		$bundle          = $auth_resolution['bundle'];
		$auth_warnings   = $auth_resolution['warnings'];

		$existing_visible = $existing && ( $is_agent_admin || PermissionHelper::can_access_agent( (int) $existing['agent_id'] ) );

		if ( $existing && 'skip' === $on_conflict ) {
			$skipped = array(
				'success'       => true,
				'skipped'       => true,
				'agent_slug'    => $slug,
				'auth_warnings' => $auth_warnings,
				'message'       => sprintf( 'Agent "%s" already exists; import skipped.', $slug ),
			);
			if ( $existing_visible ) {
				$skipped = array( 'agent_id' => (int) $existing['agent_id'] ) + $skipped;
			}
			return $skipped;
		}

		if ( $existing && 'upgrade' !== $on_conflict ) {
			$conflict_data = array(
				'status'     => 409,
				'agent_slug' => $slug,
			);
			if ( $existing_visible ) {
				$conflict_data = array( 'agent_id' => (int) $existing['agent_id'] ) + $conflict_data;
			}
			return new \WP_Error(
				'agent_slug_conflict',
				sprintf( 'Agent slug "%s" already exists. Use on_conflict=skip to no-op, on_conflict=upgrade to reconcile bundle artifacts, or import with a new slug.', $slug ),
				$conflict_data
			);
		}

		// Upgrading writes into existing agents (the coordinator and any
		// subagents named by the bundle). Non-administrators may only write
		// into agents they own or hold an admin grant for.
		if ( ! $is_agent_admin ) {
			$target_error = self::import_target_access_error( $bundle, $slug, $existing ? $existing : null );
			if ( null !== $target_error ) {
				return $target_error;
			}
		}

		$result = $bundler->import(
			$bundle,
			null,
			$owner_id,
			! empty( $input['dry_run'] ),
			array(
				'is_upgrade'        => 'upgrade' === $on_conflict,
				'reconcile_runtime' => 'upgrade' === $on_conflict,
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( empty( $result['success'] ) ) {
			$result['auth_warnings'] = $auth_warnings;
			$code                    = sanitize_key( (string) ( $result['error_code'] ?? 'agent_import_failed' ) );
			$status                  = 500;
			if ( str_contains( $code, 'invalid' ) || 'install_unsupported_capabilities' === $code ) {
				$status = 400;
			} elseif ( str_contains( $code, 'collision' ) || str_contains( $code, 'mismatch' ) || str_contains( $code, 'local_modified' ) ) {
				$status = 409;
			}

			return new \WP_Error(
				$code,
				(string) ( $result['error'] ?? 'Failed to import agent bundle.' ),
				array_merge( $result, array( 'status' => $status ) )
			);
		}

		$summary  = is_array( $result['summary'] ?? null ) ? $result['summary'] : array();
		$imported = array(
			'pipelines' => (int) ( $summary['pipelines_imported'] ?? 0 ),
			'flows'     => (int) ( $summary['flows_imported'] ?? 0 ),
			'files'     => (int) ( $summary['files'] ?? 0 ),
		);

		$agent_id = (int) ( $summary['agent_id'] ?? 0 );
		if ( ! $existing && $agent_id > 0 && PermissionHelper::is_limited_to_site() ) {
			( new Agents() )->update_agent( $agent_id, array( 'site_scope' => get_current_blog_id() ) );
		}
		$result['agent_id']      = $agent_id;
		$result['agent_slug']    = (string) ( $summary['agent_slug'] ?? $slug );
		$result['imported']      = $imported;
		$result['auth_warnings'] = $auth_warnings;

		return $result;
	}

	/**
	 * List installed bundle-backed agents through the canonical bundle ability contract.
	 *
	 * @param array $input Ability input.
	 * @return array<string,mixed>
	 */
	public static function listAgentBundles( array $input = array() ): array {
		unset( $input );
		$response            = self::bundleLifecycleService()->list_installed();
		$response['bundles'] = array_values(
			array_filter(
				$response['bundles'],
				static fn( array $bundle ): bool => PermissionHelper::can_access_agent( (int) $bundle['agent_id'] )
			)
		);

		return $response;
	}

	/** @return array<string,mixed> */
	public static function projectAgentGraph( array $input ): array {
		$slug = (string) ( $input['slug'] ?? '' );
		if ( PermissionHelper::is_limited_to_site() ) {
			$agent = ( new Agents() )->get_by_slug( sanitize_title( $slug ) );
			if ( $agent && ! PermissionHelper::can_access_agent( (int) $agent['agent_id'], 'admin' ) ) {
				$slug = '';
			}
		}
		return \DataMachine\Engine\Agents\PersistedAgentGraphProjector::project( $slug );
	}

	/**
	 * Return installed bundle status for an agent or bundle slug.
	 *
	 * @param array $input Ability input.
	 * @return array<string,mixed>
	 */
	public static function getAgentBundleStatus( array $input ): array {
		$status   = self::bundleLifecycleService()->status( (string) ( $input['slug'] ?? '' ) );
		$agent_id = (int) ( $status['agent_id'] ?? 0 );
		if ( $agent_id > 0 && ! PermissionHelper::can_access_agent( $agent_id, 'admin' ) ) {
			return array(
				'success' => false,
				'error'   => 'Installed bundle not found.',
			);
		}

		return $status;
	}

	/**
	 * Inspect a bundle without writing runtime state.
	 *
	 * @param array $input Ability input.
	 * @return array<string,mixed>
	 */
	public static function inspectAgentBundle( array $input ): array {
		return self::bundleLifecycleService()->inspect( $input );
	}

	/**
	 * Validate a bundle without writing runtime state.
	 *
	 * @param array $input Ability input.
	 * @return array<string,mixed>
	 */
	public static function validateAgentBundle( array $input ): array {
		return self::bundleLifecycleService()->validate( $input );
	}

	/**
	 * Build a canonical bundle upgrade plan.
	 *
	 * @param array $input Ability input.
	 * @return array<string,mixed>
	 */
	public static function planAgentBundleUpgrade( array $input ): array {
		return self::bundleLifecycleService()->plan( $input );
	}

	/**
	 * Preview 3-way rebases for locally modified bundle artifacts.
	 *
	 * @param array $input Ability input.
	 * @return array<string,mixed>
	 */
	public static function rebaseAgentBundleArtifacts( array $input ): array {
		return self::bundleLifecycleService()->rebase( $input );
	}

	/**
	 * Apply clean bundle upgrades and stage approval-required changes.
	 *
	 * @param array $input Ability input.
	 * @return array<string,mixed>
	 */
	public static function applyAgentBundleUpgrade( array $input ): array {
		return self::bundleLifecycleService()->upgrade( $input );
	}

	/**
	 * Reconcile every installed bundle-backed agent against its on-disk manifest.
	 *
	 * @param array $input Ability input.
	 * @return array<string,mixed>
	 */
	public static function reconcileAllAgentBundles( array $input ): array {
		return self::bundleLifecycleService()->reconcile_all( $input );
	}

	/**
	 * Bind an already-live agent to a bundle (one-time, idempotent adopt).
	 *
	 * @param array $input Ability input.
	 * @return array<string,mixed>
	 */
	public static function adoptAgentBundle( array $input ): array {
		return self::bundleLifecycleService()->adopt( $input );
	}

	/**
	 * Resolve a bundle upgrade PendingAction through the bundle ability surface.
	 *
	 * @param array $input Ability input.
	 * @return array<string,mixed>
	 */
	public static function resolveAgentBundleUpgradeAction( array $input ): array {
		return self::bundleLifecycleService()->apply_pending_action( (string) ( $input['pending_action_id'] ?? $input['action_id'] ?? '' ) );
	}

	/**
	 * Run a bundle flow through Data Machine's headless workflow contract.
	 *
	 * @param array $input Ability input.
	 * @return array<string,mixed>
	 */
	public static function runAgentBundle( array $input ): array {
		return ( new AgentBundleRunner() )->run( $input );
	}

	/**
	 * Run a Data Machine runtime bundle through the generic agent runtime seam.
	 *
	 * @param mixed $result         Previous runner result, or null when unhandled.
	 * @param array $task_config    Generic task/bundle execution config.
	 * @param array $runtime_config Generic runtime config supplied by the runtime host.
	 * @param int   $index          Bundle/task index in the runtime request.
	 * @return mixed Runtime bundle run result.
	 */
	public static function runRuntimeAgentBundle( $result, array $task_config, array $runtime_config = array(), int $index = 0 ) {
		unset( $index );

		if ( null !== $result ) {
			return $result;
		}

		$input = array_merge( $runtime_config, $task_config );
		if ( isset( $task_config['bundle'] ) && is_array( $task_config['bundle'] ) && ! isset( $input['runtime_bundle'] ) ) {
			$input['runtime_bundle'] = $task_config['bundle'];
		}
		if ( isset( $task_config['bundles'] ) && is_array( $task_config['bundles'] ) && ! isset( $input['runtime_bundles'] ) ) {
			$input['runtime_bundles'] = $task_config['bundles'];
		}
		if ( isset( $runtime_config['import'] ) && is_array( $runtime_config['import'] ) && ! isset( $input['runtime_import'] ) ) {
			$input['runtime_import'] = $runtime_config['import'];
		}

		return self::runAgentBundle( $input );
	}

	/**
	 * Provide the Agents API canonical runtime-package handler for Data Machine bundles.
	 *
	 * @param callable|null $handler Existing runtime package handler.
	 * @param object        $request Agents API runtime package request value object.
	 * @param array         $raw_input Raw ability input.
	 * @return callable|null Runtime package handler.
	 */
	public static function runtimePackageRunHandler( $handler, object $request, array $raw_input = array() ) {
		if ( null !== $handler ) {
			return $handler;
		}

		return static function () use ( $request, $raw_input ): array {
			$package  = method_exists( $request, 'get_package' ) ? $request->get_package() : array();
			$workflow = method_exists( $request, 'get_workflow' ) ? $request->get_workflow() : array();
			$input    = method_exists( $request, 'get_input' ) ? $request->get_input() : array();
			$options  = method_exists( $request, 'get_options' ) ? $request->get_options() : array();
			if ( is_array( $raw_input['options'] ?? null ) ) {
				$options = array_replace( $raw_input['options'], is_array( $options ) ? $options : array() );
			}
			$metadata = method_exists( $request, 'get_metadata' ) ? $request->get_metadata() : array();
			$replay   = method_exists( $request, 'get_replay' ) ? $request->get_replay() : array();

			$bundle_input = array(
				'initial_data' => $input,
				'metadata'     => $metadata,
				'replay'       => $replay,
				'job_source'   => 'runtime_package',
			);

			if ( isset( $package['source'] ) && is_string( $package['source'] ) && '' !== trim( $package['source'] ) ) {
				$bundle_input['source'] = trim( $package['source'] );
			}

			if ( isset( $workflow['id'] ) && is_string( $workflow['id'] ) && '' !== trim( $workflow['id'] ) ) {
				$bundle_input['flow'] = trim( $workflow['id'] );
			}

			if ( isset( $workflow['spec'] ) && is_array( $workflow['spec'] ) ) {
				$bundle_input['workflow'] = $workflow['spec'];
			}

			foreach ( array( 'provider', 'model', 'wait_for_completion', 'step_budget', 'time_budget_ms', 'required_outputs', 'required_artifacts', 'engine_data_outputs', 'runtime_tools', 'ability_tools', 'disable_directives' ) as $key ) {
				if ( array_key_exists( $key, $options ) ) {
					$bundle_input[ $key ] = $options[ $key ];
				} elseif ( array_key_exists( $key, $input ) ) {
					$bundle_input[ $key ] = $input[ $key ];
				}
			}

			if ( isset( $package['slug'] ) && is_string( $package['slug'] ) && '' !== trim( $package['slug'] ) ) {
				$bundle_input['runtime_bundle'] = array_merge( $package, array( 'slug' => trim( $package['slug'] ) ) );
			}

			if ( isset( $raw_input['runtime_import'] ) && is_array( $raw_input['runtime_import'] ) ) {
				$bundle_input['runtime_import'] = $raw_input['runtime_import'];
			}

			$result = self::runAgentBundle( $bundle_input );
			$status = (bool) ( $result['success'] ?? false ) ? 'succeeded' : 'failed';

			return array(
				'status'        => $status,
				'result'        => $result,
				'artifact_refs' => array_values( array_filter( array_merge( $result['export_refs'] ?? array(), $result['transcript_refs'] ?? array() ), 'is_array' ) ),
				'metadata'      => array(
					'handler' => 'datamachine/run-agent-bundle',
					'package' => $package,
				),
				'replay'        => $replay,
			);
		};
	}

	private static function bundleLifecycleService(): AgentBundleAbilityService {
		return new AgentBundleAbilityService();
	}

	/** @return array<string,mixed> */
	private static function runAgentBundleInputSchema(): array {
		return array(
			'type'       => 'object',
			'required'   => array(),
			'properties' => array(
				'source'              => array(
					'type'        => 'string',
					'description' => 'Bundle source: local path (directory, .zip, .json) or remote URL.',
				),
				'flow'                => array(
					'type'        => 'string',
					'description' => 'Optional bundle flow slug. Defaults to the first flow in the bundle.',
				),
				'initial_data'        => array(
					'type'        => 'object',
					'description' => 'Initial engine data merged into the ephemeral workflow job.',
				),
				'required_outputs'    => array(
					'anyOf'       => array( array( 'type' => 'array' ), array( 'type' => 'object' ) ),
					'description' => 'Semantic output keys that must be present and non-empty when a completed bundle run is returned.',
				),
				'required_artifacts'  => array(
					'anyOf'       => array( array( 'type' => 'array' ), array( 'type' => 'object' ) ),
					'description' => 'Typed artifact output keys that must be present and non-empty when a completed bundle run is returned.',
				),
				'engine_data_outputs' => array(
					'type'        => 'object',
					'description' => 'Map semantic output keys to engine_data/response paths for stable caller-facing outputs.',
				),
				'provider'            => array(
					'type'        => 'string',
					'description' => 'Optional wp-ai-client provider slug to use as the run-scoped pipeline model default.',
				),
				'model'               => array(
					'type'        => 'string',
					'description' => 'Optional wp-ai-client model slug to use as the run-scoped pipeline model default.',
				),
				'timestamp'           => array(
					'anyOf'       => array( array( 'type' => 'integer' ), array( 'type' => 'null' ) ),
					'description' => 'Future Unix timestamp for delayed execution. Omit for immediate execution.',
				),
				'dry_run'             => array(
					'type'        => 'boolean',
					'description' => 'Return the projected workflow and initial_data without creating a job.',
				),
				'wait_for_completion' => array(
					'type'        => 'boolean',
					'description' => 'Synchronously drain the created job and include terminal job_status plus engine_data in the response.',
				),
				'step_budget'         => array(
					'type'        => 'integer',
					'description' => 'Maximum number of scheduled job actions to drain when wait_for_completion is true.',
				),
				'time_budget_ms'      => array(
					'type'        => 'integer',
					'description' => 'Maximum wall-clock milliseconds to drain when wait_for_completion is true.',
				),
				'token'               => array(
					'type'        => 'string',
					'description' => 'Auth token for private archive downloads. Used for this single resolve(); never persisted or logged.',
				),
				'token_env'           => array(
					'type'        => 'string',
					'description' => 'Environment variable or PHP constant name to read the auth token from.',
				),
				'runtime_bundle'      => array(
					'type'        => 'object',
					'description' => 'Single generic runtime bundle spec to import before running. Uses wp_agent_runtime_import_bundle internally.',
				),
				'runtime_bundles'     => array(
					'type'        => 'array',
					'description' => 'Generic runtime bundle specs to import before running. Uses wp_agent_import_runtime_bundles/wp_agent_runtime_import_bundle internally.',
					'items'       => array( 'type' => 'object' ),
				),
				'runtime_import'      => array(
					'type'        => 'object',
					'description' => 'Defaults passed to the generic runtime bundle import seam, such as owner_id.',
				),
				'runtime_tools'       => array(
					'type'        => 'object',
					'description' => 'Runtime-scoped Data Machine tool definitions merged through datamachine_resolved_tools only for this run.',
				),
				'ability_tools'       => array(
					'anyOf'       => array( array( 'type' => 'object' ), array( 'type' => 'array' ) ),
					'description' => 'Runtime-scoped generic ability-backed tools. Accepts a keyed map or list entries with name and ability, e.g. [{"name":"my_tool","ability":"plugin/ability"}].',
				),
				'disable_directives'  => array(
					'type'        => 'boolean',
					'description' => 'Disable Data Machine directives only while this runtime bundle run executes.',
				),
				'job_source'          => array(
					'type'        => 'string',
					'description' => 'Optional job source label. Defaults to agent_bundle.',
				),
				'job_label'           => array(
					'type'        => 'string',
					'description' => 'Optional job label. Defaults to the selected flow name.',
				),
			),
		);
	}

	/** @return array<string,mixed> */
	private static function runAgentBundleOutputSchema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'success'            => array( 'type' => 'boolean' ),
				'status'             => array( 'type' => 'string' ),
				'job_id'             => array( 'type' => 'integer' ),
				'outputs'            => array(
					'type'        => 'object',
					'description' => 'Semantic output map projected from declared or common task outputs in engine data.',
				),
				'output_diagnostics' => array(
					'type'        => 'object',
					'description' => 'Declared, present, and missing semantic output keys for downstream diagnostics.',
				),
				'engine_data'        => array(
					'type'        => 'object',
					'description' => 'Raw final engine data retained for diagnostics when wait_for_completion is used.',
				),
				'diagnostics'        => array( 'type' => 'object' ),
			),
		);
	}

	private static function bundleLifecycleInputSchema( bool $include_rebase = false ): array {
		$properties = array(
			'source'            => array(
				'type'        => 'string',
				'description' => 'Bundle source: local path (directory, .zip, .json) or remote URL.',
			),
			'slug'              => array(
				'type'        => 'string',
				'description' => 'Optional target agent slug override.',
			),
			'owner_id'          => array(
				'type'        => 'integer',
				'description' => 'WordPress user ID that owns imported or upgraded artifacts.',
			),
			'dry_run'           => array(
				'type'        => 'boolean',
				'description' => 'Preview without writing.',
			),
			'reconcile_runtime' => array(
				'type'        => 'boolean',
				'description' => 'Replace preserved flow runtime queues and scheduling with the bundle seed.',
			),
			'token'             => array(
				'type'        => 'string',
				'description' => 'One-shot auth token for private archive downloads; never persisted.',
			),
			'token_env'         => array(
				'type'        => 'string',
				'description' => 'Environment variable or PHP constant name that contains a one-shot auth token.',
			),
		);

		if ( $include_rebase ) {
			$properties['rebase_local'] = array(
				'type'        => 'boolean',
				'description' => 'Attach a policy-driven 3-way rebase preview for locally modified artifacts.',
			);
			$properties['policy']       = array(
				'type'        => 'string',
				'enum'        => array( AgentBundleArtifactRebase::POLICY_CONSERVATIVE, AgentBundleArtifactRebase::POLICY_BURN_IN_SAFE ),
				'description' => 'Rebase policy name.',
			);
			$properties['artifact']     = array(
				'type'        => 'string',
				'description' => 'Optional artifact_key filter for rebase previews.',
			);
		}

		return array(
			'type'       => 'object',
			'required'   => array( 'source' ),
			'properties' => $properties,
		);
	}

	/**
	 * Build the {@see BundleSource::resolve()} context array from the
	 * import-agent ability inputs. Honors `token` (literal) and
	 * `token_env` (env-var or PHP constant name) — both short-circuit
	 * the env/constant/option/filter chain in
	 * {@see \DataMachine\Engine\Bundle\BundleSourceAuth::token_for()}.
	 *
	 * @param array $input Ability input.
	 * @return array
	 */
	private static function build_resolve_context( array $input ): array {
		return BundleSourceAuth::build_resolve_context(
			isset( $input['token'] ) ? (string) $input['token'] : null,
			isset( $input['token_env'] ) ? (string) $input['token_env'] : null
		);
	}

	/**
	 * Build source import diagnostics for runtime/package callers.
	 *
	 * @param string $source Attempted source path or URL.
	 * @return array<string,mixed>
	 */
	private static function bundle_source_import_diagnostics( string $source ): array {
		$context = 'empty';
		if ( '' !== $source ) {
			$context = BundleSource::is_remote( $source ) ? 'remote_url' : 'local_path';
		}
		$cwd = getcwd();

		return array(
			'source'         => $source,
			'cwd'            => false === $cwd ? '' : $cwd,
			'context'        => $context,
			'expected_shape' => 'Readable local directory, .zip, or JSON file, or remote .zip/.json URL containing a Data Machine agent bundle.',
		);
	}

	private static function load_import_bundle( AgentBundler $bundler, string $source ): ?array {
		if ( is_dir( $source ) ) {
			return $bundler->from_directory( $source );
		}

		if ( preg_match( '/\.zip$/i', $source ) ) {
			return $bundler->from_zip( $source );
		}

		if ( preg_match( '/\.json$/i', $source ) ) {
			return $bundler->from_json( (string) file_get_contents( $source ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		}

		return null;
	}

	/**
	 * Permission callback for abilities that span agents or load bundle sources.
	 *
	 * An acting agent stays bounded by its owner and token, including inside
	 * WP-CLI and scheduled runs, where the runtime itself is trusted.
	 *
	 * @return bool
	 */
	public static function canAdministerAgents(): bool {
		if ( ! PermissionHelper::can( 'manage_agents' ) || ! PermissionHelper::can_administer_agents() ) {
			return false;
		}

		return ! PermissionHelper::in_agent_context() || user_can( PermissionHelper::acting_user_id(), 'manage_options' );
	}

	/**
	 * Permission callback for abilities that change one existing agent.
	 *
	 * Requires a management capability plus administrative access to the agent
	 * the input resolves to. Unresolvable input passes so the executor can
	 * report it as not found.
	 *
	 * @param mixed $input Ability input.
	 * @return bool
	 */
	public static function canAdministerTargetAgent( $input = null ): bool {
		if ( ! PermissionHelper::can_manage() ) {
			return false;
		}

		$agent_id = self::resolve_agent_input_id( is_array( $input ) ? $input : array() );
		return is_wp_error( $agent_id ) || PermissionHelper::can_access_agent( $agent_id, 'admin' );
	}

	/**
	 * Permission callback for datamachine/get-agent.
	 *
	 * `me` lookups resolve to the caller's own agent; any other lookup returns
	 * the agent's configuration and grants, so it needs administrative access.
	 *
	 * @param mixed $input Ability input.
	 * @return bool
	 */
	public static function canReadAgent( $input = null ): bool {
		$input = is_array( $input ) ? $input : array();
		return self::is_me_lookup( $input ) ? PermissionHelper::can_manage() : self::canAdministerTargetAgent( $input );
	}

	/**
	 * Permission callback for datamachine/rename-agent.
	 *
	 * @param mixed $input Ability input.
	 * @return bool
	 */
	public static function canRenameAgent( $input = null ): bool {
		if ( ! PermissionHelper::can_manage() ) {
			return false;
		}

		$old_slug = is_array( $input ) ? sanitize_title( (string) ( $input['old_slug'] ?? '' ) ) : '';
		$agent    = '' !== $old_slug ? ( new Agents() )->get_by_slug( $old_slug ) : null;
		return ! $agent || PermissionHelper::can_access_agent( (int) $agent['agent_id'], 'admin' );
	}

	/** Whether get-agent input asks for the acting principal's own agent. */
	private static function is_me_lookup( array $input ): bool {
		return ! empty( $input['me'] )
			&& empty( $input['agent'] )
			&& empty( $input['agent_slug'] )
			&& empty( $input['agent_id'] );
	}

	/**
	 * Permission callback for datamachine/import-agent.
	 *
	 * Management callers pass. A bearer-token agent context also passes when
	 * the token names the ability explicitly and the token owner can manage
	 * agents. Token scope deny-lists apply to both paths.
	 *
	 * @return bool
	 */
	public static function canImportAgent(): bool {
		if ( ! PermissionHelper::can_use_ability( 'datamachine/import-agent', 'datamachine-agent' ) ) {
			return false;
		}

		if ( PermissionHelper::can_manage() ) {
			return true;
		}

		return PermissionHelper::in_agent_context()
			&& PermissionHelper::token_explicitly_allows_ability( 'datamachine/import-agent' )
			&& PermissionHelper::agent_owner_can( 'manage_agents' );
	}

	/**
	 * Refuse imports that would write into agents the caller cannot administer.
	 *
	 * @param array      $bundle   Import bundle.
	 * @param string     $slug     Target coordinator slug.
	 * @param array|null $existing Existing coordinator row, when any.
	 * @return \WP_Error|null
	 */
	private static function import_target_access_error( array $bundle, string $slug, ?array $existing ): ?\WP_Error {
		$targets = array();
		if ( $existing ) {
			$targets[ $slug ] = $existing;
		}

		$children = is_array( $bundle['subagents'] ?? null ) ? $bundle['subagents'] : array();
		if ( array() !== $children ) {
			$agents_repo = new Agents();
			foreach ( $children as $child ) {
				$child_slug = is_array( $child ) && is_string( $child['slug'] ?? null ) ? trim( $child['slug'] ) : '';
				if ( '' === $child_slug || isset( $targets[ $child_slug ] ) ) {
					continue;
				}
				$child_row = $agents_repo->get_by_slug( $child_slug );
				if ( $child_row ) {
					$targets[ $child_slug ] = $child_row;
				}
			}
		}

		foreach ( $targets as $target_slug => $target ) {
			if ( ! PermissionHelper::can_access_agent( (int) $target['agent_id'], 'admin' ) ) {
				return new \WP_Error(
					'agent_slug_conflict',
					sprintf( 'Agent slug "%s" already exists and cannot be updated by this import.', $target_slug ),
					array(
						'status'     => 409,
						'agent_slug' => (string) $target_slug,
					)
				);
			}
		}

		return null;
	}

	private static function resolve_import_owner_id( int $explicit_owner_id ): int {
		if ( $explicit_owner_id > 0 ) {
			return $explicit_owner_id;
		}

		$current_user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( $current_user_id > 0 ) {
			return $current_user_id;
		}

		$default_owner_id = function_exists( 'get_option' ) ? (int) get_option( 'datamachine_default_owner_id', 0 ) : 0;
		return $default_owner_id > 0 ? $default_owner_id : 0;
	}

	/**
	 * Resolve auth_ref markers into local handler configs before import.
	 *
	 * @param array $bundle Legacy bundle array.
	 * @return array{bundle: array, warnings: array<int,array<string,string>>}
	 */
	private static function resolve_import_auth_refs( array $bundle ): array {
		$warnings = array();
		if ( ! is_array( $bundle['flows'] ?? null ) ) {
			return array(
				'bundle'   => $bundle,
				'warnings' => $warnings,
			);
		}

		foreach ( $bundle['flows'] as $flow_index => &$flow ) {
			if ( ! is_array( $flow ) ) {
				continue;
			}
			$disable_flow = false;
			if ( ! is_array( $flow['flow_config'] ?? null ) ) {
				continue;
			}

			foreach ( $flow['flow_config'] as $flow_step_id => &$step ) {
				if ( ! is_array( $step ) || ! is_array( $step['handler_configs'] ?? null ) ) {
					continue;
				}
				foreach ( $step['handler_configs'] as $handler_slug => &$handler_config ) {
					if ( ! is_array( $handler_config ) || empty( $handler_config['auth_ref'] ) ) {
						continue;
					}

					$resolved = apply_filters( 'datamachine_auth_ref_to_handler_config', $handler_config, (string) $handler_slug, array( 'import' => true ) );
					if ( is_wp_error( $resolved ) ) {
						$disable_flow = true;

						$warnings[] = array(
							'flow'         => (string) ( $flow['portable_slug'] ?? ( $flow['flow_name'] ?? '' ) ),
							'flow_step_id' => (string) $flow_step_id,
							'handler_slug' => (string) $handler_slug,
							'auth_ref'     => (string) $handler_config['auth_ref'],
							'code'         => $resolved->get_error_code(),
							'message'      => $resolved->get_error_message(),
						);
						continue;
					}

					if ( is_array( $resolved ) ) {
						$handler_config = $resolved;
					}
				}
				unset( $handler_config );
			}
			unset( $step );

			if ( $disable_flow ) {
				$scheduling_config                    = is_array( $flow['scheduling_config'] ?? null ) ? $flow['scheduling_config'] : array();
				$scheduling_config['enabled']         = false;
				$scheduling_config['interval']        = 'manual';
				$scheduling_config['disabled_reason'] = 'unresolved_auth_ref';
				$flow['scheduling_config']            = $scheduling_config;
			}
		}
		unset( $flow );

		return array(
			'bundle'   => $bundle,
			'warnings' => $warnings,
		);
	}

	/**
	 * Create a new agent.
	 *
	 * @param array $input { agent_slug, agent_name, owner_id, config? }.
	 * @return array Result with agent_id on success.
	 */
	public static function createAgent( array $input ): array|\WP_Error {
		$slug     = sanitize_title( $input['agent_slug'] ?? '' );
		$name     = sanitize_text_field( $input['agent_name'] ?? '' );
		$owner_id = (int) ( $input['owner_id'] ?? 0 );
		$config   = is_array( $input['config'] ?? null ) ? $input['config'] : array();

		// Default the owner to the acting user when unspecified — the
		// datamachine/v1 wrapper route used to inject this default.
		if ( $owner_id <= 0 ) {
			$owner_id = PermissionHelper::acting_user_id();
		}

		// Scope is first-class on create. Default (key absent) is network-wide
		// via the DB column default. An explicit null also means network-wide;
		// a positive integer scopes the agent to that single blog.
		$site_scope = false;
		if ( array_key_exists( 'site_scope', $input ) ) {
			$scope_input = $input['site_scope'];
			if ( null === $scope_input || '' === $scope_input ) {
				$site_scope = null;
			} elseif ( is_numeric( $scope_input ) && (int) $scope_input > 0 ) {
				$site_scope = (int) $scope_input;
			} else {
				$site_scope = null;
			}
		}

		if ( empty( $slug ) ) {
			return new \WP_Error( 'invalid_agent_slug', 'Agent slug is required.', array( 'status' => 400 ) );
		}

		if ( empty( $name ) ) {
			$name = $slug;
		}

		// Self-service creation: non-admins can only create agents for themselves.
		$is_admin = self::canAdministerAgents();

		if ( ! $is_admin && PermissionHelper::is_limited_to_site() && PermissionHelper::can_wp_capability( 'manage_options' ) ) {
			// They administer this site, not the network: any number of agents, all of them their
			// own. An agent runs with its owner's permissions, so naming another would borrow those.
			$owner_id   = PermissionHelper::acting_user_id();
			$site_scope = get_current_blog_id();
		} elseif ( ! $is_admin ) {
			// Force owner to the acting user — non-admins cannot create agents for others.
			$owner_id = PermissionHelper::acting_user_id();

			// Self-service agents keep only descriptive config. Redirect
			// allow-lists, token scope defaults, and tool/directive/memory
			// policies stay with administrators.
			$config = self::self_service_agent_config( $config );

			// Self-service agents are scoped to the site they were created on.
			$site_scope = ( function_exists( 'is_multisite' ) && is_multisite() ) ? (int) get_current_blog_id() : false;

			if ( $owner_id <= 0 ) {
				return new \WP_Error( 'agent_owner_unresolved', 'Could not determine acting user for self-service agent creation.', array( 'status' => 403 ) );
			}

			// Enforce per-user agent limit for non-admins.
			$agents_repo = new Agents();
			$existing    = $agents_repo->get_by_owner_id( $owner_id );

			if ( $existing ) {
				return new \WP_Error(
					'agent_limit_reached',
					sprintf(
						'You already have an agent ("%s"). Non-admin users are limited to 1 agent.',
						$existing['agent_name']
					),
					array(
						'status'   => 409,
						'owner_id' => $owner_id,
						'limit'    => 1,
					)
				);
			}
		}

		// Being human-facing publishes an agent's name and description, so only
		// administrators' agents are by default.
		if ( $is_admin ) {
			$config['human_facing'] = (bool) ( $config['human_facing'] ?? true );
		}

		if ( $owner_id <= 0 ) {
			return new \WP_Error( 'invalid_agent_owner', 'Owner user ID is required (--owner=<user_id>).', array( 'status' => 400 ) );
		}

		$user = get_user_by( 'id', $owner_id );
		if ( ! $user ) {
			return new \WP_Error(
				'agent_owner_not_found',
				sprintf( 'Owner user ID %d not found.', $owner_id ),
				array(
					'status'   => 404,
					'owner_id' => $owner_id,
				)
			);
		}

		$agents_repo = isset( $agents_repo ) ? $agents_repo : new Agents();

		// Check for conflict.
		$existing = $agents_repo->get_by_slug( $slug );
		if ( $existing ) {
			// Only reveal the existing agent's ID to callers who can see it.
			if ( $is_admin || PermissionHelper::can_access_agent( (int) $existing['agent_id'] ) ) {
				return new \WP_Error(
					'agent_slug_conflict',
					sprintf( 'Agent with slug "%s" already exists (ID: %d).', $slug, $existing['agent_id'] ),
					array(
						'status'     => 409,
						'agent_slug' => $slug,
						'agent_id'   => (int) $existing['agent_id'],
					)
				);
			}

			return new \WP_Error(
				'agent_slug_conflict',
				sprintf( 'Agent slug "%s" is not available. Choose a different slug.', $slug ),
				array(
					'status'     => 409,
					'agent_slug' => $slug,
				)
			);
		}

		$agents_repo->keep_only_agent_active( $owner_id );
		$agent_id = $agents_repo->create_if_missing( $slug, $name, $owner_id, $config, $site_scope );

		if ( ! $agent_id ) {
			return new \WP_Error(
				'agent_creation_failed',
				'Failed to create agent in database.',
				array(
					'status'     => 500,
					'agent_slug' => $slug,
					'owner_id'   => $owner_id,
				)
			);
		}

		// Bootstrap owner access.
		$access_repo = new \DataMachine\Core\Database\Agents\AgentAccess();
		$access_repo->bootstrap_owner_access( $agent_id, $owner_id );

		// Ensure agent directory exists.
		$directory_manager = new DirectoryManager();
		$agent_dir         = $directory_manager->get_agent_identity_directory( $slug );
		$directory_manager->ensure_directory_exists( $agent_dir );

		// Scaffold agent-layer memory files (SOUL.md, MEMORY.md) with identity context.
		$scaffold_ability = \DataMachine\Abilities\File\ScaffoldAbilities::get_ability();
		if ( $scaffold_ability ) {
			$scaffold_ability->execute(
				array(
					'layer'      => 'agent',
					'agent_slug' => $slug,
					'agent_id'   => $agent_id,
				)
			);
		}

		/**
		 * Fires after a new agent has been created.
		 *
		 * @since 0.65.0
		 *
		 * @param int    $agent_id Agent ID.
		 * @param string $slug     Agent slug.
		 * @param string $name     Agent display name.
		 */

		return array(
			'success'    => true,
			'agent_id'   => $agent_id,
			'agent_slug' => $slug,
			'agent_name' => $name,
			'owner_id'   => $owner_id,
			'agent_dir'  => $agent_dir,
			'site_scope' => ( false === $site_scope ) ? null : $site_scope,
			'message'    => sprintf( 'Agent "%s" created (ID: %d).', $slug, $agent_id ),
		);
	}

	/**
	 * Reduce agent config to the keys self-service creators may set.
	 *
	 * @param array $config Requested agent config.
	 * @return array
	 */
	private static function self_service_agent_config( array $config ): array {
		$allowed_keys = array( 'description', 'mode_models' );

		/**
		 * Filter the agent config keys non-administrators may set on create.
		 *
		 * Privileged keys (allowed_redirect_uris, default_scope, tool_policy,
		 * directive_policy, memory_policy, bundle/subagent metadata) are not
		 * accepted from self-service creators by default.
		 *
		 * @param string[] $allowed_keys Allowed top-level config keys.
		 */
		$filtered_keys = apply_filters( 'datamachine_self_service_agent_config_keys', $allowed_keys );
		$allowed_keys  = array_diff(
			array_map( 'strval', (array) $filtered_keys ),
			array( 'allowed_redirect_uris', 'default_scope' )
		);

		return array_intersect_key( $config, array_flip( $allowed_keys ) );
	}

	/**
	 * Resolve public agent ability input to the internal agent ID.
	 *
	 * Accepts the slug-first `agent`/`agent_slug` inputs and keeps `agent_id`
	 * working for callers that still pass the storage key.
	 *
	 * @param array $input Ability input.
	 * @return int|\WP_Error Agent ID or error.
	 */
	private static function resolve_agent_input_id( array $input ): int|\WP_Error {
		$context = array();

		if ( isset( $input['agent'] ) && '' !== (string) $input['agent'] ) {
			$context['agent'] = (string) $input['agent'];
		}

		if ( isset( $input['agent_slug'] ) && '' !== (string) $input['agent_slug'] ) {
			$context['agent_slug'] = (string) $input['agent_slug'];
		}

		if ( isset( $input['agent_id'] ) && (int) $input['agent_id'] > 0 ) {
			$context['agent_id'] = (int) $input['agent_id'];
		}

		if ( isset( $context['agent'] ) ) {
			try {
				$identity = ( new AgentIdentityResolver() )->resolve_agent_identity( $context['agent'] );
				unset( $context['agent'] );
				$context['agent_id']   = $context['agent_id'] ?? $identity->agent_id;
				$context['agent_slug'] = $context['agent_slug'] ?? $identity->agent_slug;
			} catch ( \InvalidArgumentException $e ) {
				return new \WP_Error( 'agent_not_found', $e->getMessage(), array( 'status' => 404 ) );
			}
		}

		try {
			return ( new AgentIdentityResolver() )->resolve_agent_identity( $context )->agent_id;
		} catch ( \InvalidArgumentException $e ) {
			return new \WP_Error( 'agent_not_found', $e->getMessage(), array( 'status' => 404 ) );
		}
	}

	/**
	 * Get a single agent by slug or ID, or the acting principal's own agent.
	 *
	 * @param array $input { agent_slug or agent_id, or me: true }.
	 * @return array Agent data or error.
	 */
	public static function getAgent( array $input ): array|\WP_Error {
		$me_mode = self::is_me_lookup( $input );

		if ( $me_mode ) {
			$agent_id = self::resolve_acting_agent_id();
		} else {
			$agent_id = self::resolve_agent_input_id( $input );
		}

		if ( is_wp_error( $agent_id ) ) {
			return $agent_id;
		}

		$agents_repo = new Agents();
		$agent       = $agents_repo->get_agent( $agent_id );

		if ( ! $agent ) {
			return new \WP_Error(
				'agent_not_found',
				'Agent not found.',
				array(
					'status'   => 404,
					'agent_id' => $agent_id,
				)
			);
		}

		// Enrich with access grants.
		$access_repo      = new \DataMachine\Core\Database\Agents\AgentAccess();
		$access           = array_map(
			static fn( \WP_Agent_Access_Grant $grant ): array => $grant->to_array(),
			$access_repo->get_users_for_agent( (string) (int) $agent['agent_id'] )
		);
		$principal_access = $access_repo->get_principals_for_agent( (string) (int) $agent['agent_id'] );

		// Check for agent directory.
		$directory_manager = new DirectoryManager();
		$agent_dir         = $directory_manager->get_agent_identity_directory( $agent['agent_slug'] );

		// The registered agent also reflects choices made outside Data Machine.
		// @phpstan-ignore-next-line Bundled Agents API functions are absent from the WordPress stubs.
		$registered   = wp_has_agent( $agent['agent_slug'] ) ? wp_get_agent( $agent['agent_slug'] ) : null;
		$human_facing = $registered instanceof \WP_Agent
			? $registered->is_human_facing()
			: true === ( $agent['agent_config']['human_facing'] ?? false );

		$result = array(
			'success' => true,
			'agent'   => array(
				'agent_id'         => (int) $agent['agent_id'],
				'agent_slug'       => (string) $agent['agent_slug'],
				'agent_name'       => (string) $agent['agent_name'],
				'human_facing'     => $human_facing,
				'owner_id'         => (int) $agent['owner_id'],
				'agent_config'     => is_array( $agent['agent_config'] ?? null )
					? $agent['agent_config']
					: ( json_decode( $agent['agent_config'] ?? '{}', true ) ? json_decode( $agent['agent_config'] ?? '{}', true ) : array() ),
				'created_at'       => $agent['created_at'] ?? '',
				'updated_at'       => $agent['updated_at'] ?? '',
				'agent_dir'        => $agent_dir,
				'has_files'        => is_dir( $agent_dir ),
				'access'           => $access,
				'principal_access' => $principal_access,
			),
		);

		// Identity lookups (`me`) additionally carry site metadata, matching
		// the retired datamachine/v1 /agents/me route payload.
		if ( $me_mode ) {
			$result['site'] = array(
				'site_url'  => get_site_url(),
				'site_name' => get_bloginfo( 'name' ),
			);
		}

		return $result;
	}

	/**
	 * Resolve the acting principal's own agent ID for `me` lookups.
	 *
	 * In agent bearer-token context this is the authenticated agent;
	 * otherwise it is the acting user's default (first owned) agent.
	 *
	 * @return int|\WP_Error Agent ID or error.
	 */
	private static function resolve_acting_agent_id(): int|\WP_Error {
		$acting_agent_id = PermissionHelper::get_acting_agent_id();

		if ( null !== $acting_agent_id ) {
			return (int) $acting_agent_id;
		}

		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return new \WP_Error(
				'not_authenticated',
				'Authentication required.',
				array( 'status' => 401 )
			);
		}

		$agent = ( new Agents() )->get_by_owner_id( $user_id );
		if ( ! $agent ) {
			return new \WP_Error(
				'no_agent',
				'No agent found for this user.',
				array( 'status' => 404 )
			);
		}

		return (int) $agent['agent_id'];
	}

	/**
	 * Grant an agent to an explicit audience/non-user principal.
	 *
	 * @param array $input Ability input.
	 * @return array Result.
	 */
	public static function grantAgentAudienceAccess( array $input ): array|\WP_Error {
		$agent_id = self::resolve_agent_input_id( $input );
		if ( is_wp_error( $agent_id ) ) {
			return $agent_id;
		}

		$principal_type = sanitize_key( (string) ( $input['principal_type'] ?? 'audience' ) );
		$principal_id   = sanitize_title( (string) ( $input['principal_id'] ?? '' ) );
		$role           = (string) ( $input['role'] ?? \WP_Agent_Access_Grant::ROLE_OPERATOR );

		if ( '' === $principal_type || '' === $principal_id || 'user' === $principal_type ) {
			return new \WP_Error(
				'invalid_agent_principal',
				'A non-user principal_type and principal_id are required.',
				array(
					'status'         => 400,
					'principal_type' => $principal_type,
					'principal_id'   => $principal_id,
				)
			);
		}

		try {
			$grant = ( new AgentAccess() )->grant_principal_access( (string) $agent_id, $principal_type, $principal_id, $role );
		} catch ( \Throwable $e ) {
			return new \WP_Error(
				'agent_access_grant_failed',
				$e->getMessage(),
				array(
					'status'         => 500,
					'agent_id'       => $agent_id,
					'principal_type' => $principal_type,
					'principal_id'   => $principal_id,
				)
			);
		}

		return array(
			'success' => true,
			'grant'   => $grant,
		);
	}

	/**
	 * Update an agent's mutable fields.
	 *
	 * @param array $input { agent_id, agent_name?, agent_config? }.
	 * @return array Result with updated agent data.
	 */
	public static function updateAgent( array $input ): array|\WP_Error {
		$agent_id = self::resolve_agent_input_id( $input );
		if ( is_wp_error( $agent_id ) ) {
			return $agent_id;
		}

		$agents_repo = new Agents();
		$agent       = $agents_repo->get_agent( $agent_id );

		if ( ! $agent ) {
			return new \WP_Error(
				'agent_not_found',
				sprintf( 'Agent ID %d not found.', $agent_id ),
				array(
					'status'   => 404,
					'agent_id' => $agent_id,
				)
			);
		}

		// Build update payload from allowed mutable fields.
		$update = array();

		if ( isset( $input['agent_name'] ) ) {
			$name = sanitize_text_field( $input['agent_name'] );
			if ( empty( $name ) ) {
				return new \WP_Error(
					'invalid_agent_name',
					'Agent name cannot be empty.',
					array(
						'status'   => 400,
						'agent_id' => $agent_id,
					)
				);
			}
			$update['agent_name'] = $name;
		}

		if ( array_key_exists( 'agent_config', $input ) ) {
			$update['agent_config'] = is_array( $input['agent_config'] ) ? $input['agent_config'] : array();
		}

		if ( isset( $input['human_facing'] ) ) {
			$config                 = $update['agent_config'] ?? $agent['agent_config'] ?? array();
			$update['agent_config'] = array_merge( is_array( $config ) ? $config : array(), array( 'human_facing' => (bool) $input['human_facing'] ) );
		}

		if ( isset( $update['agent_config'] ) || array_key_exists( 'skill_policy', $input ) ) {
			$config   = $update['agent_config'] ?? $agent['agent_config'];
			$stored   = (array) ( $agent['agent_config']['datamachine_subagent'] ?? array() );
			$metadata = (array) ( $config['datamachine_subagent'] ?? array() );
			if ( array_key_exists( 'skill_policy', $input ) || ( array_key_exists( 'agent_config', $input ) && array_key_exists( 'skill_policy', $metadata ) ) ) {
				if ( ! self::canAdministerTargetAgent( $input ) ) {
					return new \WP_Error( 'agent_skill_policy_denied', 'Agent administration is required to change the shared skill selection.', array( 'status' => 403 ) );
				}
				$policy = AgentSkills::normalize_policy( array_key_exists( 'skill_policy', $input ) ? $input['skill_policy'] : $metadata['skill_policy'] );
				if ( is_wp_error( $policy ) ) {
					return $policy;
				}
				$stored['skill_policy'] = $policy;
			}
			// Only the skill service and bundle installer own the file index.
			unset( $metadata['skills'], $metadata['skill_policy'], $config['skill_policy'] );
			$metadata = array_intersect_key( $stored, array_flip( array( 'skills', 'skill_policy' ) ) ) + $metadata;
			if ( $metadata || isset( $config['datamachine_subagent'] ) ) {
				$config['datamachine_subagent'] = $metadata;
			}
			$update['agent_config'] = $config;
		}

		if ( array_key_exists( 'tool_policy', $input ) ) {
			try {
				$policy = AgentSubagentGraph::normalize_tool_policy( $input['tool_policy'] );
			} catch ( BundleValidationException $error ) {
				return new \WP_Error( 'invalid_agent_tool_policy', $error->getMessage(), array( 'status' => 400 ) );
			}
			$config = $update['agent_config'] ?? $agent['agent_config'] ?? array();
			unset( $config['tool_policy'], $config['datamachine_subagent']['tool_policy'] );
			if ( $policy ) {
				$config['tool_policy'] = $policy;
				// Exports read this copy.
				if ( isset( $config['datamachine_subagent'] ) ) {
					$config['datamachine_subagent']['tool_policy'] = $policy;
				}
			}
			$update['agent_config'] = $config;
		}

		if ( empty( $update ) ) {
			return new \WP_Error(
				'invalid_agent_update',
				'No fields to update. Provide agent_name, agent_config, human_facing, tool_policy or skill_policy.',
				array(
					'status'   => 400,
					'agent_id' => $agent_id,
				)
			);
		}

		// Capture old name before update for propagation.
		$old_name = (string) $agent['agent_name'];

		$ok = $agents_repo->update_agent( $agent_id, $update );

		if ( ! $ok ) {
			return new \WP_Error(
				'agent_update_failed',
				'Database update failed.',
				array(
					'status'   => 500,
					'agent_id' => $agent_id,
				)
			);
		}

		// Propagate name change to agent memory files.
		if ( isset( $update['agent_name'] ) && $update['agent_name'] !== $old_name ) {
			self::propagateNameChange(
				(string) $agent['agent_slug'],
				$old_name,
				$update['agent_name']
			);
		}

		/**
		 * Fires after an agent has been updated.
		 *
		 * @since 0.65.0
		 *
		 * @param int $agent_id Agent ID.
		 */

		// Return the updated agent.
		return self::getAgent( array( 'agent_id' => $agent_id ) );
	}

	/**
	 * Propagate an agent name change across memory files.
	 *
	 * Performs a find-and-replace of the old name with the new name in
	 * SOUL.md and MEMORY.md. Only touches files that exist and contain
	 * the old name. Uses whole-word matching to avoid partial replacements.
	 *
	 * @since 0.51.0
	 *
	 * @param string $agent_slug Agent slug (for directory resolution).
	 * @param string $old_name   Previous agent display name.
	 * @param string $new_name   New agent display name.
	 * @return array { files_updated: string[], files_skipped: string[] }
	 */
	private static function propagateNameChange( string $agent_slug, string $old_name, string $new_name ): array {
		$directory_manager = new DirectoryManager();
		$agent_dir         = $directory_manager->get_agent_identity_directory( $agent_slug );

		if ( ! is_dir( $agent_dir ) ) {
			return array(
				'files_updated' => array(),
				'files_skipped' => array(),
			);
		}

		$target_files  = array( 'SOUL.md', 'MEMORY.md' );
		$files_updated = array();
		$files_skipped = array();

		global $wp_filesystem;
		if ( ! $wp_filesystem ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}

		foreach ( $target_files as $filename ) {
			$filepath = trailingslashit( $agent_dir ) . $filename;

			if ( ! file_exists( $filepath ) ) {
				$files_skipped[] = $filename;
				continue;
			}

			$content = $wp_filesystem->get_contents( $filepath );

			if ( false === $content || false === strpos( $content, $old_name ) ) {
				$files_skipped[] = $filename;
				continue;
			}

			$updated_content = str_replace( $old_name, $new_name, $content );

			if ( $updated_content === $content ) {
				$files_skipped[] = $filename;
				continue;
			}

			if ( ! FilesystemHelper::put_private_contents( $filepath, $updated_content ) ) {
				$files_skipped[] = $filename;
				continue;
			}
			$files_updated[] = $filename;
		}

		if ( ! empty( $files_updated ) ) {
			do_action(
				'datamachine_log',
				'info',
				sprintf(
					'Agent name changed from "%s" to "%s". Updated: %s.',
					$old_name,
					$new_name,
					implode( ', ', $files_updated )
				),
				array(
					'agent_slug'    => $agent_slug,
					'old_name'      => $old_name,
					'new_name'      => $new_name,
					'files_updated' => $files_updated,
					'files_skipped' => $files_skipped,
				)
			);
		}

		return array(
			'files_updated' => $files_updated,
			'files_skipped' => $files_skipped,
		);
	}

	/**
	 * Export an agent to a portable bundle directory or ZIP file.
	 *
	 * @param array $input Export input.
	 * @return array Result.
	 */
	public static function exportAgent( array $input ): array|\WP_Error {
		$agent_id = self::resolve_agent_input_id( $input );
		if ( is_wp_error( $agent_id ) ) {
			return $agent_id;
		}

		$agents_repo = new Agents();
		$agent       = $agents_repo->get_agent( $agent_id );
		if ( ! $agent || ( PermissionHelper::is_limited_to_site() && ! PermissionHelper::can_access_agent( $agent_id, 'admin' ) ) ) {
			return new \WP_Error(
				'agent_not_found',
				sprintf( 'Agent ID %d not found.', $agent_id ),
				array(
					'status'   => 404,
					'agent_id' => $agent_id,
				)
			);
		}

		$format = (string) ( $input['format'] ?? 'directory' );
		if ( 'dir' === $format ) {
			$format = 'directory';
		}
		if ( ! in_array( $format, array( 'directory', 'zip', 'inline' ), true ) ) {
			return new \WP_Error(
				'invalid_agent_export_format',
				'format must be directory, zip, or inline.',
				array(
					'status'   => 400,
					'agent_id' => $agent_id,
					'format'   => $format,
				)
			);
		}

		$profile = (string) ( $input['profile'] ?? 'share' );
		if ( ! in_array( $profile, array( 'share', 'move', 'backup', 'fork' ), true ) ) {
			return new \WP_Error(
				'invalid_agent_export_profile',
				'profile must be share, move, backup, or fork.',
				array(
					'status'   => 400,
					'agent_id' => $agent_id,
					'profile'  => $profile,
				)
			);
		}

		if ( 'inline' === $format && 'backup' === $profile ) {
			return new \WP_Error(
				'invalid_agent_export_format',
				'The backup profile carries saved credentials, so it is only written to a file.',
				array(
					'status'   => 400,
					'agent_id' => $agent_id,
				)
			);
		}

		$agent_slug   = (string) $agent['agent_slug'];
		$destination  = trim( (string) ( $input['destination'] ?? '' ) );
		$destination  = '' !== $destination ? $destination : $agent_slug . '-bundle' . ( 'zip' === $format ? '.zip' : '' );
		$reproducible = ! empty( $input['reproducible'] );
		$bundler      = new AgentBundler();
		$export       = $bundler->export_directory_object(
			$agent_slug,
			array(
				'profile'      => $profile,
				'reproducible' => $reproducible,
			)
		);
		$directory    = $export['directory'] ?? null;
		$manifest     = $directory instanceof AgentBundleDirectory ? $directory->manifest()->to_array() : array();
		$written_path = $destination;

		if ( empty( $export['success'] ) || ! $directory instanceof AgentBundleDirectory ) {
			return new \WP_Error(
				'agent_export_failed',
				(string) ( $export['error'] ?? 'Failed to build export bundle.' ),
				array(
					'status'     => 500,
					'agent_id'   => $agent_id,
					'agent_slug' => $agent_slug,
				)
			);
		}

		$result = array(
			'success'      => true,
			'agent_id'     => $agent_id,
			'agent_slug'   => $agent_slug,
			'profile'      => $profile,
			'format'       => $format,
			'reproducible' => $reproducible,
			'manifest'     => $manifest,
		);
		if ( 'inline' === $format ) {
			return $result + array( 'bundle' => AgentBundleArrayAdapter::to_array_bundle( $directory ) );
		}

		try {
			if ( 'directory' === $format ) {
				$directory->write( $destination );
			} else {
				$written_path = self::writeBundleZip( $directory, $destination, $agent_slug, $reproducible );
			}
		} catch ( \Throwable $e ) {
			return new \WP_Error(
				'agent_export_failed',
				$e->getMessage(),
				array(
					'status'     => 500,
					'agent_id'   => $agent_id,
					'agent_slug' => $agent_slug,
				)
			);
		}

		return $result + array( 'path' => $written_path );
	}

	private static function writeBundleZip( AgentBundleDirectory $directory, string $zip_path, string $agent_slug, bool $reproducible = false ): string {
		if ( ! class_exists( '\ZipArchive' ) ) {
			throw new BundleValidationException( 'ZipArchive is not available.' );
		}

		$temp_dir   = sys_get_temp_dir() . '/datamachine-agent-export-' . uniqid( '', true );
		$bundle_dir = $temp_dir . '/' . sanitize_title( $agent_slug );
		wp_mkdir_p( $bundle_dir );
		$directory->write( $bundle_dir );

		$zip = new \ZipArchive();
		if ( true !== $zip->open( $zip_path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) ) {
			self::removeDirectory( $temp_dir );
			throw new BundleValidationException( sprintf( 'Unable to create ZIP archive: %s', esc_html( $zip_path ) ) );
		}

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $bundle_dir, \RecursiveDirectoryIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::SELF_FIRST
		);
		$items    = iterator_to_array( $iterator, false );
		usort( $items, static fn( \SplFileInfo $left, \SplFileInfo $right ): int => strcmp( $left->getPathname(), $right->getPathname() ) );
		foreach ( $items as $item ) {
			$relative_path = sanitize_title( $agent_slug ) . '/' . substr( $item->getPathname(), strlen( $bundle_dir ) + 1 );
			if ( $item->isDir() ) {
				$zip->addEmptyDir( $relative_path );
				$archive_path = rtrim( $relative_path, '/' ) . '/';
			} else {
				$zip->addFile( $item->getPathname(), $relative_path );
				$archive_path = $relative_path;
			}
			if ( $reproducible && ( ! method_exists( $zip, 'setMtimeName' ) || ! $zip->setMtimeName( $archive_path, 315532800 ) ) ) {
				$zip->close();
				self::removeDirectory( $temp_dir );
				throw new BundleValidationException( 'Reproducible ZIP exports require ZipArchive::setMtimeName().' );
			}
		}
		$zip->close();
		self::removeDirectory( $temp_dir );

		return $zip_path;
	}

	private static function removeDirectory( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \RecursiveDirectoryIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $item ) {
			if ( $item->isDir() ) {
				rmdir( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			} else {
				wp_delete_file( $item->getPathname() );
			}
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}

	/**
	 * Find agent rows with no external references.
	 *
	 * Candidates are agents that own nothing: no jobs, no
	 * access grants, no on-disk agent directory, no bundle install metadata, and
	 * they are not the install's default agent. The default agent and any agent
	 * with files, grants, sessions, jobs, or bundle config is always spared.
	 *
	 * @param array $input {
	 *     Optional. Input arguments.
	 *
	 *     @type bool $dry_run Default true. When true, return candidates without deleting.
	 * }
	 * @return array|\WP_Error Result with candidates and counts, or WP_Error when a delete fails.
	 */
	public static function pruneAgents( array $input ): array|\WP_Error {
		$dry_run = $input['dry_run'] ?? true;

		$agents_repo = new Agents();
		$agents      = $agents_repo->get_all();

		$default_user_id = class_exists( DirectoryManager::class )
			? (int) DirectoryManager::get_default_agent_user_id()
			: 0;

		$referenced_ids = self::collect_referenced_agent_ids( $agents, $default_user_id );

		$candidates = array();
		foreach ( $agents as $agent ) {
			$agent_id = (int) $agent['agent_id'];
			if ( isset( $referenced_ids[ $agent_id ] ) ) {
				continue;
			}

			$candidates[] = array(
				'agent_id'   => $agent_id,
				'agent_slug' => (string) $agent['agent_slug'],
				'agent_name' => (string) $agent['agent_name'],
				'owner_id'   => (int) $agent['owner_id'],
			);
		}

		$deleted       = array();
		$delete_errors = array();
		if ( ! $dry_run ) {
			foreach ( $candidates as $candidate ) {
				$result = self::deleteAgent( array( 'agent_id' => $candidate['agent_id'] ) );
				if ( is_wp_error( $result ) ) {
					$delete_errors[] = array(
						'agent_id' => $candidate['agent_id'],
						'code'     => $result->get_error_code(),
						'message'  => $result->get_error_message(),
						'data'     => $result->get_error_data(),
					);
				} elseif ( ! empty( $result['success'] ) ) {
					self::clear_active_agent_meta_for_owner( (int) $candidate['owner_id'] );
					$deleted[] = $candidate;
				}
			}
		}
		if ( ! empty( $delete_errors ) ) {
			return new \WP_Error(
				'agent_prune_failed',
				'One or more orphaned agents could not be pruned.',
				array(
					'status'     => 500,
					'candidates' => $candidates,
					'deleted'    => $deleted,
					'errors'     => $delete_errors,
				)
			);
		}

		return array(
			'success'       => true,
			'dry_run'       => $dry_run,
			'total'         => count( $agents ),
			'candidates'    => $candidates,
			'count'         => count( $candidates ),
			'deleted'       => $deleted,
			'deleted_count' => count( $deleted ),
		);
	}

	/**
	 * Clear the active-agent user-meta pointer for a pruned agent's owner.
	 *
	 * User meta is per-site on multisite, so this deletes the key from every
	 * site where it might have been set.
	 *
	 * @param int $owner_id Owner user ID.
	 * @return void
	 */
	private static function clear_active_agent_meta_for_owner( int $owner_id ): void {
		if ( $owner_id <= 0 ) {
			return;
		}

		if ( ! function_exists( 'delete_user_meta' ) ) {
			return;
		}

		if ( ! is_multisite() || ! function_exists( 'get_sites' ) || ! function_exists( 'switch_to_blog' ) ) {
			delete_user_meta( $owner_id, self::ACTIVE_AGENT_META_KEY );
			return;
		}

		$blog_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);

		$original_blog_id = get_current_blog_id();
		foreach ( $blog_ids as $blog_id ) {
			switch_to_blog( (int) $blog_id );
			delete_user_meta( $owner_id, self::ACTIVE_AGENT_META_KEY );
		}
		switch_to_blog( $original_blog_id );
	}

	/**
	 * Collect agent IDs that have any reference preventing prune.
	 *
	 * References checked: jobs, access grants, on-disk directory,
	 * bundle install config, and the install default agent.
	 *
	 * @param array $agents          List of agent rows.
	 * @param int   $default_user_id Install default agent owner user ID.
	 * @return array<int,true> Referenced agent IDs.
	 */
	private static function collect_referenced_agent_ids( array $agents, int $default_user_id ): array {
		$referenced = array();

		// Default agent owner is always referenced.
		if ( $default_user_id > 0 ) {
			foreach ( $agents as $agent ) {
				if ( (int) $agent['owner_id'] === $default_user_id ) {
					$referenced[ (int) $agent['agent_id'] ] = true;
				}
			}
		}

		// Bundle-installed agents are real.
		foreach ( $agents as $agent ) {
			$config = $agent['agent_config'] ?? array();
			if ( is_array( $config ) && ! empty( $config['datamachine_bundle'] ) ) {
				$referenced[ (int) $agent['agent_id'] ] = true;
			}
		}

		// On-disk agent directories.
		$directory_manager = new DirectoryManager();
		foreach ( $agents as $agent ) {
			$agent_dir = $directory_manager->get_agent_identity_directory( (string) $agent['agent_slug'] );
			if ( is_dir( $agent_dir ) ) {
				$referenced[ (int) $agent['agent_id'] ] = true;
			}
		}

		global $wpdb;

		// Jobs (agent_id column).
		$jobs_repo  = new \DataMachine\Core\Database\Jobs\Jobs();
		$jobs_table = $jobs_repo->get_table_name();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		$job_agent_ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT agent_id FROM %i WHERE agent_id IS NOT NULL AND agent_id > 0', $jobs_table ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		foreach ( $job_agent_ids as $id ) {
			$referenced[ (int) $id ] = true;
		}

		// Access grants (user + principal).
		$access_repo     = new AgentAccess();
		$access_table    = $wpdb->base_prefix . AgentAccess::TABLE_NAME;
		$principal_table = $wpdb->base_prefix . AgentAccess::PRINCIPAL_TABLE_NAME;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		$grant_agent_ids = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT agent_id FROM %i', $access_table ) );
		$principal_ids   = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT agent_id FROM %i', $principal_table ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		foreach ( array_merge( $grant_agent_ids, $principal_ids ) as $id ) {
			$referenced[ (int) $id ] = true;
		}

		return $referenced;
	}

	/**
	 * Delete an agent.
	 *
	 * Removes the agent record and access grants, and pauses its flows. Does
	 * NOT delete the filesystem directory (use --delete-files for that).
	 *
	 * @param array $input { agent_slug or agent_id, delete_files? }.
	 * @return array Result.
	 */
	public static function deleteAgent( array $input ): array|\WP_Error {
		$agent_id = self::resolve_agent_input_id( $input );
		if ( is_wp_error( $agent_id ) ) {
			return $agent_id;
		}

		$agents_repo = new Agents();
		$agent       = $agents_repo->get_agent( $agent_id );

		if ( ! $agent ) {
			return new \WP_Error(
				'agent_not_found',
				'Agent not found.',
				array(
					'status'   => 404,
					'agent_id' => $agent_id,
				)
			);
		}

		$agent_id = (int) $agent['agent_id'];
		$slug     = (string) $agent['agent_slug'];

		// Delete access grants.
		global $wpdb;
		$access_table = $wpdb->base_prefix . 'datamachine_agent_access';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $access_table, array( 'agent_id' => $agent_id ) );

		// Delete agent record.
		$deleted = $agents_repo->delete_agent( $agent_id );
		\DataMachine\Engine\Agents\AgentMaterializer::invalidate();

		if ( false === $deleted ) {
			return new \WP_Error(
				'agent_deletion_failed',
				'Failed to delete agent from database.',
				array(
					'status'     => 500,
					'agent_id'   => $agent_id,
					'agent_slug' => $slug,
				)
			);
		}

		// A flow without its agent must not keep running. Paused, it can still be moved or deleted.
		foreach ( ( new \DataMachine\Core\Database\Flows\Flows() )->get_all_flows( null, $agent_id ) as $flow ) {
			$paused = \DataMachine\Engine\Scheduling\FlowRoutines::pause( (int) $flow['flow_id'] );
			if ( is_wp_error( $paused ) ) {
				do_action(
					'datamachine_log',
					'error',
					'Could not pause the flow of a deleted agent',
					array(
						'flow_id'  => (int) $flow['flow_id'],
						'agent_id' => $agent_id,
						'error'    => $paused->get_error_message(),
					)
				);
			}
		}

		// Optionally delete files.
		$files_deleted = false;
		if ( ! empty( $input['delete_files'] ) ) {
			$directory_manager = new DirectoryManager();
			$agent_dir         = $directory_manager->get_agent_identity_directory( $slug );
			if ( is_dir( $agent_dir ) ) {
				// Recursive delete. getRealPath() is false on dmprivate:// paths, so delete by getPathname().
				$iterator = new \RecursiveDirectoryIterator( $agent_dir, \RecursiveDirectoryIterator::SKIP_DOTS );
				$files    = new \RecursiveIteratorIterator( $iterator, \RecursiveIteratorIterator::CHILD_FIRST );
				foreach ( $files as $file ) {
					if ( $file->isDir() ) {
						rmdir( $file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- DirectoryManager owns agent filesystem paths.
					} else {
						wp_delete_file( $file->getPathname() );
					}
				}
				$files_deleted = rmdir( $agent_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- DirectoryManager owns agent filesystem paths.
			}
		}

		/**
		 * Fires after an agent has been deleted.
		 *
		 * @since 0.65.0
		 *
		 * @param int    $agent_id Agent ID (no longer exists in DB).
		 * @param string $slug     Agent slug.
		 */
		do_action( 'datamachine_agent_deleted', $agent_id, $slug );

		// Agents API then removes the agent from its channels and conversations.
		do_action( 'wp_agent_deleted', $slug ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Agents API's hook.

		return array(
			'success'       => true,
			'agent_id'      => $agent_id,
			'agent_slug'    => $slug,
			'files_deleted' => $files_deleted,
			'message'       => sprintf( 'Agent "%s" (ID: %d) deleted.%s', $slug, $agent_id, $files_deleted ? ' Files removed.' : '' ),
		);
	}

	/**
	 * Import an agent bundle staged by a disposable agent runtime.
	 *
	 * @param mixed $result Previous importer result, or null when unhandled.
	 * @param array $spec   Original bundle spec.
	 * @param array $input  Staged datamachine/import-agent input.
	 * @param int   $index  Bundle index in the runtime request.
	 * @return mixed Import result or WP_Error.
	 */
	public static function importRuntimeAgentBundle( $result, array $spec, array $input, int $index ) {
		unset( $index );

		if ( null !== $result ) {
			return $result;
		}

		$ability = wp_get_ability( 'datamachine/import-agent' );
		if ( ! $ability instanceof \WP_Ability ) {
			return new \WP_Error(
				'datamachine_import_agent_unavailable',
				__( 'The Data Machine import-agent ability is not available inside the runtime site.', 'data-machine' ),
				array( 'status' => 500 )
			);
		}

		$input     = self::runtimeAgentBundleImportInput( $spec, $input );
		$principal = self::runtimeAgentBundleImportPrincipal( $spec, $input );
		if ( is_wp_error( $principal ) ) {
			return $principal;
		}

		PermissionHelper::set_agent_context( (int) $principal['agent_id'], (int) $principal['owner_id'], $principal['scope'], $principal['token_id'] );
		try {
			return $ability->execute( $input );
		} finally {
			PermissionHelper::clear_agent_context();
		}
	}

	/**
	 * Normalize a runtime bundle spec into canonical datamachine/import-agent input.
	 *
	 * @param array $spec  Original bundle spec.
	 * @param array $input Runtime import defaults supplied by the caller.
	 * @return array<string,mixed>
	 */
	private static function runtimeAgentBundleImportInput( array $spec, array $input ): array {
		$canonical = array();

		foreach ( array( 'bundle', 'source', 'slug', 'owner_id', 'on_conflict', 'dry_run', 'token', 'token_env' ) as $field ) {
			if ( array_key_exists( $field, $input ) ) {
				$canonical[ $field ] = $input[ $field ];
			}
		}

		foreach ( array( 'bundle', 'source', 'slug', 'owner_id', 'on_conflict', 'dry_run', 'token', 'token_env' ) as $field ) {
			if ( array_key_exists( $field, $spec ) ) {
				$canonical[ $field ] = $spec[ $field ];
			}
		}

		foreach ( array( 'source', 'slug', 'token', 'token_env' ) as $field ) {
			if ( isset( $canonical[ $field ] ) ) {
				$canonical[ $field ] = trim( (string) $canonical[ $field ] );
				if ( '' === $canonical[ $field ] ) {
					unset( $canonical[ $field ] );
				}
			}
		}

		foreach ( array( 'owner_id' ) as $field ) {
			if ( isset( $canonical[ $field ] ) ) {
				$canonical[ $field ] = (int) $canonical[ $field ];
				if ( $canonical[ $field ] <= 0 ) {
					unset( $canonical[ $field ] );
				}
			}
		}

		if ( isset( $canonical['dry_run'] ) ) {
			$canonical['dry_run'] = (bool) $canonical['dry_run'];
		}

		if ( isset( $canonical['bundle'] ) && is_array( $canonical['bundle'] ) ) {
			unset( $canonical['source'] );
		}

		return $canonical;
	}

	/**
	 * Resolve the Data Machine principal used for browser runtime bundle imports.
	 *
	 * @param array $spec  Original bundle spec.
	 * @param array $input Staged datamachine/import-agent input.
	 * @return array|\WP_Error
	 */
	private static function runtimeAgentBundleImportPrincipal( array $spec, array $input ) {
		$principal       = is_array( $spec['import_principal'] ?? null ) ? $spec['import_principal'] : array();
		$agent_id        = (int) ( $principal['agent_id'] ?? 1 );
		$current_user_id = get_current_user_id();
		if ( $agent_id <= 0 ) {
			return new \WP_Error( 'datamachine_browser_bundle_import_principal_missing_agent', __( 'Agent bundle import principals require a positive agent_id.', 'data-machine' ), array( 'status' => 400 ) );
		}

		$capabilities = array_values( array_filter( array_map( 'strval', is_array( $principal['capabilities'] ?? null ) ? $principal['capabilities'] : array() ) ) );
		if ( empty( $capabilities ) ) {
			$capabilities = array( 'datamachine_manage_agents' );
		}

		$scope = is_array( $principal['scope'] ?? null ) ? $principal['scope'] : array();

		$scope = array_merge(
			array(
				'scope'              => 'agent_bundle_import',
				'label'              => 'Agent bundle import',
				'ability_categories' => array(),
				'ability_allow'      => array( 'datamachine/import-agent' ),
				'ability_deny'       => array(),
				'capabilities'       => $capabilities,
			),
			$scope
		);

		$scope['capabilities'] = array_values( array_filter( array_map( 'strval', is_array( $scope['capabilities'] ?? null ) ? $scope['capabilities'] : $capabilities ) ) );
		if ( empty( $scope['capabilities'] ) ) {
			$scope['capabilities'] = $capabilities;
		}

		return array(
			'agent_id' => $agent_id,
			'owner_id' => (int) ( $principal['owner_id'] ?? $input['owner_id'] ?? ( $current_user_id ? $current_user_id : 1 ) ),
			'scope'    => $scope,
			'token_id' => isset( $principal['token_id'] ) && (int) $principal['token_id'] > 0 ? (int) $principal['token_id'] : null,
		);
	}
}

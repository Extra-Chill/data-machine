<?php
/**
 * Pure-PHP smoke test for projecting persisted Data Machine agents into Agents API.
 *
 * Run with: php tests/agents-api-persisted-agent-registry-smoke.php
 *
 * @package DataMachine\Tests
 */

require_once __DIR__ . '/agents-api-smoke-helpers.php';
agents_api_smoke_require_module();

require_once dirname( __DIR__ ) . '/inc/Core/Database/BaseRepository.php';
require_once dirname( __DIR__ ) . '/inc/Core/Agents/AgentConfigFactory.php';
require_once dirname( __DIR__ ) . '/inc/Core/Database/Agents/Agents.php';
require_once dirname( __DIR__ ) . '/inc/Engine/Bundle/BundleValidationException.php';
require_once dirname( __DIR__ ) . '/inc/Engine/Bundle/PortableSlug.php';
require_once dirname( __DIR__ ) . '/inc/Engine/Agents/AgentSubagentGraph.php';
require_once dirname( __DIR__ ) . '/inc/Engine/Agents/PersistedAgentProjector.php';

use DataMachine\Core\Agents\AgentConfigFactory;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Engine\Agents\PersistedAgentProjector;

$failures = array();
$passes   = 0;

echo "agents-api-persisted-agent-registry-smoke\n";

add_filter(
	'datamachine_persisted_agent_description_sources',
	static function ( array $sources, array $row, array $config ): array {
		unset( $row );
		if ( is_array( $config['example_extension'] ?? null ) ) {
			$sources[] = $config['example_extension'];
		}
		return $sources;
	},
	10,
	3
);

add_filter(
	'datamachine_persisted_agent_metadata_projectors',
	static function ( array $projectors ): array {
		$projectors[] = static function ( array $row, array $config ): array {
			unset( $row );
			$extension = is_array( $config['example_extension'] ?? null ) ? $config['example_extension'] : array();
			$meta      = array();

			foreach ( array( 'domain', 'wiki_slug', 'source_slug', 'brain_slug', 'bundle_slug' ) as $key ) {
				$value = trim( (string) ( $extension[ $key ] ?? '' ) );
				if ( '' !== $value ) {
					$meta[ 'example_extension_' . $key ] = $value;
				}
			}

			return $meta;
		};

		return $projectors;
	},
	10,
	1
);

class DataMachinePersistedAgentProjectorFakeRepository extends Agents {
	/** @var array<int,array<string,mixed>> */
	private array $rows;

	/**
	 * @param array<int,array<string,mixed>> $rows Agent rows.
	 */
	public function __construct( array $rows ) {
		$this->rows = $rows;
	}

	public function get_all_for_registry(): array {
		return $this->rows;
	}
}

function datamachine_persisted_agent_registry_reset(): void {
	WP_Agents_Registry::reset_for_tests();
	if ( function_exists( 'remove_all_actions' ) ) {
		remove_all_actions( 'wp_agents_api_init' );
	}
	$GLOBALS['__agents_api_smoke_actions'] = array();
	$GLOBALS['__agents_api_smoke_wrong']   = array();
	$GLOBALS['__agents_api_smoke_current'] = array();
	$GLOBALS['__agents_api_smoke_done']    = array();
	add_action( 'init', array( 'WP_Agents_Registry', 'init' ), 10 );
}

echo "\n[1] persisted Data Machine rows register as WP_Agent definitions:\n";
datamachine_persisted_agent_registry_reset();
$repository = new DataMachinePersistedAgentProjectorFakeRepository(
	array(
		array(
			'agent_id'     => 101,
			'agent_slug'   => 'wordpress-com-wiki',
			'agent_name'   => 'WordPress.com Wiki',
			'owner_id'     => 7,
			'agent_config' => array(
				'default_model'           => 'gpt-5.5',
				'example_extension' => array(
					'description' => 'Maintains the WordPress.com reference index.',
					'wiki_slug'   => 'wordpress-com',
				),
				'datamachine_bundle'      => array(
					'bundle_slug'     => 'wordpress-com-wiki',
					'bundle_version'  => '1.2.3',
					'source_revision' => 'abc123',
				),
			),
		),
		array(
			'agent_id' => 104, 'agent_slug' => 'coordinator', 'agent_name' => 'Coordinator', 'owner_id' => 7,
			'agent_config' => array( 'subagents' => array( 'researcher', 'writer' ) ),
		),
		array(
			'agent_id'     => 102,
			'agent_slug'   => 'woocommerce-wiki',
			'agent_name'   => 'WooCommerce Wiki',
			'owner_id'     => 8,
			'agent_config' => array(
				'description' => 'Maintains WooCommerce knowledge.',
				'icon_url'    => 'https://example.test/woo.png',
			),
		),
		array(
			'agent_id'     => 103,
			'agent_slug'   => 'roadie',
			'agent_name'   => 'Roadie',
			'owner_id'     => 9,
			'agent_config' => array(),
		),
	)
);

add_action(
	'wp_agents_api_init',
	static function () use ( $repository ): void {
		PersistedAgentProjector::register_persisted_agents( $repository );
	}
);
do_action( 'init' );

$agents       = wp_get_agents();
$agent        = wp_get_agent( 'wordpress-com-wiki' );
$roadie_agent = wp_get_agent( 'roadie' );
$agent_slugs = array_keys( $agents );
sort( $agent_slugs );
agents_api_smoke_assert_equals( array( 'coordinator', 'roadie', 'woocommerce-wiki', 'wordpress-com-wiki' ), $agent_slugs, 'persisted rows are visible through wp_get_agents()', $failures, $passes );
agents_api_smoke_assert_equals( true, $agent instanceof WP_Agent, 'persisted row resolves through wp_get_agent()', $failures, $passes );
agents_api_smoke_assert_equals( 'WordPress.com Wiki', $agent ? $agent->get_label() : '', 'row agent_name becomes label', $failures, $passes );
agents_api_smoke_assert_equals( 'Maintains the WordPress.com reference index.', $agent ? $agent->get_description() : '', 'extension description source is surfaced', $failures, $passes );
agents_api_smoke_assert_equals( array( 'https://example.test/woo.png', '' ), array( wp_get_agent( 'woocommerce-wiki' )?->get_icon_url(), $agent?->get_icon_url() ), 'config icon_url becomes the agent avatar', $failures, $passes );
agents_api_smoke_assert_equals( '', $roadie_agent ? $roadie_agent->get_description() : 'missing', 'missing config description stays empty instead of synthesizing a runtime-branded fallback', $failures, $passes );
agents_api_smoke_assert_equals( 7, $agent && is_callable( $agent->get_owner_resolver() ) ? call_user_func( $agent->get_owner_resolver() ) : 0, 'owner_resolver returns persisted owner_id', $failures, $passes );
agents_api_smoke_assert_equals( 'gpt-5.5', $agent ? $agent->get_default_config()['default_model'] ?? '' : '', 'agent_config becomes default_config', $failures, $passes );
agents_api_smoke_assert_equals( 'wordpress-com-wiki', $agent ? $agent->get_meta()['source_package'] ?? '' : '', 'bundle slug is exposed as source package', $failures, $passes );
agents_api_smoke_assert_equals( 'wordpress-com', $agent ? $agent->get_meta()['example_extension_wiki_slug'] ?? '' : '', 'extension metadata projector is exposed', $failures, $passes );
agents_api_smoke_assert_equals( array( 'researcher', 'writer' ), wp_get_agent( 'coordinator' ) ? wp_get_agent( 'coordinator' )->get_subagents() : array(), 'persisted config projects exact normalized subagent edges', $failures, $passes );

echo "\n[1b] persisted agent config keeps canonical model defaults:\n";
$canonical_config = AgentConfigFactory::normalize(
	array(
		'default_provider' => 'openai',
		'default_model'    => 'gpt-5.5',
		'provider'         => 'anthropic',
		'mode_models'      => array(
			'agent' => array(
				'provider' => 'openai',
				'model'    => 'gpt-5.5-agent',
			),
		),
	)
);
agents_api_smoke_assert_equals( 'openai', $canonical_config['default_provider'] ?? '', 'default_provider is preserved', $failures, $passes );
agents_api_smoke_assert_equals( 'gpt-5.5', $canonical_config['default_model'] ?? '', 'default_model is preserved', $failures, $passes );
agents_api_smoke_assert_equals( false, array_key_exists( 'default_provider', AgentConfigFactory::normalize( array( 'provider' => 'anthropic' ) ) ), 'scalar provider is not promoted to default_provider', $failures, $passes );
agents_api_smoke_assert_equals( 'gpt-5.5-agent', $canonical_config['mode_models']['agent']['model'] ?? '', 'mode_models remain canonical mode overrides', $failures, $passes );

echo "\n[2] persisted projection preserves earlier declarative registrations:\n";
datamachine_persisted_agent_registry_reset();
add_action(
	'wp_agents_api_init',
	static function () use ( $repository ): void {
		wp_register_agent( 'wordpress-com-wiki', array( 'label' => 'Declarative Definition' ) );
		PersistedAgentProjector::register_persisted_agents( $repository );
	}
);
do_action( 'init' );

$agents = wp_get_agents();
$agent_slugs = array_keys( $agents );
sort( $agent_slugs );
agents_api_smoke_assert_equals( array( 'coordinator', 'roadie', 'woocommerce-wiki', 'wordpress-com-wiki' ), $agent_slugs, 'projection skips duplicate slugs without dropping other rows', $failures, $passes );
agents_api_smoke_assert_equals( 'Declarative Definition', $agents['wordpress-com-wiki']->get_label(), 'first registered definition wins', $failures, $passes );
agents_api_smoke_assert_equals( array(), $GLOBALS['__agents_api_smoke_wrong'], 'duplicate skip avoids doing-it-wrong notices', $failures, $passes );

echo "\n[3] an agent registered in code keeps the identity it was saved with:\n";
$in_code = array( 'label' => 'Site Agent', 'description' => 'Default.', 'default_config' => array( 'default_model' => 'from-code' ) );
$identity = PersistedAgentProjector::with_saved_identity( 'woocommerce-wiki', $in_code, $repository );
agents_api_smoke_assert_equals( array( 'WooCommerce Wiki', 'https://example.test/woo.png', 'from-code' ), array( $identity['label'], $identity['icon_url'], $identity['default_config']['default_model'] ), 'the saved name and picture win, and the rest stays', $failures, $passes );
agents_api_smoke_assert_equals( 'Default.', PersistedAgentProjector::with_saved_identity( 'roadie', $in_code, $repository )['description'], 'an unsaved description stays', $failures, $passes );
agents_api_smoke_assert_equals( $in_code, PersistedAgentProjector::with_saved_identity( 'new', $in_code, $repository ), 'an agent not saved yet is unchanged', $failures, $passes );

agents_api_smoke_finish( 'persisted agent registry smoke', $failures, $passes );

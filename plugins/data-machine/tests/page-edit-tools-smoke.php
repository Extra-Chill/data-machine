<?php
/**
 * Exercise outside-runtime page tools with real abilities and an in-memory WordPress fixture.
 *
 * Run with: php tests/page-edit-tools-smoke.php
 *
 * @package DataMachine\Tests
 */

// phpcs:disable Universal.Namespaces, Generic.Files.OneObjectStructurePerFile, Universal.Files.SeparateFunctionsFromOO -- Standalone smoke defines its own WordPress and repository fixtures.
// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter -- WordPress stubs preserve the original signatures.

namespace DataMachine\Core\Database\Agents {
	class Agents {
		public function get_by_slug( string $slug ): array {
			return $this->get_agent( 12 );
		}

		public function get_agent( int $id ): array {
			return array(
				'agent_id'     => $id,
				'agent_slug'   => 'page-editor',
				'owner_id'     => 7,
				'agent_config' => $GLOBALS['page_edit_agent_config'],
			);
		}
	}
}

namespace DataMachine\Core\Agents {
	class AgentSkills {
		public function __construct( array $agent ) {}
		public function listing(): array {
			return array(
				'own'    => array(),
				'shared' => array(),
			);
		}
	}
}

namespace {
	use AgentsAPI\AI\Approvals\WP_Agent_Approval_Decision;
	use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action;
	use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action_Store;
	use DataMachine\Abilities\AgentToolAbilities;
	use DataMachine\Abilities\Content\EditPostBlocksAbility;
	use DataMachine\Abilities\Content\GetPostBlocksAbility;
	use DataMachine\Abilities\Content\InsertContentAbility;
	use DataMachine\Abilities\Content\ReplacePostBlocksAbility;
	use DataMachine\Engine\AI\Tools\Global\PageEditTools;
	use DataMachine\Engine\AI\Tools\ToolPolicyResolver;

	$GLOBALS['page_edit_filters']      = array();
	$GLOBALS['page_edit_abilities']    = array();
	$GLOBALS['page_edit_agent_config'] = array();
	$GLOBALS['page_edit_user']         = 9;
	$GLOBALS['page_edit_owner_edits']  = true;

	function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ): void {
		$GLOBALS['page_edit_filters'][ $tag ][ $priority ][] = array( $callback, $accepted_args );
	}
	function apply_filters( $tag, $value, ...$args ) {
		$groups = $GLOBALS['page_edit_filters'][ $tag ] ?? array();
		ksort( $groups );
		foreach ( $groups as $callbacks ) {
			foreach ( $callbacks as list( $callback, $count ) ) {
				$value = $callback( ...array_slice( array( $value, ...$args ), 0, $count ) );
			}
		}
		return $value;
	}
	function current_action(): string {
		return '';
	}
	function doing_action( $tag = '' ): bool {
		return 'wp_abilities_api_init' === $tag;
	}

	require_once __DIR__ . '/bootstrap-unit.php';
	datamachine_tests_stub_resolution_request();

	class WP_Error {
		public function __construct( private string $code, private string $message, private array $data = array() ) {}
		public function get_error_message(): string {
			return $this->message;
		}
		public function get_error_code(): string {
			return $this->code;
		}
	}

	class WP_Ability {
		public function __construct( private array $definition ) {}
		public function get_input_schema(): array {
			return $this->definition['input_schema'];
		}
		public function get_label(): string {
			return $this->definition['label'];
		}
		public function get_description(): string {
			return $this->definition['description'];
		}
		public function get_name(): string {
			return array_search( $this, $GLOBALS['page_edit_abilities'], true );
		}
		public function get_category(): string {
			return $this->definition['category'];
		}
		public function get_meta(): array {
			return $this->definition['meta'];
		}
		public function execute( array $input ) {
			return ( $this->definition['permission_callback'] )( $input )
				? ( $this->definition['execute_callback'] )( $input )
				: new WP_Error( 'ability_invalid_permissions', 'Permission denied.' );
		}
	}
	class WP_Abilities_Registry {
		public static function get_instance(): self {
			return new self();
		}
		public function get_registered( $name = null ) {
			return null === $name ? wp_get_abilities() : wp_get_ability( $name );
		}
	}
	function wp_get_abilities(): array {
		return $GLOBALS['page_edit_abilities'];
	}
	class WP_AI_Client_Ability_Function_Resolver {
		public static function ability_name_to_function_name( string $name ): string {
			return str_replace( array( '/', '-' ), '_', $name );
		}
	}
	function wp_register_ability( $name, $definition ): void {
		$GLOBALS['page_edit_abilities'][ $name ] = new WP_Ability( $definition );
	}
	function wp_get_ability( $name ): ?WP_Ability {
		return $GLOBALS['page_edit_abilities'][ $name ] ?? null;
	}
	function wp_has_ability( $name ): bool {
		return null !== wp_get_ability( $name );
	}
	function is_wp_error( $value ): bool {
		return $value instanceof WP_Error;
	}
	function __( $text, $domain = '' ): string {
		return $text;
	}
	function absint( $value ): int {
		return abs( (int) $value );
	}
	function sanitize_key( $value ): string {
		return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $value ) );
	}
	function get_option( $key, $fallback = false ) {
		return $fallback;
	}
	function get_current_user_id(): int {
		return $GLOBALS['page_edit_user'];
	}
	function wp_set_current_user( $user_id ): void {
		$GLOBALS['page_edit_user'] = $user_id;
	}
	function is_user_logged_in(): bool {
		return true;
	}
	function user_can( $user_id, $cap, ...$args ): bool {
		return 9 === $user_id || ( 7 === $user_id && ( 'datamachine_use_tools' === $cap || ( 'edit_post' === $cap && $GLOBALS['page_edit_owner_edits'] ) ) );
	}
	function current_user_can( $cap, ...$args ): bool {
		return user_can( get_current_user_id(), $cap, ...$args );
	}
	function wp_generate_uuid4(): string {
		static $sequence = 0;
		return sprintf( '12345678-1234-4000-8000-%012d', ++$sequence );
	}
	function wp_strip_all_tags( $text ): string {
		return strip_tags( $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- WordPress is not loaded.
	}
	function wp_kses_post( $text ): string {
		return $text;
	}
	function is_multisite(): bool {
		return false;
	}
	function get_current_blog_id(): int {
		return 1;
	}

	class WP_Post {
		public string $post_type    = 'page';
		public string $post_title   = 'Example page';
		public string $post_content = '<!-- wp:paragraph --><p>Before</p><!-- /wp:paragraph -->';
	}
	$GLOBALS['page_edit_post'] = new WP_Post();
	function get_post( $id ): ?WP_Post {
		return 42 === $id ? $GLOBALS['page_edit_post'] : null;
	}
	function parse_blocks( $content ): array {
		$html = preg_replace( '/<!-- .*? -->/', '', $content );
		return array(
			array(
				'blockName'    => 'core/paragraph',
				'attrs'        => array(),
				'innerBlocks'  => array(),
				'innerHTML'    => $html,
				'innerContent' => array( $html ),
			),
		);
	}
	function serialize_block( $block ): string {
		return '<!-- wp:paragraph -->' . implode( '', $block['innerContent'] ) . '<!-- /wp:paragraph -->';
	}
	function serialize_blocks( $blocks ): string {
		return implode( '', array_map( 'serialize_block', $blocks ) );
	}
	function wp_update_post( $data, $wp_error = false ): int {
		get_post( $data['ID'] )->post_content = $data['post_content'];
		return $data['ID'];
	}

	class Page_Edit_Smoke_Store implements WP_Agent_Pending_Action_Store {
		public array $actions = array();
		public function store( WP_Agent_Pending_Action $action ): bool {
			$this->actions[ $action->get_action_id() ] = $action;
			return true;
		}
		public function get( string $action_id, bool $include_resolved = false ): ?WP_Agent_Pending_Action {
			return $this->actions[ $action_id ] ?? null;
		}
		public function list( array $filters = array() ): array {
			return array_values( $this->actions );
		}
		public function summary( array $filters = array() ): array {
			return array();
		}
		public function record_resolution( string $action_id, WP_Agent_Approval_Decision $decision, string $resolver, $result = null, ?string $error = null, array $metadata = array() ): bool {
			return false;
		}
		public function expire( ?string $before = null ): int {
			return 0;
		}
		public function delete( string $action_id ): bool {
			return false;
		}
	}

	$store = new Page_Edit_Smoke_Store();
	add_filter( 'wp_agent_pending_action_store', static fn() => $store );
	$session_id = 'page-edit-session';
	add_filter( 'agents_api_current_session_id', static function () use ( &$session_id ): string {
		return $session_id;
	} );

	new GetPostBlocksAbility();
	new EditPostBlocksAbility();
	new ReplacePostBlocksAbility();
	new InsertContentAbility();
	new PageEditTools();

	$check = static function ( bool $condition, string $message ): void {
		if ( ! $condition ) {
			throw new RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI assertion.
		}
	};
	$tools = static fn(): array => array_column( AgentToolAbilities::listTools( array(
		'agent_slug'     => 'page-editor',
		'site_abilities' => true,
	) )['tools'], null, 'name' );
	$run   = static fn( string $tool, array $parameters = array() ) => AgentToolAbilities::runTool(
		array(
			'agent_slug' => 'page-editor',
			'tool'       => $tool,
			'parameters' => $parameters + array( 'post_id' => 42 ),
		)
	);

	$proposals = array(
		'propose_edit_post_blocks'    => array(
			'edits' => array(
				array(
					'block_index' => 0,
					'find'        => 'Before',
					'replace'     => 'After',
				),
			),
		),
		'propose_replace_post_blocks' => array(
			'replacements' => array(
				array(
					'block_index' => 0,
					'new_content' => '<p>After</p>',
				),
			),
		),
		'propose_insert_content'      => array(
			'content'  => 'More',
			'position' => 'end',
		),
	);
	$listed    = $tools();
	foreach ( array( 'get_post_blocks', ...array_keys( $proposals ) ) as $name ) {
		$check( isset( $listed[ $name ] ), "$name is missing from the outside runtime." );
		$check( ! isset( $listed[ $name ]['parameters']['properties']['preview'] ), "$name exposes preview." );
		foreach ( array( 'pipeline', 'system' ) as $tool_mode ) {
			$resolved = ( new ToolPolicyResolver() )->resolve( array(
				'mode'       => $tool_mode,
				'allow_only' => array( $name ),
			) );
			$check( ! isset( $resolved[ $name ] ), "$name leaked into $tool_mode mode." );
		}
	}
	$check( ! isset( $listed['insert_content'] ), 'The legacy insertion wrapper bypasses runtime proposal rules.' );
	$system_tools = ( new ToolPolicyResolver() )->resolve( array( 'mode' => 'system' ) );
	$check( isset( $system_tools['insert_content'] ), 'System mode lost its existing insertion tool.' );
	$check( true === $listed['get_post_blocks']['readonly'], 'Block reading must be read-only.' );
	$read = $run( 'get_post_blocks', array( 'prefer_autosave' => false ) );
	$check( '<p>Before</p>' === ( $read['result']['blocks'][0]['inner_html'] ?? null ), 'Block read failed: ' . ( $read['error'] ?? 'unexpected content' ) );

	$original = get_post( 42 )->post_content;
	foreach ( $proposals as $name => $params ) {
		foreach ( array( array(), array( 'preview' => false ) ) as $extra ) {
			$result = $run( $name, $params + $extra );
			$check( 'approval_required' === ( $result['result']['type'] ?? null ), "$name did not return a canonical approval: " . ( $result['error'] ?? 'unexpected result' ) );
			$pending = $store->get( $result['result']['payload']['action_id'] );
			$check( substr( $name, strlen( 'propose_' ) ) === $pending?->get_kind(), 'Expected an existing content approval kind.' );
			$check( 'page-edit-session' === $pending->get_session_id() && 'user:9' === $pending->get_creator() && 'agent:12' === $pending->get_agent(), 'Approval lost the trusted conversation, requester or agent.' );
			$check( get_post( 42 )->post_content === $original, "$name wrote before approval." );
		}
	}

	$count      = count( $store->actions );
	$session_id = '';
	$result     = $run( 'propose_insert_content', $proposals['propose_insert_content'] );
	$check( false === ( $result['success'] ?? null ) && count( $store->actions ) === $count, 'Outside a conversation, proposals must not stage.' );
	$session_id = 'page-edit-session';

	$GLOBALS['page_edit_owner_edits'] = false;
	foreach ( $proposals as $name => $params ) {
		$result = $run( $name, $params );
		$check( false === ( $result['success'] ?? null ) && str_contains( $result['error'], 'ermission' ), "$name did not enforce the owner's permissions: " . ( $result['error'] ?? 'unexpected success' ) );
	}
	$read = $run( 'get_post_blocks' );
	$check( false === ( $read['success'] ?? null ) && str_contains( $read['error'], 'Permission' ), 'A read bypassed the owner permission check.' );
	$check( count( $store->actions ) === $count && get_post( 42 )->post_content === $original, 'A denied proposal staged or wrote content.' );
	$check( 9 === get_current_user_id(), 'The requester was not restored.' );

	$GLOBALS['page_edit_agent_config']['tool_policy'] = array(
		'mode'  => 'deny',
		'tools' => array( 'datamachine/edit-post-blocks' ),
	);
	$check( ! isset( $tools()['propose_edit_post_blocks'] ), 'Saved policy did not hide the edit tool.' );
	$check( is_wp_error( $run( 'propose_edit_post_blocks', $proposals['propose_edit_post_blocks'] ) ), 'Saved policy did not block execution.' );

	echo "Page edit tools smoke passed.\n";
}

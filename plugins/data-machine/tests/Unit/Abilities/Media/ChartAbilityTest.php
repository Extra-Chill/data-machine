<?php
/**
 * Public chart rendering and runtime tool contracts.
 *
 * @package DataMachine\Tests\Unit\Abilities\Media
 */

namespace DataMachine\Tests\Unit\Abilities\Media;

use AgentsAPI\AI\Tools\WP_Agent_Tool_Declaration;
use AgentsAPI\AI\WP_Agent_Execution_Principal;
use DataMachine\Abilities\Media\ChartAbility;
use DataMachine\Abilities\Media\GDRenderer;
use DataMachine\Engine\AI\Tools\Global\MakeChart;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Core\FilesRepository\DirectoryManager;
use WP_UnitTestCase;

class ChartAbilityTest extends WP_UnitTestCase {

	private const INPUT = array(
		'title'  => 'Visitor activity',
		'labels' => array( 'Monday', 'Tuesday', 'Wednesday' ),
		'series' => array(
			array(
				'label'  => 'Visits',
				'values' => array(
					12,
					null,
					array(
						'value'     => 15,
						'estimated' => true,
					),
				),
			),
		),
	);

	private array $cleanup = array();

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		array_map( 'wp_delete_file', $this->cleanup );
		$this->cleanup = array();
		remove_filter( 'datamachine_make_chart_enabled', '__return_true' );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function create_agent( int $owner ): void {
		$agents = new Agents();
		$id     = $agents->create_if_missing( 'chart-bot', 'Chart Bot', $owner );
		$agents->update_agent( $id, array(
			'agent_config' => array(
				'tool_policy' => array(
					'mode'  => 'allow',
					'tools' => array( 'make_chart' ),
				),
			),
		) );
	}

	private function run_chart( array $parameters = self::INPUT ): array|\WP_Error {
		return wp_get_ability( 'datamachine/run-agent-tool' )->execute( array(
			'agent_slug' => 'chart-bot',
			'tool'       => 'make_chart',
			'parameters' => $parameters,
		) );
	}

	public function test_tool_discovery_respects_environment_and_opt_in(): void {
		$local = 'local' === wp_get_environment_type();
		$this->create_agent( get_current_user_id() );
		$list  = static fn() => array_column( wp_get_ability( 'datamachine/list-agent-tools' )->execute( array( 'agent_slug' => 'chart-bot' ) )['tools'], null, 'name' );
		$this->assertSame( $local, isset( $list()['make_chart'] ) );
		$agent = new \WP_Agent( 'chart-bot', array( 'label' => 'Chart Bot' ) );
		$this->assertSame( $local, isset( MakeChart::chat_declaration( array(), $agent )[ ChartAbility::NAME ] ) );
		if ( ! $local ) {
			$this->assertSame( 'tool_not_available', $this->run_chart()->get_error_code() );
			$config = apply_filters( 'agents_api_runtime_agent_config', array( 'enabled_tools' => array( ChartAbility::NAME ) ), $agent );
			$this->assertNotContains( ChartAbility::NAME, $config['enabled_tools'] );
		}

		add_filter( 'datamachine_make_chart_enabled', '__return_true' );
		$tool = $list()['make_chart'];
		$this->assertTrue( $tool['readonly'] );
		$this->assertFalse( $tool['approval'] );
		$this->assertArrayNotHasKey( 'output', (array) $tool['parameters']['properties'] );
		$this->assertArrayNotHasKey( 'width', (array) $tool['parameters']['properties'] );
		$config = apply_filters( 'agents_api_runtime_agent_config', array(), $agent );
		$this->assertContains( ChartAbility::NAME, $config['enabled_tools'] );
		$chat = apply_filters( 'agents_api_runtime_tool_declarations', array(), $agent );
		$this->assertSame( ChartAbility::NAME, WP_Agent_Tool_Declaration::normalizeForConversationRequest( $chat[ ChartAbility::NAME ] )['name'] );
	}

	public function test_admin_owned_bot_publishes_a_png_and_returns_markdown(): void {
		$this->require_gd();
		add_filter( 'datamachine_make_chart_enabled', '__return_true' );
		$this->create_agent( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$result = $this->run_chart();
		$this->assertNotWPError( $result );
		$this->assertTrue( $result['success'], $result['error'] ?? '' );
		$this->assert_published_png( $result );
	}

	private function assert_published_png( array $result ): void {
		$url    = $result['result']['url'];
		$upload = wp_upload_dir();
		$this->assertStringStartsWith( $upload['baseurl'] . '/datamachine-files/', $url );
		$this->assertMatchesRegularExpression( '/[a-f0-9-]{36}\.png$/', $url );
		$path            = $upload['basedir'] . substr( $url, strlen( $upload['baseurl'] ) );
		$this->cleanup[] = $path;
		$this->assertFileExists( $path );
		$this->assertSame( IMAGETYPE_PNG, getimagesize( $path )[2] );
		$this->assertSame( "![Visitor activity: bar chart of Visits by category](<{$url}>)", $result['result']['markdown'] );
	}

	public function test_native_chat_executor_applies_caller_permissions(): void {
		add_filter( 'datamachine_make_chart_enabled', '__return_true' );
		$this->create_agent( get_current_user_id() );
		$tool      = array(
			'tool_name'  => ChartAbility::NAME,
			'parameters' => self::INPUT,
		);
		$agent     = new \WP_Agent( 'chart-bot', array( 'label' => 'Chart Bot' ) );
		$chat      = apply_filters( 'agents_api_runtime_tool_declarations', array(), $agent )[ ChartAbility::NAME ];
		$executors = apply_filters( 'agents_api_tool_executors', array(), array( 'agent_slug' => 'chart-bot' ) );
		$executor  = $executors[ $chat['runtime']['executor_target'] ];
		$person    = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$result    = $executor->executeWP_Agent_Tool_Call( $tool, $chat, array(
			'agent_slug' => 'chart-bot',
			'principal'  => WP_Agent_Execution_Principal::user_session( $person, 'chart-bot', WP_Agent_Execution_Principal::REQUEST_CONTEXT_REST )->to_array(),
		) );
		$this->assertFalse( $result['success'] );
		$this->assertStringContainsString( 'image rendering permission', $result['error'] );
	}

	public function test_native_chat_returns_the_image_to_an_authorized_caller(): void {
		$this->require_gd();
		add_filter( 'datamachine_make_chart_enabled', '__return_true' );
		$this->create_agent( get_current_user_id() );
		$agent  = new \WP_Agent( 'chart-bot', array( 'label' => 'Chart Bot' ) );
		$chat   = apply_filters( 'agents_api_runtime_tool_declarations', array(), $agent )[ ChartAbility::NAME ];
		$core   = new \AgentsAPI\AI\Tools\WP_Agent_Tool_Execution_Core();
		$result = $core->executePreparedTool(
			array(
				'tool_name'  => ChartAbility::NAME,
				'parameters' => self::INPUT,
			),
			$chat,
			new \AgentsAPI\AI\Tools\WP_Agent_Ability_Tool_Executor(),
			array(
				'agent_slug' => 'chart-bot',
				'principal'  => WP_Agent_Execution_Principal::user_session( get_current_user_id(), 'chart-bot', WP_Agent_Execution_Principal::REQUEST_CONTEXT_REST )->to_array(),
			)
		);
		$this->assertTrue( $result['success'], $result['error'] ?? '' );
		$this->assertSame( ChartAbility::NAME, $result['tool_name'] );
		$this->assert_published_png( $result );
	}

	public function test_private_writes_only_an_owner_readable_temp_png(): void {
		$this->require_gd();
		$root   = ( new DirectoryManager() )->get_standalone_files_directory();
		$before = glob( $root . '/*.png' );
		$result = wp_get_ability( 'datamachine/render-chart' )->execute( self::INPUT + array(
			'output' => 'private',
			'table'  => true,
			'width'  => 720,
		) );
		$this->assertNotWPError( $result );
		$this->cleanup = $result['file_paths'];
		$path          = $result['file_paths'][0];
		$this->assertSame( 0600, fileperms( $path ) & 0777 );
		$this->assertArrayNotHasKey( 'file_urls', $result );
		$this->assertSame( $before, glob( $root . '/*.png' ) );
		$this->assertSame( 720, getimagesize( $path )[0] );
		$this->assertSame( array(), $result['warnings'] );
	}

	public function test_caller_and_bot_owner_still_need_image_permission(): void {
		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->create_agent( $subscriber );
		add_filter( 'datamachine_make_chart_enabled', '__return_true' );
		$result = $this->run_chart();
		$this->assertNotWPError( $result );
		$this->assertFalse( $result['success'] );
		$this->assertStringContainsString( 'image rendering permission', $result['error'] );
		wp_set_current_user( $subscriber );
		$error = wp_get_ability( 'datamachine/render-chart' )->execute( self::INPUT );
		$this->assertWPError( $error );
		$this->assertSame( 'ability_invalid_permissions', $error->get_error_code() );
	}

	public function test_invalid_input_also_reaches_the_tool_caller(): void {
		add_filter( 'datamachine_make_chart_enabled', '__return_true' );
		$this->create_agent( get_current_user_id() );
		$result = $this->run_chart( array( 'labels' => array() ) + self::INPUT );
		$this->assertNotWPError( $result );
		$this->assertFalse( $result['success'] );
		$this->assertStringContainsString( 'labels are required', $result['error'] );
	}

	public function test_private_png_draws_the_heading(): void {
		$this->require_gd();
		$font = ( new GDRenderer() )->get_font( 'heading' );
		$box  = @imagettfbbox( 20, 0, $font, 'Visitor activity' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Some GD builds report FreeType support but fail to measure text.
		if ( ! $box || max( $box[0], $box[2], $box[4], $box[6] ) === min( $box[0], $box[2], $box[4], $box[6] ) ) {
			$this->markTestSkipped( 'Working FreeType is required to verify drawn text.' );
		}
		$result = wp_get_ability( 'datamachine/render-chart' )->execute( self::INPUT + array( 'output' => 'private' ) );
		$this->assertNotWPError( $result );
		$this->cleanup = $result['file_paths'];
		$png           = imagecreatefrompng( $result['file_paths'][0] );
		$ink           = 0;
		for ( $y = 70; $y < 125; ++$y ) {
			for ( $x = 70; $x < 480; ++$x ) {
				$ink += 0xf0f4f8 === imagecolorat( $png, $x, $y ) ? 1 : 0;
			}
		}
		$this->assertGreaterThan( 100, $ink );
	}

	/** @dataProvider invalid_input */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'invalid_input' )]
	public function test_invalid_chart_input( array $input, string $message ): void {
		$error = wp_get_ability( 'datamachine/render-chart' )->execute( $input + self::INPUT );
		$this->assertWPError( $error );
		$this->assertStringContainsString( $message, $error->get_error_message() );
	}

	public static function invalid_input(): array {
		return array(
			'empty labels' => array( array( 'labels' => array() ), 'labels are required' ),
			'empty series' => array( array( 'series' => array() ), 'finite numeric value' ),
			'all gaps'     => array( array( 'series' => array( array( 'values' => array( null, null, null ) ) ) ), 'finite numeric value' ),
			'short series' => array( array( 'series' => array( array( 'values' => array( 1 ) ) ) ), 'exactly 3 values' ),
			'many labels'  => array( array( 'labels' => array_fill( 0, 101, 'Monday' ) ), 'too crowded' ),
			'many series'  => array( array( 'series' => array_fill( 0, 6, self::INPUT['series'][0] ) ), 'too crowded' ),
		);
	}

	private function require_gd(): void {
		if ( ! function_exists( 'imagecreatetruecolor' ) || ! function_exists( 'imagettfbbox' ) ) {
			$this->markTestSkipped( 'PHP GD with the FreeType functions is required to render a PNG.' );
		}
	}
}

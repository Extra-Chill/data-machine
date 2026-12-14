<?php
/**
 * Coverage for #4335: core datamachine/web-search with a provider seam.
 *
 * Runs against real WordPress: Abilities API registration, the
 * `web_search` permission, the not-configured path, provider selection
 * through the `datamachine_web_search_providers` filter, and migration of
 * the legacy data-machine-business `exa_search` key.
 *
 * @package DataMachine\Tests\Unit\Abilities
 * @see https://github.com/Extra-Chill/data-machine/issues/4335
 */

namespace DataMachine\Tests\Unit\Abilities;

use DataMachine\Abilities\PermissionHelper;
use DataMachine\Abilities\WebSearch\ExaWebSearchProvider;
use DataMachine\Abilities\WebSearch\WebSearchConfig;
use DataMachine\Abilities\WebSearch\WebSearchProvider;
use DataMachine\Abilities\WebSearchAbilities;
use WP_UnitTestCase;

class WebSearchAbilityTest extends WP_UnitTestCase {

	/** @var callable|null */
	private $provider_filter = null;

	public function set_up(): void {
		parent::set_up();

		new WebSearchAbilities();
		delete_site_option( WebSearchConfig::OPTION );
	}

	public function tear_down(): void {
		if ( null !== $this->provider_filter ) {
			remove_filter( WebSearchAbilities::PROVIDER_FILTER, $this->provider_filter );
			$this->provider_filter = null;
		}
		ExaWebSearchProvider::$http_post = null;
		delete_site_option( WebSearchConfig::OPTION );
		PermissionHelper::clear_agent_context();
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	private function login_as( string $role ): int {
		$user_id = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $user_id );
		return $user_id;
	}

	private function fake_provider( string $id ): WebSearchProvider {
		return new class( $id ) implements WebSearchProvider {
			public function __construct( private string $id ) {}
			public function get_id(): string {
				return $this->id;
			}
			public function get_label(): string {
				return ucfirst( $this->id );
			}
			public function get_config_fields(): array {
				return array( 'token' => array( 'type' => 'password' ) );
			}
			public function is_configured( array $config ): bool {
				return ! empty( $config['token'] );
			}
			public function get_setup_instructions(): string {
				return 'Set a token.';
			}
			public function search( array $input, array $config ) {
				return array(
					array(
						'title' => $this->id . ': ' . $input['query'],
						'url'   => 'https://' . $this->id . '.example/',
					),
				);
			}
		};
	}

	public function test_contributor_can_web_search_and_subscriber_cannot(): void {
		$this->login_as( 'contributor' );
		$this->assertTrue( PermissionHelper::can( 'web_search' ) );
		$ability = wp_get_ability( 'datamachine/web-search' );
		$this->assertNotNull( $ability );
		$this->assertTrue( $ability->check_permissions( array( 'query' => 'x' ) ) );

		$this->login_as( 'subscriber' );
		$this->assertFalse( PermissionHelper::can( 'web_search' ) );
		$this->assertNotTrue( $ability->check_permissions( array( 'query' => 'x' ) ) );
	}

	public function test_agent_token_ceiling_bounds_web_search(): void {
		$owner_id = self::factory()->user->create( array( 'role' => 'contributor' ) );

		PermissionHelper::set_agent_context( 321, $owner_id, array( 'edit_posts' ), 654 );
		$this->assertTrue( PermissionHelper::can( 'web_search' ) );

		PermissionHelper::clear_agent_context();
		PermissionHelper::set_agent_context( 321, $owner_id, array( 'read' ), 654 );
		$this->assertFalse( PermissionHelper::can( 'web_search' ) );
	}

	public function test_unconfigured_site_returns_not_configured_error(): void {
		$this->login_as( 'administrator' );

		$result = wp_get_ability( 'datamachine/web-search' )->execute( array( 'query' => 'wordpress' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'web_search_not_configured', $result->get_error_code() );
		$this->assertSame( 503, $result->get_error_data()['status'] );
		$this->assertStringContainsString( 'Exa API key', $result->get_error_message() );
	}

	public function test_filter_registered_provider_is_auto_selected(): void {
		$this->login_as( 'administrator' );
		$this->provider_filter = function ( array $providers ): array {
			$providers['brave'] = $this->fake_provider( 'brave' );
			return $providers;
		};
		add_filter( WebSearchAbilities::PROVIDER_FILTER, $this->provider_filter );
		WebSearchConfig::save( array( 'providers' => array( 'brave' => array( 'token' => 'T' ) ) ) );

		$result = wp_get_ability( 'datamachine/web-search' )->execute( array( 'query' => 'wordpress' ) );

		$this->assertIsArray( $result );
		$this->assertSame( 'brave', $result['provider'] );
		$this->assertSame( 'brave: wordpress', $result['results'][0]['title'] );
	}

	/**
	 * @dataProvider exa_http_errors
	 */
	public function test_exa_upstream_error_preserves_status( int $status, string $message, string $code, bool $retryable ): void {
		$this->login_as( 'administrator' );
		WebSearchConfig::save( array( 'providers' => array( 'exa' => array( 'api_key' => 'TEST' ) ) ) );
		ExaWebSearchProvider::$http_post = static fn() => array(
			'success'     => false,
			'status_code' => $status,
			'data'        => wp_json_encode( array( 'error' => $message ) ),
		);

		$result = wp_get_ability( 'datamachine/web-search' )->execute( array( 'query' => 'wordpress' ) );

		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertStringContainsString( $message, $result->get_error_message() );
		$this->assertSame(
			array(
				'status'          => 502,
				'upstream_status' => $status,
				'provider'        => 'exa',
				'retryable'       => $retryable,
			),
			$result->get_error_data()
		);
	}

	public static function exa_http_errors(): array {
		return array(
			'credits exhausted' => array( 402, 'You have exceeded your credits limit', 'web_search_quota_exceeded', false ),
			'rate limited'      => array( 429, 'Rate limit exceeded', 'web_search_rate_limited', true ),
			'server error'      => array( 500, 'Server error', 'web_search_failed', true ),
		);
	}

	public function test_legacy_exa_search_key_is_migrated_and_used(): void {
		$this->login_as( 'administrator' );
		update_site_option(
			WebSearchConfig::OPTION,
			array(
				'exa_search'    => array( 'api_key' => 'LEGACY' ),
				'google_search' => array( 'api_key' => 'G' ),
			)
		);
		$sent                            = array();
		ExaWebSearchProvider::$http_post = static function ( $url, $options ) use ( &$sent ) {
			$sent = $options;
			return array(
				'success'     => true,
				'status_code' => 200,
				'data'        => wp_json_encode( array( 'results' => array( array( 'title' => 'T', 'url' => 'https://example.com' ) ) ) ),
			);
		};

		$result = wp_get_ability( 'datamachine/web-search' )->execute( array( 'query' => 'wordpress' ) );

		$this->assertIsArray( $result );
		$this->assertSame( 'exa', $result['provider'] );
		$this->assertSame( 'LEGACY', $sent['headers']['x-api-key'] );
		$stored = get_site_option( WebSearchConfig::OPTION );
		$this->assertSame( 'LEGACY', $stored['web_search']['providers']['exa']['api_key'] );
		$this->assertSame( array( 'api_key' => 'LEGACY' ), $stored['exa_search'] );
		$this->assertSame( array( 'api_key' => 'G' ), $stored['google_search'] );
	}
}

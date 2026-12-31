<?php
/**
 * PinterestAnalyticsAbility tests.
 *
 * @package DataMachineSocials\Tests\Unit\Abilities\Pinterest
 */

namespace DataMachineSocials\Tests\Unit\Abilities\Pinterest;

use DataMachineSocials\Abilities\Pinterest\PinterestAnalyticsAbility;
use DataMachineSocials\Handlers\Pinterest\PinterestAuth;
use WP_UnitTestCase;

class PinterestAnalyticsAbilityTest extends WP_UnitTestCase {

	private PinterestAnalyticsAbility $ability;

	private PinterestAuth $auth;

	/**
	 * Requested URLs.
	 *
	 * @var string[]
	 */
	private array $urls = array();

	public function set_up(): void {
		parent::set_up();
		delete_site_option( 'datamachine_auth_data' );
		$this->auth = new PinterestAuth();
		$this->auth->save_account(
			array(
				'access_token'     => 'pinterest_test_token',
				'refresh_token'    => 'pinterest_refresh_token',
				'token_expires_at' => time() + 30 * DAY_IN_SECONDS,
			)
		);

		\DataMachine\Abilities\AuthAbilities::clearCache();
		add_filter( 'datamachine_auth_providers', function ( $providers ) {
			$providers['pinterest'] = $this->auth;
			return $providers;
		} );
		$this->ability = new PinterestAnalyticsAbility();
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'datamachine_auth_providers' );
		\DataMachine\Abilities\AuthAbilities::clearCache();
		delete_site_option( 'datamachine_auth_data' );
		parent::tear_down();
	}

	public function test_account_defaults_request_outbound_clicks_and_summarize_totals(): void {
		$this->respond_with(
			array(
				'all' => array(
					'summary_metrics' => array( 'IMPRESSION' => 10000, 'SAVE' => 50, 'PIN_CLICK' => 300, 'OUTBOUND_CLICK' => 3 ),
					'daily_metrics'   => array(),
				),
			)
		);

		$result = $this->ability->execute( array() );

		$this->assertSame( 'IMPRESSION,SAVE,PIN_CLICK,OUTBOUND_CLICK', $this->query( 0 )['metric_types'] );
		$this->assertSame( 10000, $result['summary']['impression'] );
		$this->assertSame( 3, $result['summary']['outbound_click'] );
		$this->assertSame( 0.03, $result['summary']['outbound_click_rate'] );
		$this->assertSame( 3.0, $result['summary']['click_rate'] );
	}

	public function test_pin_summary_keeps_zero_totals(): void {
		$this->respond_with( array( 'all' => array( 'summary_metrics' => array( 'IMPRESSION' => 0, 'OUTBOUND_CLICK' => 0 ) ) ) );

		$result = $this->ability->execute( array( 'action' => 'pin', 'pin_id' => '123' ) );

		$this->assertStringContainsString( '/v5/pins/123/analytics?', $this->urls[0] );
		$this->assertSame( array( 'impression' => 0, 'outbound_click' => 0, 'pin_id' => '123' ), $result['summary'] );
	}

	public function test_unsupported_metric_is_named_and_not_requested(): void {
		$this->respond_with( array() );

		$result = $this->ability->execute( array( 'metrics' => array( 'IMPRESSION', 'closeup' ) ) );
		$this->assertWPError( $result );
		$this->assertStringContainsString( 'CLOSEUP', $result->get_error_message() );

		// Valid for the account, silently ignored by the pin endpoint.
		$result = $this->ability->execute( array( 'action' => 'pin', 'pin_id' => '123', 'metrics' => array( 'ENGAGEMENT' ) ) );
		$this->assertWPError( $result );
		$this->assertSame( array(), $this->urls );
	}

	public function test_top_pins_ranks_by_outbound_clicks(): void {
		$this->respond_with(
			array(
				'sort_by' => 'OUTBOUND_CLICK',
				'pins'    => array(
					array( 'pin_id' => '123', 'metrics' => array( 'IMPRESSION' => 1000, 'OUTBOUND_CLICK' => 2 ) ),
				),
			)
		);

		$result = $this->ability->execute( array( 'action' => 'top_pins', 'limit' => 80 ) );

		$this->assertSame( 'OUTBOUND_CLICK', $this->query( 0 )['sort_by'] );
		$this->assertSame( '50', $this->query( 0 )['num_of_pins'] );
		$this->assertSame(
			array( 'pin_id' => '123', 'impression' => 1000, 'outbound_click' => 2, 'outbound_click_rate' => 0.2 ),
			$result['summary']['pins'][0]
		);
	}

	public function test_board_action_is_rejected(): void {
		$result = $this->ability->execute( array( 'action' => 'board', 'board_id' => '123' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'invalid_param', $result->get_error_code() );
	}

	private function respond_with( array $body ): void {
		add_filter( 'pre_http_request', function ( $preempt, $args, $url ) use ( $body ) {
			$this->urls[] = $url;
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => wp_json_encode( $body ),
			);
		}, 10, 3 );
	}

	private function query( int $request ): array {
		wp_parse_str( (string) wp_parse_url( $this->urls[ $request ], PHP_URL_QUERY ), $query );
		return $query;
	}
}

<?php
/**
 * Permission tests for the Google Analytics ability.
 *
 * @package DataMachineBusiness\Tests\Unit\Abilities\Analytics
 * @see https://github.com/Extra-Chill/data-machine/issues/4621
 */

namespace DataMachineBusiness\Tests\Unit\Abilities\Analytics;

use DataMachine\Abilities\PermissionHelper;
use WP_UnitTestCase;

class GoogleAnalyticsPermissionTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();

		// Exercise the web capability checks even when the runner defines WP_CLI.
		add_filter( 'datamachine_trusted_runtime_context', '__return_false' );
	}

	public function tear_down(): void {
		remove_filter( 'datamachine_trusted_runtime_context', '__return_false' );
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * @dataProvider analytics_access_cases
	 */
	public function test_google_analytics_permission( ?string $capability, bool $can_manage, bool $allowed ): void {
		$user = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		if ( null !== $capability ) {
			$user->add_cap( $capability );
		}
		wp_set_current_user( $user->ID );

		$this->assertSame( $can_manage, PermissionHelper::can_manage() );

		$ability = wp_get_ability( 'datamachine/google-analytics' );
		$this->assertNotNull( $ability );

		// Check the registered ability's gate without contacting GA4.
		$result = $ability->check_permissions( array( 'action' => 'date_stats' ) );
		$this->assertSame( $allowed, true === $result );
	}

	public static function analytics_access_cases(): array {
		return array(
			'analytics reader'                 => array( 'datamachine_view_analytics', false, true ),
			'no analytics or manage capability' => array( null, false, false ),
			'manager'                          => array( 'datamachine_manage_flows', true, true ),
		);
	}
}

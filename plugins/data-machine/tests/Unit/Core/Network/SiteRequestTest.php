<?php
/**
 * Work asked of another site runs once, there, as the person who asked.
 *
 * @package DataMachine\Tests\Unit\Core\Network
 */

namespace DataMachine\Tests\Unit\Core\Network;

use DataMachine\Core\Network\SiteRequest;
use WP_UnitTestCase;

class SiteRequestTest extends WP_UnitTestCase {

	public function test_the_sites_of_a_network_are_separate_by_default(): void {
		$this->assertSame( array(), SiteRequest::sites() );
		$this->assertSame( 'sites_are_separate', SiteRequest::run( 2, 'test/who', array() )->get_error_code() );
	}

	public function test_a_request_works_once_for_people_who_manage_the_site(): void {
		$admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		SiteRequest::allow( 'test/who', static fn( array $input ): array|\WP_Error => $input ? new \WP_Error( 'no', 'Not today.' ) : array( 'user' => get_current_user_id() ) );
		$token   = str_repeat( 'a', 64 );
		$request = new \WP_REST_Request( 'POST' );
		$request->set_body_params( array( 'token' => $token ) );
		$answer  = static function ( array $work ) use ( $admin, $token, $request ): mixed {
			set_site_transient( 'datamachine_site_request_' . $token, $work + array( 'blog_id' => get_current_blog_id(), 'user_id' => $admin, 'owner_id' => null, 'operation' => 'test/who', 'input' => array() ), 60 );
			$answer = SiteRequest::handle( $request );
			return is_wp_error( $answer ) ? $answer->get_error_code() : ( $answer->get_data()['result'] ?? $answer->get_data()['error']['code'] );
		};
		// It answers signed out, as over HTTP.
		wp_set_current_user( 0 );

		$this->assertSame( array( 'user' => $admin ), $answer( array() ) );
		$this->assertSame( 0, get_current_user_id() );
		$this->assertWPError( SiteRequest::handle( $request ), 'A token works once.' );
		$this->assertSame( array( 'user' => $admin ), $answer( array( 'owner_id' => $admin ) ) );
		$this->assertSame( 'forbidden', $answer( array( 'user_id' => $editor ) ) );
		$this->assertSame( 'forbidden', $answer( array( 'owner_id' => $editor ) ), 'An agent needs its owner to manage the site too.' );
		$this->assertSame( 'forbidden', $answer( array( 'owner_id' => 0 ) ), 'Its owner may be gone.' );
		$this->assertSame( 'no', $answer( array( 'input' => array( 'fail' => true ) ) ) );
		$this->assertSame( 'rest_forbidden', $answer( array( 'blog_id' => get_current_blog_id() + 1 ) ) );
	}
}

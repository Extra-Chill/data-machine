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

	public function test_a_request_works_once_and_only_on_its_site(): void {
		$person = self::factory()->user->create();
		wp_set_current_user( $person );
		SiteRequest::allow( 'test/who', static fn( array $input ): array|\WP_Error => $input['fail'] ? new \WP_Error( 'no', 'Not today.' ) : array( 'user' => get_current_user_id() ) );
		$sent = null;
		$status = null;
		// The other site is this one, answering as it would over HTTP: signed out.
		add_filter( 'pre_http_request', static function ( $response, array $args ) use ( &$sent, &$status ): array {
			wp_set_current_user( 0 );
			$request = new \WP_REST_Request( 'POST' );
			$request->set_body_params( json_decode( $args['body'], true ) );
			$sent   = $request;
			$answer = rest_ensure_response( SiteRequest::handle( $request ) );
			$status = is_wp_error( $answer ) ? $answer->get_error_code() : $answer->get_status();
			return array( 'headers' => array(), 'cookies' => array(), 'response' => array( 'code' => 200, 'message' => '' ), 'body' => wp_json_encode( is_wp_error( $answer ) ? array( 'code' => $status ) : $answer->get_data() ) );
		}, 10, 2 );
		$ask = static function ( int $site, bool $fail = false ) use ( $person ): mixed {
			wp_set_current_user( $person );
			return SiteRequest::run( $site, 'test/who', array( 'fail' => $fail ) );
		};

		$this->assertSame( array( 'user' => $person ), $ask( get_current_blog_id() ) );
		$this->assertSame( 0, get_current_user_id(), 'The other site stays signed out afterwards.' );
		$this->assertWPError( SiteRequest::handle( $sent ), 'A token works once.' );
		$this->assertSame( 'Not today.', $ask( get_current_blog_id(), true )->get_error_message() );
		$this->assertSame( 'site_request_failed', $ask( get_current_blog_id() + 1 )->get_error_code() );
		$this->assertSame( 'rest_forbidden', $status );
	}
}

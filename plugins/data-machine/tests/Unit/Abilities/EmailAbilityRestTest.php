<?php
/**
 * Email and internal-links ability REST-runner tests.
 *
 * Covers the ability routes left behind after the datamachine/v1 email and
 * internal-links wrapper routes were deleted for #3456: the point is REST
 * visibility and permission wiring, not live IMAP.
 *
 * @package DataMachine\Tests\Unit\Abilities
 */

namespace DataMachine\Tests\Unit\Abilities;

use DataMachine\Abilities\InternalLinkingAbilities;
use WP_REST_Request;
use WP_UnitTestCase;

class EmailAbilityRestTest extends WP_UnitTestCase {

	private function act_as_admin(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );
	}

	private function act_as_subscriber(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $user_id );
	}

	private function run_ability( string $slug, array $input ): \WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/wp-abilities/v1/abilities/datamachine/' . $slug . '/run' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( wp_json_encode( array( 'input' => $input ) ) );

		return rest_do_request( $request );
	}

	public function test_rest_visible_get_orphaned_posts_round_trip(): void {
		$this->act_as_admin();

		// The empty graph must not include the installer post or a cached audit.
		foreach ( get_posts( array( 'post_type' => 'post', 'post_status' => 'publish', 'fields' => 'ids', 'numberposts' => -1 ) ) as $post_id ) {
			wp_delete_post( $post_id, true );
		}
		delete_transient( InternalLinkingAbilities::GRAPH_TRANSIENT_KEY );

		$response = $this->run_ability(
			'get-orphaned-posts',
			array(
				'post_type' => 'post',
				'limit'     => 10,
			)
		);

		$this->assertSame( 200, $response->get_status(), 'Ability run failed: ' . wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertTrue( $data['success'] );
		$this->assertSame( 0, $data['orphaned_count'] );
		$this->assertSame( array(), $data['orphaned_posts'] );
		$this->assertArrayHasKey( 'total_scanned', $data );
	}

	public function test_rest_visible_email_test_connection_resolves_to_ability(): void {
		$this->act_as_admin();

		// No mailbox is configured in the test environment. Reaching that error
		// proves the REST route resolves to the ability and the admin passes
		// its permission gate.
		$response = $this->run_ability( 'email-test-connection', array() );

		$this->assertSame( 'auth_ref_unresolved', $response->get_data()['code'] ?? '' );
	}

	public function test_rest_visible_email_ability_denies_user_without_capability(): void {
		$this->act_as_subscriber();

		$response = $this->run_ability( 'email-test-connection', array() );

		$this->assertSame( 403, $response->get_status() );
	}

	public function test_rest_visible_internal_links_ability_denies_user_without_capability(): void {
		$this->act_as_subscriber();

		$response = $this->run_ability( 'get-orphaned-posts', array( 'post_type' => 'post' ) );

		$this->assertSame( 403, $response->get_status() );
	}
}

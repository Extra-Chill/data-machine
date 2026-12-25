<?php
/**
 * Chat identity links tests: several actors per user per platform.
 *
 * @package DataMachine\Tests\Unit\Core\Agents
 */

namespace DataMachine\Tests\Unit\Core\Agents;

use DataMachine\Core\Agents\ChatIdentityLinks;
use WP_UnitTestCase;

class ChatIdentityLinksTest extends WP_UnitTestCase {

	private const PLATFORM = 'discord';

	private int $user_id;
	private int $other_id;

	public function set_up(): void {
		parent::set_up();

		$this->user_id  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->other_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );

		// WP_User_Query salts its cache with the users `last_changed` value,
		// which comes from microtime(). Some test runtimes return the
		// same value for back-to-back calls, so a lookup cached just before
		// a meta write can survive it. Drop cached user queries on every
		// user-meta write so lookups always see the current links.
		foreach ( array( 'added_user_meta', 'updated_user_meta', 'deleted_user_meta' ) as $hook ) {
			add_action( $hook, array( $this, 'flush_user_query_cache' ) );
		}
	}

	public function tear_down(): void {
		foreach ( array( 'added_user_meta', 'updated_user_meta', 'deleted_user_meta' ) as $hook ) {
			remove_action( $hook, array( $this, 'flush_user_query_cache' ) );
		}

		parent::tear_down();
	}

	public function flush_user_query_cache(): void {
		wp_cache_flush_group( 'user-queries' );
	}

	private function stored_actors( int $user_id, string $platform = self::PLATFORM ): array {
		return array_map( 'strval', get_user_meta( $user_id, ChatIdentityLinks::meta_key( $platform ), false ) );
	}

	public function test_agents_api_filter_returns_only_current_links_for_the_requested_user(): void {
		$this->assertIsArray( ChatIdentityLinks::link( $this->user_id, self::PLATFORM, 'actor-a' ) );

		$discord_link = array(
			'connector'        => 'discord',
			'external_user_id' => 'actor-a',
		);
		$existing_link = array(
			'connector'        => 'slack',
			'external_user_id' => 'actor-b',
		);

		$this->assertSame( array( $discord_link ), apply_filters( 'agents_api_identity_links', array(), $this->user_id ) );
		$this->assertSame( array( $existing_link, $discord_link ), apply_filters( 'agents_api_identity_links', array( $existing_link ), $this->user_id ) );
		$this->assertSame( array(), apply_filters( 'agents_api_identity_links', array(), $this->other_id ) );
		$this->assertSame( array( $existing_link ), apply_filters( 'agents_api_identity_links', array( $existing_link ), 0 ) );

		$this->assertTrue( ChatIdentityLinks::unlink( $this->user_id, self::PLATFORM, 'actor-a' ) );
		$this->assertSame( array(), apply_filters( 'agents_api_identity_links', array(), $this->user_id ) );
	}

	public function test_two_actors_on_one_platform_both_resolve_to_the_user(): void {
		$this->assertIsArray( ChatIdentityLinks::link( $this->user_id, self::PLATFORM, 'actor-a' ) );
		$this->assertIsArray( ChatIdentityLinks::link( $this->user_id, self::PLATFORM, 'actor-b' ) );

		$this->assertSame( $this->user_id, ChatIdentityLinks::resolve_user_id( self::PLATFORM, 'actor-a' ) );
		$this->assertSame( $this->user_id, ChatIdentityLinks::resolve_user_id( self::PLATFORM, 'actor-b' ) );
		$this->assertEqualsCanonicalizing( array( 'actor-a', 'actor-b' ), $this->stored_actors( $this->user_id ) );
	}

	public function test_relinking_the_same_actor_adds_no_duplicate_row(): void {
		ChatIdentityLinks::link( $this->user_id, self::PLATFORM, 'actor-a' );
		$again = ChatIdentityLinks::link( $this->user_id, self::PLATFORM, 'actor-a' );

		$this->assertSame(
			array(
				'user_id'  => $this->user_id,
				'platform' => self::PLATFORM,
				'actor_id' => 'actor-a',
			),
			$again
		);
		$this->assertSame( array( 'actor-a' ), $this->stored_actors( $this->user_id ) );
	}

	public function test_second_user_cannot_link_an_actor_the_first_holds(): void {
		ChatIdentityLinks::link( $this->user_id, self::PLATFORM, 'actor-a' );
		ChatIdentityLinks::link( $this->user_id, self::PLATFORM, 'actor-b' );

		$conflict = ChatIdentityLinks::link( $this->other_id, self::PLATFORM, 'actor-b' );
		$this->assertWPError( $conflict );
		$this->assertSame( 'chat_identity_conflict', $conflict->get_error_code() );
		$this->assertSame( array(), $this->stored_actors( $this->other_id ) );
		$this->assertSame( $this->user_id, ChatIdentityLinks::resolve_user_id( self::PLATFORM, 'actor-b' ) );
	}

	public function test_unlink_with_actor_removes_only_that_actor(): void {
		ChatIdentityLinks::link( $this->user_id, self::PLATFORM, 'actor-a' );
		ChatIdentityLinks::link( $this->user_id, self::PLATFORM, 'actor-b' );

		$this->assertTrue( ChatIdentityLinks::unlink( $this->user_id, self::PLATFORM, 'actor-a' ) );

		$this->assertSame( 0, ChatIdentityLinks::resolve_user_id( self::PLATFORM, 'actor-a' ) );
		$this->assertSame( $this->user_id, ChatIdentityLinks::resolve_user_id( self::PLATFORM, 'actor-b' ) );
		$this->assertSame( array( 'actor-b' ), $this->stored_actors( $this->user_id ) );

		// Unlinking an actor the user does not hold removes nothing.
		$this->assertFalse( ChatIdentityLinks::unlink( $this->user_id, self::PLATFORM, 'actor-a' ) );
		$this->assertSame( array( 'actor-b' ), $this->stored_actors( $this->user_id ) );

		// An actor ID that fails normalization never widens to removing all links.
		$this->assertFalse( ChatIdentityLinks::unlink( $this->user_id, self::PLATFORM, str_repeat( 'x', ChatIdentityLinks::MAX_ACTOR_ID_LENGTH + 1 ) ) );
		$this->assertSame( array( 'actor-b' ), $this->stored_actors( $this->user_id ) );
	}

	public function test_unlink_without_actor_removes_all_links_on_the_platform(): void {
		ChatIdentityLinks::link( $this->user_id, self::PLATFORM, 'actor-a' );
		ChatIdentityLinks::link( $this->user_id, self::PLATFORM, 'actor-b' );
		ChatIdentityLinks::link( $this->user_id, 'other-platform', 'actor-c' );

		$this->assertTrue( ChatIdentityLinks::unlink( $this->user_id, self::PLATFORM ) );

		$this->assertSame( 0, ChatIdentityLinks::resolve_user_id( self::PLATFORM, 'actor-a' ) );
		$this->assertSame( 0, ChatIdentityLinks::resolve_user_id( self::PLATFORM, 'actor-b' ) );
		$this->assertSame( array(), $this->stored_actors( $this->user_id ) );
		$this->assertSame( $this->user_id, ChatIdentityLinks::resolve_user_id( 'other-platform', 'actor-c' ) );

		$this->assertFalse( ChatIdentityLinks::unlink( $this->user_id, self::PLATFORM ) );
	}

	public function test_link_action_only_fires_for_persisted_identity_changes(): void {
		$linked = array();
		$on_link = static function ( ...$args ) use ( &$linked ) { $linked[] = $args; };
		add_action( 'datamachine_chat_identity_linked', $on_link, 10, 4 );
		try {
			ChatIdentityLinks::link( $this->user_id, ' Test-Chat ', ' actor-a ' );
			ChatIdentityLinks::link( $this->user_id, 'test-chat', 'actor-a' );
			$this->assertWPError( ChatIdentityLinks::link( $this->other_id, 'test-chat', 'actor-a' ) );
			$this->assertWPError( ChatIdentityLinks::link( 0, 'test-chat', 'actor-b' ) );
			$this->assertSame( array( array( $this->user_id, 'test-chat', 'actor-a', array() ) ), $linked );
			$this->assertTrue( ChatIdentityLinks::unlink( $this->user_id, 'test-chat', 'actor-a' ) );
			$this->assertFalse( ChatIdentityLinks::unlink( $this->user_id, 'test-chat', 'actor-a' ) );
			ChatIdentityLinks::link( $this->user_id, 'test-chat', 'actor-b' );
			ChatIdentityLinks::link( $this->user_id, 'test-chat', 'actor-c' );
			$this->assertTrue( ChatIdentityLinks::unlink( $this->user_id, 'test-chat' ) );
		} finally {
			remove_action( 'datamachine_chat_identity_linked', $on_link );
		}
	}

	public function test_failed_metadata_writes_do_not_fire_actions(): void {
		ChatIdentityLinks::link( $this->user_id, 'test-chat', 'existing' );
		$linked_before = did_action( 'datamachine_chat_identity_linked' );
		$fail = static fn() => false;
		add_filter( 'add_user_metadata', $fail );
		add_filter( 'delete_user_metadata', $fail );
		try {
			$this->assertWPError( ChatIdentityLinks::link( $this->user_id, 'test-chat', 'new' ) );
			$this->assertFalse( ChatIdentityLinks::unlink( $this->user_id, 'test-chat', 'existing' ) );
			$this->assertFalse( ChatIdentityLinks::unlink( $this->user_id, 'test-chat' ) );
			$this->assertSame( $linked_before, did_action( 'datamachine_chat_identity_linked' ) );
		} finally {
			remove_filter( 'add_user_metadata', $fail );
			remove_filter( 'delete_user_metadata', $fail );
		}
	}

	public function test_list_returns_one_row_per_actor(): void {
		ChatIdentityLinks::link( $this->user_id, self::PLATFORM, 'actor-a' );
		ChatIdentityLinks::link( $this->user_id, self::PLATFORM, 'actor-b' );

		$expected = array(
			array(
				'user_id'  => $this->user_id,
				'platform' => self::PLATFORM,
				'actor_id' => 'actor-a',
			),
			array(
				'user_id'  => $this->user_id,
				'platform' => self::PLATFORM,
				'actor_id' => 'actor-b',
			),
		);

		$this->assertEqualsCanonicalizing( $expected, ChatIdentityLinks::list_links( $this->user_id ) );
		$this->assertEqualsCanonicalizing( $expected, ChatIdentityLinks::list_links( $this->user_id, self::PLATFORM ) );
	}
}

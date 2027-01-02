<?php
/**
 * Tests for datamachine/run-chat-agent-ability.
 *
 * @package DataMachine\Tests\Unit\Abilities
 */

namespace DataMachine\Tests\Unit\Abilities;

use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Agents\ChatIdentityLinks;
use DataMachine\Core\Agents\ChatPersonResolver;
use DataMachine\Core\Database\Agents\AgentAccess;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Engine\AI\MemoryFileRegistry;
use WP_UnitTestCase;

class RunChatAgentAbilityTest extends WP_UnitTestCase {

	private const PLATFORM = 'test-platform';
	private const SLUG     = 'chat-run-agent';
	private const PROBE    = 'datamachine-test/probe';

	private int $owner_id;
	private int $agent_id;
	private int $other_agent_id;

	/** @var array<int, array{agent: ?int, input: mixed}> */
	private array $probe_calls = array();

	/** @var callable */
	private $probe_result;

	private bool $probe_permission = true;

	public function set_up(): void {
		parent::set_up();

		if ( ! MemoryFileRegistry::is_registered( 'MEMORY.md' ) ) {
			datamachine_register_default_memory_files();
		}

		$this->owner_id       = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->agent_id       = ( new Agents() )->create_if_missing( self::SLUG, 'Chat Run Agent', $this->owner_id );
		$this->other_agent_id = ( new Agents() )->create_if_missing( 'chat-run-other', 'Other Agent', $this->owner_id );

		foreach ( array( 'operator', 'admin', 'viewer' ) as $role ) {
			$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
			( new AgentAccess() )->grant_access( new \WP_Agent_Access_Grant( (string) $this->agent_id, $user_id, $role ) );
			ChatIdentityLinks::link( $user_id, self::PLATFORM, $role );
		}
		ChatIdentityLinks::link( self::factory()->user->create( array( 'role' => 'subscriber' ) ), self::PLATFORM, 'stranger' );

		$this->probe_result = static fn() => array( 'ok' => true );
		$this->register_probe(
			array(
				'type'       => 'object',
				'required'   => array( 'value' ),
				'properties' => array( 'value' => array( 'type' => 'string' ) ),
			)
		);

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		global $wpdb;

		wp_unregister_ability( self::PROBE );
		PermissionHelper::clear_agent_context();
		remove_all_filters( 'datamachine_can_access_agent' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( "DELETE FROM {$wpdb->base_prefix}datamachine_agents" );

		parent::tear_down();
	}

	private function register_probe( array $input_schema ): void {
		global $wp_current_filter;

		if ( wp_has_ability( self::PROBE ) ) {
			wp_unregister_ability( self::PROBE );
		}

		$wp_current_filter[] = 'wp_abilities_api_init';
		wp_register_ability(
			self::PROBE,
			array(
				'label'               => 'Probe',
				'description'         => 'Records the context it runs in.',
				'category'            => 'datamachine-agent',
				'input_schema'        => $input_schema,
				'execute_callback'    => function ( $input = null ) {
					$this->probe_calls[] = array(
						'agent' => PermissionHelper::get_acting_agent_id(),
						'input' => $input,
					);
					return ( $this->probe_result )();
				},
				'permission_callback' => fn() => $this->probe_permission,
			)
		);
		array_pop( $wp_current_filter );
		$this->assertTrue( wp_has_ability( self::PROBE ) );
	}

	private function run_ability( string $actor_id, string $ability = self::PROBE, mixed $input = array( 'value' => 'x' ), string $slug = self::SLUG ): mixed {
		return wp_get_ability( 'datamachine/run-chat-agent-ability' )->execute(
			array(
				'agent_slug' => $slug,
				'platform'   => self::PLATFORM,
				'actor_id'   => $actor_id,
				'ability'    => $ability,
				'input'      => $input,
			)
		);
	}

	private function assert_error( string $code, mixed $result ): void {
		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
	}

	public function test_operator_and_admin_run_the_ability_in_the_agent_context(): void {
		foreach ( array( 'operator', 'admin' ) as $actor_id ) {
			$this->assertSame( array( 'ok' => true ), $this->run_ability( $actor_id ) );
		}

		$call = array(
			'agent' => $this->agent_id,
			'input' => array( 'value' => 'x' ),
		);
		$this->assertSame( array( $call, $call ), $this->probe_calls );
		$this->assertNull( PermissionHelper::get_acting_agent_id() );
	}

	public function test_actors_without_operator_access_are_refused(): void {
		$this->assert_error( 'operator_access_required', $this->run_ability( 'viewer' ) );
		$this->assert_error( 'access_denied', $this->run_ability( 'stranger' ) );
		$this->assert_error( 'actor_not_linked', $this->run_ability( 'nobody' ) );
		$this->assert_error( 'no_actor', $this->run_ability( ' ' ) );
		$this->assert_error( 'agent_not_found', $this->run_ability( 'operator', self::PROBE, array( 'value' => 'x' ), 'no-such-agent' ) );
		$this->assert_error( 'access_denied', $this->run_ability( 'operator', self::PROBE, array( 'value' => 'x' ), 'chat-run-other' ) );

		$this->assertSame( array(), $this->probe_calls );
	}

	/** @dataProvider failed_lookup_reads */
	public function test_failed_lookup_reads_return_service_unavailable( string $ability, string $read, string $actor = 'operator' ): void {
		global $wpdb;

		$prefixes = array(
			'identity' => "SELECT DISTINCT user_id FROM {$wpdb->usermeta} WHERE meta_key =",
			'agent'    => "SELECT * FROM `{$wpdb->base_prefix}datamachine_agents` WHERE agent_slug =",
			'agent_id' => "SELECT * FROM `{$wpdb->base_prefix}datamachine_agents` WHERE agent_id =",
			'grant'    => "SELECT * FROM `{$wpdb->base_prefix}datamachine_agent_access` WHERE agent_id =",
		);
		$matched  = false;
		$fail     = static function ( string $sql ) use ( $prefixes, $read, &$matched ): string {
			if ( str_starts_with( $sql, $prefixes[ $read ] ) ) {
				$matched = true;
				return 'SELECT * FROM datamachine_test_missing_lookup_table';
			}
			return $sql;
		};

		$input = array(
			'agent_slug' => 'agent_id' === $read ? (string) $this->agent_id : self::SLUG,
			'platform'   => self::PLATFORM,
			'actor_id'   => $actor,
		);
		if ( 'run-chat-agent-ability' === $ability ) {
			$input['ability'] = self::PROBE;
			$input['input']   = array( 'value' => 'x' );
		} elseif ( 'link-chat-identity' === $ability ) {
			$input = array(
				'platform' => self::PLATFORM,
				'actor_id' => $actor,
				'user_id'  => $this->owner_id,
			);
		}

		$previous = $wpdb->suppress_errors( true );
		add_filter( 'query', $fail );
		try {
			$result = wp_get_ability( "datamachine/{$ability}" )->execute( $input );
		} finally {
			remove_filter( 'query', $fail );
			$wpdb->suppress_errors( $previous );
		}

		$this->assertTrue( $matched, 'The intended lookup query ran.' );
		$this->assert_error( 'link-chat-identity' === $ability ? 'chat_identity_lookup_failed' : 'chat_person_lookup_failed', $result );
		$this->assertSame( 503, $result->get_error_data()['status'] );
		$this->assertSame( array(), $this->probe_calls );
		$this->assertSame( array(), get_user_meta( $this->owner_id, ChatIdentityLinks::meta_key( self::PLATFORM ), false ) );
	}

	public static function failed_lookup_reads(): array {
		return array(
			'resolve identity'      => array( 'resolve-chat-person', 'identity' ),
			'resolve agent'         => array( 'resolve-chat-person', 'agent' ),
			'resolve grant'         => array( 'resolve-chat-person', 'grant' ),
			'run identity'          => array( 'run-chat-agent-ability', 'identity' ),
			'run agent'             => array( 'run-chat-agent-ability', 'agent' ),
			'run grant'             => array( 'run-chat-agent-ability', 'grant' ),
			'agent without speaker' => array( 'resolve-chat-person', 'agent', '' ),
			'numeric agent ID'      => array( 'resolve-chat-person', 'agent_id' ),
			'link holder'           => array( 'link-chat-identity', 'identity' ),
		);
	}

	public function test_access_filter_can_withhold_but_not_grant_operator_access(): void {
		add_filter( 'datamachine_can_access_agent', '__return_true' );
		$this->assert_error( 'operator_access_required', $this->run_ability( 'viewer' ) );
		$this->assert_error( 'operator_access_required', $this->run_ability( 'stranger' ) );
		remove_all_filters( 'datamachine_can_access_agent' );

		add_filter( 'datamachine_can_access_agent', static fn( $allowed, $agent_id, $user_id, $role ) => $allowed && 'viewer' === $role, 10, 4 );
		$this->assert_error( 'operator_access_required', $this->run_ability( 'operator' ) );

		$this->assertSame( array(), $this->probe_calls );
	}

	public function test_identity_abilities_and_itself_are_refused(): void {
		foreach ( array( 'run-chat-agent-ability', 'resolve-chat-person', 'link-chat-identity', 'unlink-chat-identity', 'list-chat-identities' ) as $name ) {
			$this->assert_error( 'ability_not_runnable_from_chat', $this->run_ability( 'admin', "datamachine/{$name}", array() ) );
		}
		$this->assert_error( 'ability_not_found', $this->run_ability( 'admin', 'datamachine/no-such-ability' ) );
	}

	public function test_caller_must_be_an_administrator(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			$this->markTestSkipped( 'WP-CLI is the host operator.' );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assert_error( 'ability_invalid_permissions', $this->run_ability( 'operator' ) );
		$this->assertSame( array(), $this->probe_calls );
	}

	public function test_the_abilitys_own_validation_permission_and_error_apply(): void {
		$this->assert_error( 'ability_invalid_input', $this->run_ability( 'operator', self::PROBE, array() ) );

		$this->probe_permission = false;
		$this->assert_error( 'ability_invalid_permissions', $this->run_ability( 'operator' ) );
		$this->assertSame( array(), $this->probe_calls );

		$this->probe_permission = true;
		$error                  = new \WP_Error( 'probe_failed', 'Probe failed.', array( 'status' => 418 ) );
		$this->probe_result     = static fn() => $error;
		$this->assertSame( $error, $this->run_ability( 'operator' ) );
	}

	public function test_empty_input_reaches_an_ability_without_input_schema(): void {
		$this->register_probe( array() );

		$this->assertSame( array( 'ok' => true ), $this->run_ability( 'operator', self::PROBE, array() ) );
		$this->assertSame( array( 'ok' => true ), $this->run_ability( 'operator', self::PROBE, null ) );
	}

	public function test_previous_context_is_restored_after_an_exception(): void {
		PermissionHelper::set_agent_context( $this->other_agent_id, $this->owner_id );
		$principal          = PermissionHelper::get_execution_principal();
		$this->probe_result = static function (): void {
			throw new \RuntimeException( 'Probe threw.' );
		};

		// Newer Abilities API versions may turn the exception into a WP_Error.
		try {
			$this->assertWPError( $this->run_ability( 'operator' ) );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'Probe threw.', $e->getMessage() );
		}

		$this->assertSame( $this->agent_id, $this->probe_calls[0]['agent'] );
		$this->assertSame( $this->other_agent_id, PermissionHelper::get_acting_agent_id() );
		$this->assertSame( $principal, PermissionHelper::get_execution_principal() );
	}

	public function test_self_memory_note_lands_in_the_memory_the_bridge_reads(): void {
		$note = array(
			'section' => 'Notes',
			'content' => 'bridge-note-sentinel',
		);
		$this->assert_error( 'missing_agent_context', wp_get_ability( 'datamachine/write-self-memory' )->execute( $note ) );

		$result = $this->run_ability( 'operator', 'datamachine/write-self-memory', $note );
		$this->assertIsArray( $result );
		$this->assertTrue( $result['success'] );
		$this->assertSame( $this->agent_id, $result['agent_id'] );

		$this->assertStringContainsString( 'bridge-note-sentinel', $this->bridge_memory( self::SLUG ) );
	}

	public function test_self_memory_write_to_another_agent_is_refused(): void {
		$result = $this->run_ability(
			'operator',
			'datamachine/write-self-memory',
			array(
				'agent_id' => $this->other_agent_id,
				'section'  => 'Notes',
				'content'  => 'cross-agent-sentinel',
			)
		);

		$this->assert_error( 'cross_agent_denied', $result );
		$this->assertStringNotContainsString( 'cross-agent-sentinel', $this->bridge_memory( 'chat-run-other' ) );
	}

	/** MEMORY.md as resolve-chat-person returns it to the bridge. */
	private function bridge_memory( string $slug ): string {
		$person = wp_get_ability( 'datamachine/resolve-chat-person' )->execute(
			array(
				'agent_slug' => $slug,
				'platform'   => self::PLATFORM,
				'event'      => 'session_start',
			)
		);
		$this->assertSame( ChatPersonResolver::REASON_NO_ACTOR, $person['reason'] );

		return (string) ( array_column( $person['sections'], 'content', 'name' )['MEMORY.md'] ?? '' );
	}
}

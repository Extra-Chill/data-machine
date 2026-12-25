<?php
/**
 * SQLite post identity reservation coverage.
 *
 * Runs only on a SQLite-backed WordPress (the default local suite,
 * phpunit.sqlite.xml.dist). MySQL/InnoDB coverage lives in
 * PostIdentityReservationsTest.
 *
 * @package DataMachine\Tests\Unit\Core\Database\PostIdentityReservations
 */

namespace DataMachine\Tests\Unit\Core\Database\PostIdentityReservations;

use DataMachine\Abilities\Content\UpsertPostAbility;
use DataMachine\Core\Database\BaseRepository;
use DataMachine\Core\Database\PostIdentityReservations\PostIdentityReservations;
use WP_UnitTestCase;

class PostIdentityReservationsSqliteTest extends WP_UnitTestCase {

	private PostIdentityReservations $repository;

	public function set_up(): void {
		parent::set_up();
		if ( ! BaseRepository::is_sqlite() ) {
			$this->markTestSkipped( 'SQLite-specific storage contract.' );
		}
		datamachine_test_prepare_site();
		PostIdentityReservations::create_table();
		$this->repository = new PostIdentityReservations();
	}

	public function test_schema_validates_on_sqlite(): void {
		$this->assertTrue( $this->repository->validate_schema() );
	}

	public function test_first_allocation_and_retry_converge_on_one_shell(): void {
		$identity = array( 'key' => '_source', 'value' => 'sqlite-one' );
		$first    = $this->repository->reserve_and_resolve( 'post', $identity, 0, 0, $this->shell() );
		$retry    = $this->repository->reserve_and_resolve( 'post', $identity, 0, 0, $this->shell() );

		$this->assertFalse( is_wp_error( $first ), is_wp_error( $first ) ? $first->get_error_message() : '' );
		$this->assertTrue( $first['allocated'] );
		$this->assertSame( $first['post_id'], $retry['post_id'] );
		$this->assertFalse( $retry['allocated'] );
		$this->assertSame( 'draft', get_post_status( $first['post_id'] ) );
		$this->assertSame( 'linked', $this->repository->get_reservation( $first['identity']['identity_hash'] )['state'] );
	}

	public function test_failed_link_rolls_back_the_shell_post(): void {
		global $wpdb;

		$repository = new class() extends PostIdentityReservations {
			protected function link_locked_reservation( string $identity_hash, int $post_id ): bool {
				unset( $identity_hash, $post_id );
				return false;
			}
		};
		$before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" );
		$result = $repository->reserve_and_resolve( 'post', array( 'key' => '_source', 'value' => 'sqlite-rollback' ), 0, 0, $this->shell() );

		$this->assertWPError( $result );
		$this->assertSame( 'identity_allocation_failed', $result->get_error_code() );
		$this->assertSame( $before, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ), 'The shell insert must roll back with the failed link.' );
		$identity = PostIdentityReservations::normalize_identity( 'post', array( 'key' => '_source', 'value' => 'sqlite-rollback' ) );
		$row      = $repository->get_reservation( $identity['identity_hash'] );
		$this->assertSame( 'reserved', $row['state'] );
		$this->assertNull( $row['post_id'] );
	}

	public function test_lease_fences_the_identity_and_releases(): void {
		$identity = PostIdentityReservations::normalize_identity( 'post', array( 'key' => '_source', 'value' => 'sqlite-lease' ) );
		$hash     = $identity['identity_hash'];
		$option   = $this->repository->sqlite_lease_option_name( $hash );

		$this->assertTrue( $this->repository->acquire_lock( $hash ) );
		$this->assertIsArray( $this->read_lease( $option ) );
		$this->assertTrue( $this->repository->release_lock( $hash ) );
		$this->assertNull( $this->read_lease( $option ) );
	}

	public function test_live_lease_from_another_process_returns_retryable_error(): void {
		$identity = PostIdentityReservations::normalize_identity( 'post', array( 'key' => '_source', 'value' => 'sqlite-held' ) );
		$hash     = $identity['identity_hash'];
		$option   = $this->repository->sqlite_lease_option_name( $hash );
		$this->write_lease(
			$option,
			array(
				'token'      => 'other-process',
				'started_at' => time(),
				'expires_at' => time() + 60,
			)
		);

		$result = $this->repository->acquire_lock( $hash );

		$this->assertWPError( $result );
		$this->assertSame( 'identity_lock_unavailable', $result->get_error_code() );
		$this->assertTrue( $result->get_error_data()['retryable'] );
		$this->assertSame( 'other-process', $this->read_lease( $option )['token'] );
	}

	public function test_expired_lease_is_taken_over_and_lost_lease_release_fails(): void {
		$identity = PostIdentityReservations::normalize_identity( 'post', array( 'key' => '_source', 'value' => 'sqlite-expired' ) );
		$hash     = $identity['identity_hash'];
		$option   = $this->repository->sqlite_lease_option_name( $hash );
		$this->write_lease(
			$option,
			array(
				'token'      => 'dead-process',
				'started_at' => time() - 400,
				'expires_at' => time() - 100,
			)
		);

		$this->assertTrue( $this->repository->acquire_lock( $hash ) );
		$this->assertNotSame( 'dead-process', $this->read_lease( $option )['token'] );

		$other = array(
			'token'      => 'new-owner',
			'started_at' => time(),
			'expires_at' => time() + 60,
		);
		$this->write_lease( $option, $other );
		$this->assertFalse( $this->repository->release_lock( $hash ) );
		$this->assertSame( $other, $this->read_lease( $option ) );
	}

	public function test_identity_backed_upsert_creates_then_updates_one_post(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$input = array(
			'post_type'     => 'post',
			'title'         => 'SQLite identity post',
			'content'       => '<!-- wp:paragraph --><p>First</p><!-- /wp:paragraph -->',
			'post_status'   => 'publish',
			'identity_meta' => array(
				'key'   => '_dm_sqlite_source',
				'value' => 'sqlite-upsert',
			),
		);

		$created          = UpsertPostAbility::execute( $input );
		$input['title']   = 'SQLite identity post, updated';
		$updated          = UpsertPostAbility::execute( $input );

		$this->assertIsArray( $created, is_wp_error( $created ) ? $created->get_error_message() : '' );
		$this->assertSame( 'created', $created['action'] );
		$this->assertIsArray( $updated, is_wp_error( $updated ) ? $updated->get_error_message() : '' );
		$this->assertSame( 'updated', $updated['action'] );
		$this->assertSame( $created['post_id'], $updated['post_id'] );
		$this->assertSame( 'SQLite identity post, updated', get_the_title( $created['post_id'] ) );

		$identity = PostIdentityReservations::normalize_identity( 'post', $input['identity_meta'] );
		$this->assertSame( 'complete', $this->repository->get_reservation( $identity['identity_hash'] )['state'] );
		$this->assertNull( $this->read_lease( $this->repository->sqlite_lease_option_name( $identity['identity_hash'] ) ) );
	}

	private function read_lease( string $option ): ?array {
		global $wpdb;
		$value = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $option ) );
		return null === $value ? null : maybe_unserialize( $value );
	}

	private function write_lease( string $option, array $payload ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s', $wpdb->options, $option ) );
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, $option, maybe_serialize( $payload ), 'off' ) );
		wp_cache_delete( $option, 'options' );
	}

	private function shell(): array {
		return array(
			'post_author'    => 0,
			'comment_status' => 'closed',
			'ping_status'    => 'closed',
			'post_date'      => current_time( 'mysql' ),
			'post_date_gmt'  => current_time( 'mysql', true ),
			'guid'           => 'urn:uuid:' . wp_generate_uuid4(),
		);
	}
}

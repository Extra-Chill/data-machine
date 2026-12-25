<?php
/**
 * Upgrading from an agents table that predates the identity scope schema.
 *
 * @package DataMachine\Tests\Unit\Core\Database\Agents
 */

namespace DataMachine\Tests\Unit\Core\Database\Agents;

use AgentsAPI\Core\Identity\WP_Agent_Identity_Scope;
use DataMachine\Core\Bootstrap\ActivationServiceProvider;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Core\Database\BaseRepository;
use DataMachine\Core\Identity\AgentIdentityStoreAdapter;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange

class AgentIdentityScopeUpgradeTest extends WP_UnitTestCase {

	private const SLUG = 'legacy-upgrade-agent';

	private string $table;

	private int $owner;

	public function set_up(): void {
		parent::set_up();
		datamachine_test_prepare_site();
		global $wpdb;
		$this->table = $wpdb->base_prefix . Agents::TABLE_NAME;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->base_prefix . 'datamachine_agent_access' ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $this->table ) );
		$this->owner = self::factory()->user->create( array( 'role' => 'administrator' ) );
	}

	public function tear_down(): void {
		global $wpdb;
		\WP_Agents_Registry::get_instance()->unregister( self::SLUG );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $wpdb->base_prefix . 'datamachine_agent_access' ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $this->table ) );
		// Leave the canonical shape for later tests even if an assertion failed midway.
		ActivationServiceProvider::ensure_all_tables();
		parent::tear_down();
	}

	public function test_version_bump_convergence_reuses_the_legacy_row_and_materializes(): void {
		global $wpdb;
		$this->make_table_legacy();
		$wpdb->insert(
			$this->table,
			array(
				'agent_slug'   => self::SLUG,
				'agent_name'   => 'Legacy Upgrade Agent',
				'owner_id'     => $this->owner,
				'agent_config' => '{}',
			),
			array( '%s', '%s', '%d', '%s' )
		);
		$legacy_id = (int) $wpdb->insert_id;
		$this->assertGreaterThan( 0, $legacy_id );

		$this->assertTrue( ActivationServiceProvider::ensure_all_tables(), 'convergence succeeds on a legacy agents table' );

		$row = ( new Agents() )->get_agent( $legacy_id );
		$this->assertSame( 'default', $row['instance_key'] );
		$this->assertSame( hash( 'sha256', 'default' ), $row['instance_key_hash'] );
		$this->assertNotEmpty( $row['provisioned_at'] );
		$this->assertSame( array( 'agent_slug', 'owner_id', 'instance_key_hash' ), $this->unique_indexes()['agent_identity_scope_hash'] ?? null );
		$this->assertNotContains( array( 'agent_slug' ), $this->unique_indexes(), 'the slug-only unique key is gone' );

		\WP_Agents_Registry::get_instance()->register( self::SLUG, array( 'label' => 'Legacy Upgrade Agent' ) );
		$identity = ( new AgentIdentityStoreAdapter( new Agents() ) )->materialize( new WP_Agent_Identity_Scope( self::SLUG, $this->owner ) );

		$this->assertSame( $legacy_id, $identity->id, 'materialization reuses the legacy row' );
		$this->assertSame( 1, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE agent_slug = %s', $this->table, self::SLUG ) ) );
	}

	public function test_convergence_does_not_alter_a_current_agents_table(): void {
		$this->assertTrue( ActivationServiceProvider::ensure_all_tables() );

		$changes = array();
		$filter  = static function ( string $query ) use ( &$changes ): string {
			if ( 1 === preg_match( '/^(?:ALTER TABLE|CREATE UNIQUE INDEX|DROP INDEX|UPDATE)\b.*datamachine_agents\b/is', ltrim( $query ) ) ) {
				$changes[] = $query;
			}
			return $query;
		};
		add_filter( 'query', $filter );
		try {
			$this->assertTrue( ActivationServiceProvider::ensure_all_tables() );
		} finally {
			remove_filter( 'query', $filter );
		}

		$this->assertSame( array(), $changes );
	}

	/**
	 * Rebuild the shape a pre-identity-scope release left: no scope columns,
	 * and a unique key on agent_slug alone.
	 */
	private function make_table_legacy(): void {
		global $wpdb;
		BaseRepository::drop_index( $this->table, 'agent_identity_scope_hash', $wpdb );
		BaseRepository::drop_index( $this->table, 'site_scope', $wpdb );
		foreach ( array( 'instance_key', 'instance_key_hash', 'provisioning_token', 'provisioning_started_at', 'provisioned_at', 'site_scope' ) as $column ) {
			$this->assertNotFalse( $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN %i', $this->table, $column ) ), $wpdb->last_error );
		}
		$this->assertNotFalse( $wpdb->query( $wpdb->prepare( 'CREATE UNIQUE INDEX %i ON %i (agent_slug)', 'agent_slug', $this->table ) ), $wpdb->last_error );
	}

	/** @return array<string,string[]> */
	private function unique_indexes(): array {
		global $wpdb;
		$indexes = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $this->table ), ARRAY_A ) as $row ) {
			if ( 'PRIMARY' === $row['Key_name'] || 0 !== (int) $row['Non_unique'] ) {
				continue;
			}
			$indexes[ $row['Key_name'] ][ (int) $row['Seq_in_index'] ] = $row['Column_name'];
		}
		foreach ( $indexes as $name => $columns ) {
			ksort( $columns );
			$indexes[ $name ] = array_values( $columns );
		}
		return $indexes;
	}
}

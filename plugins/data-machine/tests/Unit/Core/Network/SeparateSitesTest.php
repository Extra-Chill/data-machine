<?php
/**
 * On a network, whoever administers one site reaches only what is theirs, unless the sites belong together.
 *
 * @package DataMachine\Tests\Unit\Core\Network
 */

namespace DataMachine\Tests\Unit\Core\Network;

use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Core\OAuth\AuthStorage;
use WP_UnitTestCase;

class SeparateSitesTest extends WP_UnitTestCase {

	private int $bakery;
	private int $baker;

	/** @var array<string,int> Agent IDs. */
	private array $agents = array();

	public function set_up(): void {
		// Skip before WordPress opens a transaction and adds its temporary-table query filter.
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite test suite is not active.' );
		}
		parent::set_up();
		// Making a site ends the test's transaction, so it comes before everything the test makes. Some
		// runners start without any sites, where the first one made is the main site.
		do {
			$this->bakery = self::factory()->blog->create();
		} while ( is_main_site( $this->bakery ) );
		$chief                   = self::factory()->user->create();
		$GLOBALS['super_admins'] = array( get_userdata( $chief )->user_login );
		$this->baker             = self::factory()->user->create();
		add_user_to_blog( $this->bakery, $this->baker, 'administrator' );
		$agents = new Agents();
		$GLOBALS['wpdb']->query( "DELETE FROM {$GLOBALS['wpdb']->base_prefix}datamachine_agents" );
		foreach ( array(
			'everywhere' => array( $chief, null ),
			'elsewhere'  => array( self::factory()->user->create(), 1 ),
			'provided'   => array( $chief, $this->bakery ),
			'own'        => array( $this->baker, $this->bakery ),
			'colleague'  => array( self::factory()->user->create(), $this->bakery ),
		) as $slug => list( $owner, $site ) ) {
			$this->agents[ $slug ] = $agents->create_if_missing( $slug, $slug, $owner, array(), $site );
		}
		// Tests count as a trusted runtime when they run in WP-CLI, which nobody signs in to.
		add_filter( 'datamachine_trusted_runtime_context', '__return_false' );
		switch_to_blog( $this->bakery );
		wp_set_current_user( $this->baker );
		datamachine_register_capabilities();
	}

	public function tear_down(): void {
		if ( ! is_multisite() ) {
			return;
		}
		unset( $GLOBALS['super_admins'] );
		if ( ms_is_switched() ) {
			restore_current_blog();
		}
		parent::tear_down();
	}

	/** @return string[] Agents the baker reaches in a role. */
	private function reached( string $role ): array {
		return array_keys( array_filter( $this->agents, static fn( int $id ): bool => PermissionHelper::can_access_agent( $id, $role ) ) );
	}

	public function test_an_administrator_of_one_site_reaches_only_its_agents(): void {
		$this->assertSame( array( 'own', 'colleague' ), $this->reached( 'admin' ) );
		$this->assertSame( array( 'own', 'colleague' ), $this->reached( 'operator' ) );
		$this->assertSame( array( 'provided', 'own', 'colleague' ), $this->reached( 'viewer' ), 'One a network administrator provides can be used, not changed.' );
		$this->assertFalse( PermissionHelper::can_administer_agents() );
		foreach ( array( 'provided' => false, 'own' => true ) as $slug => $allowed ) {
			$this->assertSame( $allowed, PermissionHelper::can_access_workflow_input( array( 'agent_id' => $this->agents[ $slug ] ) ), $slug );
		}

		$made = wp_get_ability( 'datamachine/create-agent' )->execute( array( 'agent_slug' => 'borrowed', 'agent_name' => 'Borrowed', 'owner_id' => 1 ) );
		$this->assertSame( array( $this->baker, $this->bakery ), array( $made['owner_id'], $made['site_scope'] ) );
		$listed = wp_get_ability( 'datamachine/list-agents' )->execute( array( 'scope' => 'all', 'site_id' => 1 ) )['agents'];
		$this->assertEmpty( array_intersect( array( 'everywhere', 'elsewhere' ), array_column( $listed, 'agent_slug' ) ) );
		$this->assertNotContains( 'elsewhere', array_column( ( new Agents() )->get_all_for_registry(), 'agent_slug' ) );
	}

	public function test_sites_have_their_own_accounts(): void {
		update_site_option( AuthStorage::OPTION, array( 'reddit' => array( 'account' => 'main' ) ) );
		$this->assertSame( array(), AuthStorage::read() );
		AuthStorage::write( array( 'reddit' => array( 'account' => 'bakery' ) ) );
		$this->assertSame( 'bakery', AuthStorage::read()['reddit']['account'] );
		$this->assertSame( 'main', get_site_option( AuthStorage::OPTION )['reddit']['account'] );
	}

	public function test_sites_that_belong_together_share_everything(): void {
		add_filter( 'datamachine_sites_work_together', '__return_true' );
		$this->assertSame( array_keys( $this->agents ), $this->reached( 'admin' ) );
		update_site_option( AuthStorage::OPTION, array( 'reddit' => array( 'account' => 'main' ) ) );
		$this->assertSame( 'main', AuthStorage::read()['reddit']['account'] );
	}
}

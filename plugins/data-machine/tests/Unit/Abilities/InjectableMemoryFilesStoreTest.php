<?php
/**
 * The injectable-files listing follows the active memory store: a file a
 * plugin's store supplies, with no copy on disk, reaches the runtime context.
 *
 * @package DataMachine\Tests\Unit\Abilities
 */

namespace DataMachine\Tests\Unit\Abilities;

use DataMachine\Abilities\AgentAbilities;
use DataMachine\Abilities\InjectableMemoryFilesAbility;
use DataMachine\Core\Database\Agents\Agents;
use DataMachine\Core\FilesRepository\DiskAgentMemoryStore;
use AgentsAPI\Core\FilesRepository\WP_Agent_Memory_Metadata;
use AgentsAPI\Core\FilesRepository\WP_Agent_Memory_Read_Result;
use AgentsAPI\Core\FilesRepository\WP_Agent_Memory_Scope;
use WP_UnitTestCase;

class InjectableMemoryFilesStoreTest extends WP_UnitTestCase {

	public function test_a_file_the_store_supplies_is_listed_with_its_content(): void {
		$owner_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $owner_id );
		$agent_id = ( new Agents() )->create_if_missing( 'host-profile', 'host-profile', $owner_id );
		// Serves the user layer's USER.md from the host and everything else from disk.
		$host     = new class() extends DiskAgentMemoryStore {
			const CONTENT = "# USER\n\nSupplied by the host.";

			private static function is_host_file( WP_Agent_Memory_Scope $scope ): bool {
				return 'user' === $scope->layer && 'USER.md' === $scope->filename;
			}

			public function read( WP_Agent_Memory_Scope $scope, array $metadata_fields = WP_Agent_Memory_Metadata::FIELDS ): WP_Agent_Memory_Read_Result {
				if ( self::is_host_file( $scope ) ) {
					return new WP_Agent_Memory_Read_Result( true, self::CONTENT, sha1( self::CONTENT ), strlen( self::CONTENT ), null );
				}
				return parent::read( $scope, $metadata_fields );
			}

			public function exists( WP_Agent_Memory_Scope $scope ): bool {
				return self::is_host_file( $scope ) || parent::exists( $scope );
			}
		};
		$store    = static fn() => $host;
		$list     = static fn(): array => array_column(
			InjectableMemoryFilesAbility::listInjectableFiles(
				array(
					'agent_id'        => $agent_id,
					'user_id'         => $owner_id,
					'include_content' => true,
				)
			)['files'],
			'content',
			'filename'
		);

		$this->assertArrayNotHasKey( 'USER.md', $list(), 'The disk store has no USER.md for this user.' );

		add_filter( 'wp_agent_memory_store', $store );
		try {
			$files = $list();
		} finally {
			remove_filter( 'wp_agent_memory_store', $store );
		}
		$this->assertSame( $host::CONTENT, $files['USER.md'] ?? null );
	}

	public function test_the_result_carries_the_agent_the_files_belong_to(): void {
		$owner_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $owner_id );
		$agents   = new Agents();
		$active   = $agents->create_if_missing( 'active-agent', 'Active Agent', $owner_id );
		$explicit = $agents->create_if_missing( 'explicit-agent', 'Explicit Agent', $owner_id );
		$model    = array(
			'provider' => 'example',
			'model'    => 'example-model',
		);
		$icon     = 'https://example.com/avatar.png';
		$agents->update_agent( $explicit, array( 'agent_config' => array( 'mode_models' => array( 'agent' => $model ), 'icon_url' => $icon ) ) );
		AgentAbilities::setActiveAgent( array( 'agent' => 'active-agent' ) );

		$cases = array(
			array( array(), array( $active, 'active-agent', 'Active Agent', '' ) ),
			array( array( 'agent_id' => $explicit ), array( $explicit, 'explicit-agent', 'Explicit Agent', $icon ) ),
			array( array( 'agent_slug' => 'explicit-agent' ), array( $explicit, 'explicit-agent', 'Explicit Agent', $icon ) ),
		);
		foreach ( $cases as list( $input, $expected ) ) {
			$result = InjectableMemoryFilesAbility::listInjectableFiles( $input );
			$this->assertSame( array_combine( array( 'agent_id', 'agent_slug', 'agent_name', 'icon_url' ), $expected ), array_diff_key( $result['agent'], array( 'model' => true ) ) );
		}
		$this->assertSame( $model, InjectableMemoryFilesAbility::listInjectableFiles( array( 'agent_id' => $explicit ) )['agent']['model'] );

		$errors = array(
			'agent_not_found' => array( 'agent_slug' => 'missing' ),
			'agent_mismatch'  => array( 'agent_slug' => 'explicit-agent', 'agent_id' => $active ),
		);
		foreach ( $errors as $code => $input ) {
			$this->assertSame( $code, InjectableMemoryFilesAbility::listInjectableFiles( $input )->get_error_code() );
		}
	}
}

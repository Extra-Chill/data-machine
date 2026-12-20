<?php
/**
 * Coverage for the Agents API principal-to-slug filter.
 *
 * @package DataMachine\Tests\Unit\Core\Agents
 */

namespace DataMachine\Tests\Unit\Core\Agents;

use AgentsAPI\AI\WP_Agent_Execution_Principal;
use DataMachine\Core\Database\Agents\Agents;
use WP_UnitTestCase;

class PrincipalAgentSlugTest extends WP_UnitTestCase {

	public function test_filter_resolves_only_known_numeric_agent_ids(): void {
		$owner_id = self::factory()->user->create();
		$slug     = 'recording-bridge';
		$agent_id = ( new Agents() )->create_if_missing( $slug, 'Recording Bridge', $owner_id );
		$this->assertGreaterThan( 0, $agent_id );

		$unknown_id = (string) PHP_INT_MAX;
		$cases      = array(
			array( (string) $agent_id, $slug ),
			array( 'agent:' . $agent_id, $slug ),
			array( $slug, $slug ),
			array( $unknown_id, $unknown_id ),
		);

		foreach ( $cases as list( $effective_agent_id, $expected ) ) {
			$principal = WP_Agent_Execution_Principal::agent_token( $owner_id, $effective_agent_id, 1 );
			$this->assertSame( $expected, apply_filters( 'agents_api_principal_agent_slug', $principal->effective_agent_id, $principal ) );
		}
	}
}

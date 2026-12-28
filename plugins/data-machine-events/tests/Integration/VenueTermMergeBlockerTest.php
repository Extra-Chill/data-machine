<?php
/**
 * Verify venues are refused by the generic taxonomy merge.
 *
 * @package DataMachineEvents\Tests\Integration
 */

namespace DataMachineEvents\Tests\Integration;

use DataMachine\Core\WordPress\TermMerge;
use WP_UnitTestCase;

class VenueTermMergeBlockerTest extends WP_UnitTestCase {

	public function test_venue_merge_requires_events_workflow(): void {
		$source = wp_insert_term( 'Duplicate Hall', 'venue' );
		$target = wp_insert_term( 'Canonical Hall', 'venue' );
		$this->assertNotWPError( $source );
		$this->assertNotWPError( $target );
		foreach ( array( false, true ) as $apply ) {
			$result = TermMerge::run( 'venue', array( $source['term_id'] ), $target['term_id'], $apply );
			$this->assertNotWPError( $result );
			$this->assertSame( 'blocked', $result['sources'][0]['status'] );
			$messages = array_column( $result['sources'][0]['blockers'], 'message', 'code' );
			$this->assertArrayHasKey( 'venue_merge_required', $messages );
			$this->assertStringContainsString( 'wp data-machine-events check merge-duplicate-venues', $messages['venue_merge_required'] );
		}
		$this->assertInstanceOf( \WP_Term::class, get_term( $source['term_id'] ) );
	}
}

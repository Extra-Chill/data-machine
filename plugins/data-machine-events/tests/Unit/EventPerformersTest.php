<?php
/**
 * Tests for canonical and legacy event performer payloads.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachineEvents\Core\EventPerformers;
use PHPUnit\Framework\TestCase;

class EventPerformersTest extends TestCase {

	public function test_canonical_and_legacy_shapes_produce_the_same_names(): void {
		$expected = array( 'Top Billing', 'Support' );
		foreach ( array(
			array( 'performers' => $expected ),
			array( 'artist' => $expected ),
			array( 'lineup' => $expected ),
			array( 'artist' => 'Top Billing', 'lineup' => $expected ),
			array( 'headliner' => 'Top Billing', 'lineup' => array( 'Support' ) ),
		) as $payload ) {
			$this->assertSame( $expected, EventPerformers::fromPayload( $payload ) );
		}

		$this->assertSame( array( 'Top Billing' ), EventPerformers::fromPayload( array( 'artist' => 'Top Billing' ) ) );
		$this->assertSame( array( 'Top Billing' ), EventPerformers::fromPayload( array( 'headliner' => 'Top Billing' ) ) );
	}

	public function test_names_are_trimmed_deduplicated_and_not_split(): void {
		$this->assertSame(
			array( 'Band, Inc.', 'Support' ),
			EventPerformers::fromPayload(
				array(
					'performers' => array( ' Band, Inc. ', '', null, 42, 'band, inc.', 'Support' ),
					'artist'     => 'Legacy Name',
					'performer'  => 'Schema Name',
				)
			)
		);
	}

	public function test_empty_canonical_names_fall_back_to_legacy_but_not_schema_performer(): void {
		$this->assertSame( array( 'Legacy' ), EventPerformers::fromPayload( array( 'performers' => array( '' ), 'artist' => 'Legacy' ) ) );
		$this->assertSame( array(), EventPerformers::fromPayload( array( 'performer' => 'Schema Name' ) ) );
	}
}

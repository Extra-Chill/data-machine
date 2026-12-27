<?php
/**
 * Legacy event revision migration coverage.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Tasks\EventRevisionCleanup;
use WP_UnitTestCase;

require_once dirname( __DIR__ ) . '/Support/RevisionStorage.php';

class EventRevisionCleanupTest extends WP_UnitTestCase {

	use \DataMachineEvents\Tests\Support\RevisionStorage;

	public function test_cleanup_only_deletes_revisions_of_events_in_the_snapshot(): void {
		$this->useRevisionStorage();
		if ( ! post_type_exists( Event_Post_Type::POST_TYPE ) ) {
			Event_Post_Type::register();
		}
		$after = EventRevisionCleanup::snapshot();
		$this->assertIsInt( $after );

		$event = self::factory()->post->create( array( 'post_type' => Event_Post_Type::POST_TYPE ) );
		$post  = self::factory()->post->create();
		$first = _wp_put_post_revision( $event );
		$other = _wp_put_post_revision( $post );
		$last  = _wp_put_post_revision( $event );
		$this->assertIsInt( $first );
		$this->assertIsInt( $other );
		$this->assertIsInt( $last );
		add_metadata( 'post', $first, 'revision_fixture', 'legacy' );
		add_metadata( 'post', $other, 'revision_fixture', 'keep' );

		$through = EventRevisionCleanup::snapshot();
		$this->assertIsInt( $through );
		$new = _wp_put_post_revision( $event );
		$this->assertIsInt( $new );

		$preview = EventRevisionCleanup::run_batch( $after, $through, 1, true );
		$this->assertSame(
			array(
				'matched'  => 1,
				'deleted'  => 0,
				'next_id'  => $first,
				'has_more' => true,
			),
			$preview
		);
		$this->assertNotNull( get_post( $first ) );
		$this->assertSame( 'legacy', get_metadata( 'post', $first, 'revision_fixture', true ) );

		$applied = EventRevisionCleanup::run_batch( $after, $through, 1, false );
		$this->assertSame(
			array(
				'matched'  => 1,
				'deleted'  => 1,
				'next_id'  => $first,
				'has_more' => true,
			),
			$applied
		);
		$this->assertNull( get_post( $first ) );
		$this->assertFalse( metadata_exists( 'post', $first, 'revision_fixture' ) );
		$this->assertNotNull( get_post( $last ) );

		$resumed = EventRevisionCleanup::run_batch( $applied['next_id'], $through, 1, false );
		$this->assertSame(
			array(
				'matched'  => 1,
				'deleted'  => 1,
				'next_id'  => $last,
				'has_more' => false,
			),
			$resumed
		);
		$this->assertNull( get_post( $last ) );
		$this->assertNotNull( get_post( $event ) );
		$this->assertNotNull( get_post( $other ) );
		$this->assertSame( 'keep', get_metadata( 'post', $other, 'revision_fixture', true ) );
		$this->assertNotNull( get_post( $new ) );
	}
}

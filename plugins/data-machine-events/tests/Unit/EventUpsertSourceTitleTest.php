<?php
/**
 * Title-only source changes and hand-corrected titles (#4542).
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachine\Abilities\Content\UpsertPostAbility;
use DataMachine\Core\EngineData;
use DataMachineEvents\Core\DuplicateDetection\PreAIEventDedupGate;
use DataMachineEvents\Core\EventOwnership;
use DataMachineEvents\Core\EventSourceTitle;
use DataMachineEvents\Steps\Upsert\Events\EventUpsert;

require_once __DIR__ . '/EventUpsertTestCase.php';

/** Remembered source title behavior at the upsert boundary. */
class EventUpsertSourceTitleTest extends EventUpsertTestCase {

	private function event( array $overrides = array() ): array {
		return array_merge(
			array(
				'title'           => 'Harbor Lights Quartet',
				'venue'           => 'Source Title Hall',
				'startDate'       => self::future_year() . '-06-12',
				'startTime'       => '20:00',
				'description'     => 'An evening show.',
				'source_type'     => 'universal_web_scraper',
				'item_identifier' => 'listing-1',
			),
			$overrides
		);
	}

	private function import( array $overrides = array() ): array {
		$result = $this->invoke_upsert( $this->event( $overrides ) );
		$this->assertTrue( $result['success'], (string) wp_json_encode( $result ) );
		return $result['data'];
	}

	/** Import where the AI step worded the title differently than the source. */
	private function importWorded( string $source_title, string $ai_title, array $overrides = array() ): array {
		$event                = $this->event( $overrides );
		$parameters           = array_merge( $event, array( 'title' => $ai_title ) );
		$parameters['engine'] = new EngineData( array_merge( $event, array( 'title' => $source_title ) ), 0 );
		$parameters['job_id'] = 0;

		$method = new \ReflectionMethod( $this->handler, 'executeUpsert' );
		$method->setAccessible( true );
		$result = $method->invoke( $this->handler, $parameters, array( 'post_status' => 'publish' ) );
		$this->assertTrue( $result['success'], (string) wp_json_encode( $result ) );
		return $result['data'];
	}

	private function create( array $overrides = array() ): int {
		$data = $this->import( $overrides );
		$this->assertSame( 'created', $data['action'] );
		return (int) $data['post_id'];
	}

	/** Correct the title without taking ownership from the importer. */
	private function correctTitle( int $post_id, string $title ): void {
		wp_update_post(
			array(
				'ID'         => $post_id,
				'post_title' => $title,
			)
		);
		$this->assertFalse( EventOwnership::isHumanOwned( $post_id ) );
	}

	private function assertImport( array $data, int $post_id, string $action, string $title ): void {
		$this->assertSame( $post_id, (int) $data['post_id'] );
		$this->assertSame( $action, $data['action'] );
		$this->assertSame( $title, get_post( $post_id )->post_title );
	}

	public function test_create_remembers_title_and_same_title_is_no_change(): void {
		$post_id = $this->create();
		$this->assertSame( 'Harbor Lights Quartet', EventSourceTitle::remembered( $post_id ) );

		$this->assertImport( $this->import(), $post_id, 'no_change', 'Harbor Lights Quartet' );
	}

	public function test_title_only_change_updates_title_and_keeps_hash_and_content(): void {
		$post_id = $this->create();
		$hash    = get_post_meta( $post_id, UpsertPostAbility::META_CONTENT_HASH, true );
		$content = get_post( $post_id )->post_content;
		$this->assertSame( md5( $content ), $hash );

		$this->assertImport( $this->import( array( 'title' => 'Harbor Lights Quintet' ) ), $post_id, 'updated', 'Harbor Lights Quintet' );
		$this->assertSame( $content, get_post( $post_id )->post_content );
		$this->assertSame( $hash, get_post_meta( $post_id, UpsertPostAbility::META_CONTENT_HASH, true ) );
		$this->assertSame( 'Harbor Lights Quintet', EventSourceTitle::remembered( $post_id ) );

		$this->assertImport( $this->import( array( 'title' => 'Harbor Lights Quintet' ) ), $post_id, 'no_change', 'Harbor Lights Quintet' );
	}

	public function test_title_and_detail_change_together_store_the_new_hash(): void {
		$post_id = $this->create();
		$change  = array(
			'title'       => 'Harbor Lights Quintet',
			'description' => 'Now with a guest.',
		);

		$this->assertImport( $this->import( $change ), $post_id, 'updated', 'Harbor Lights Quintet' );
		$content = get_post( $post_id )->post_content;
		$this->assertStringContainsString( 'Now with a guest.', $content );
		$this->assertSame( md5( $content ), get_post_meta( $post_id, UpsertPostAbility::META_CONTENT_HASH, true ) );
		$this->assertImport( $this->import( $change ), $post_id, 'no_change', 'Harbor Lights Quintet' );
	}

	public function test_corrected_title_survives_until_the_source_renames(): void {
		$post_id = $this->create();
		$this->correctTitle( $post_id, 'The Harbor Lights Quartet (Album Release)' );

		$this->assertImport( $this->import(), $post_id, 'no_change', 'The Harbor Lights Quartet (Album Release)' );

		$detail = array( 'description' => 'Doors moved up.' );
		$this->assertImport( $this->import( $detail ), $post_id, 'updated', 'The Harbor Lights Quartet (Album Release)' );
		$this->assertStringContainsString( 'Doors moved up.', get_post( $post_id )->post_content );

		$renamed = $detail + array( 'title' => 'Harbor Lights Farewell' );
		$this->assertImport( $this->import( $renamed ), $post_id, 'updated', 'Harbor Lights Farewell' );
	}

	public function test_event_without_remembered_title_is_not_rewritten_and_picks_up_next_change(): void {
		$post_id = $this->create();
		delete_post_meta( $post_id, EventSourceTitle::META_KEY );
		$this->correctTitle( $post_id, 'Legacy Title' );
		$updates = 0;
		$counter = static function ( int $updated_id ) use ( &$updates, $post_id ): void {
			$updates += $updated_id === $post_id ? 1 : 0;
		};
		add_action( 'post_updated', $counter );

		$this->assertImport( $this->import(), $post_id, 'no_change', 'Legacy Title' );
		remove_action( 'post_updated', $counter );
		$this->assertSame( 0, $updates );
		$this->assertSame( 'Harbor Lights Quartet', EventSourceTitle::remembered( $post_id ) );

		$this->assertImport( $this->import( array( 'title' => 'Harbor Lights Quintet' ) ), $post_id, 'updated', 'Harbor Lights Quintet' );
	}

	public function test_event_without_remembered_title_still_takes_title_with_a_detail_change(): void {
		$post_id = $this->create();
		delete_post_meta( $post_id, EventSourceTitle::META_KEY );
		$this->correctTitle( $post_id, 'Legacy Title' );

		$this->assertImport( $this->import( array( 'description' => 'New copy.' ) ), $post_id, 'updated', 'Harbor Lights Quartet' );
		$this->assertSame( 'Harbor Lights Quartet', EventSourceTitle::remembered( $post_id ) );
	}

	public function test_second_source_cannot_change_or_remember_the_title(): void {
		$post_id = $this->create();
		$primary = get_post_meta( $post_id, EventUpsert::SOURCE_IDENTITY_META_KEY, true );
		$second  = array(
			'title'           => 'Harbor Lights Quartet Live',
			'source_type'     => 'dice_fm',
			'item_identifier' => 'other-feed-9',
			'description'     => 'Copy from the second source.',
		);
		// Link the second source so it resolves to this event by identity.
		EventOwnership::linkSourceIdentity( $post_id, hash( 'sha256', "dice_fm\0other-feed-9" ) );

		$this->assertImport( $this->import( $second ), $post_id, 'updated', 'Harbor Lights Quartet' );
		$this->assertSame( 'Harbor Lights Quartet', EventSourceTitle::remembered( $post_id ) );
		$this->assertSame( $primary, get_post_meta( $post_id, EventUpsert::SOURCE_IDENTITY_META_KEY, true ) );

		$second['title'] = 'Harbor Lights Quartet Live Again';
		$this->assertImport( $this->import( $second ), $post_id, 'no_change', 'Harbor Lights Quartet' );
	}

	public function test_fill_only_import_keeps_human_title_and_remembers_nothing(): void {
		$post_id = $this->create();
		delete_post_meta( $post_id, EventSourceTitle::META_KEY );
		update_post_meta( $post_id, EventOwnership::OWNERSHIP_META_KEY, EventOwnership::OWNER_HUMAN );
		$this->assertTrue( EventOwnership::isHumanOwned( $post_id ) );

		$data = $this->import( array( 'title' => 'Harbor Lights Quintet' ) );
		$this->assertSame( $post_id, (int) $data['post_id'] );
		$this->assertSame( 'Harbor Lights Quartet', get_post( $post_id )->post_title );
		$this->assertSame( '', EventSourceTitle::remembered( $post_id ) );
	}

	public function test_ampersand_encoding_is_not_a_title_change(): void {
		$post_id = $this->create( array( 'title' => 'Salt & Cedar' ) );

		$this->assertImport( $this->import( array( 'title' => 'Salt &amp; Cedar' ) ), $post_id, 'no_change', 'Salt & Cedar' );
		$this->assertImport( $this->import( array( 'title' => 'Salt & Cedar' ) ), $post_id, 'no_change', 'Salt & Cedar' );
		$this->assertSame( 'Salt & Cedar', EventSourceTitle::remembered( $post_id ) );
	}

	public function test_failed_write_is_retried_on_the_next_run(): void {
		$post_id = $this->create();
		$rename  = array( 'title' => 'Harbor Lights Quintet' );

		// Core reports a failed write when the post counts as empty.
		add_filter( 'wp_insert_post_empty_content', '__return_true' );
		$failed = $this->invoke_upsert( $this->event( $rename ) );
		remove_filter( 'wp_insert_post_empty_content', '__return_true' );

		$this->assertFalse( $failed['success'] );
		$this->assertSame( 'Harbor Lights Quartet', get_post( $post_id )->post_title );
		$this->assertSame( 'Harbor Lights Quartet', EventSourceTitle::remembered( $post_id ) );
		$this->assertImport( $this->import( $rename ), $post_id, 'updated', 'Harbor Lights Quintet' );
	}

	public function test_ai_wording_alone_is_not_a_title_change(): void {
		$created = $this->importWorded( 'HARBOR LIGHTS QUARTET', 'Harbor Lights Quartet' );
		$post_id = (int) $created['post_id'];
		$this->assertSame( 'HARBOR LIGHTS QUARTET', EventSourceTitle::remembered( $post_id ) );

		$again = $this->importWorded( 'HARBOR LIGHTS QUARTET', 'The Harbor Lights Quartet Live' );
		$this->assertImport( $again, $post_id, 'no_change', get_post( $post_id )->post_title );
		$this->assertStringNotContainsString( 'Live', get_post( $post_id )->post_title );
	}

	public function test_persistence_hook_still_sees_title_only_updates(): void {
		$post_id  = $this->create();
		$contexts = array();
		add_filter(
			'datamachine_events_before_event_upsert_persistence',
			static function ( $preflight, array $context ) use ( &$contexts ) {
				$contexts[] = $context;
				return $preflight;
			},
			10,
			2
		);
		$this->import( array( 'title' => 'Harbor Lights Quintet' ) );

		$this->assertCount( 1, $contexts );
		$this->assertSame( $post_id, $contexts[0]['existing_post_id'] );
		$this->assertFalse( $contexts[0]['fill_only'] );
	}

	public function test_gate_remembers_a_skipped_title_and_passes_a_recapitalized_one(): void {
		$post_id = $this->create();
		delete_post_meta( $post_id, EventSourceTitle::META_KEY );

		$this->assertTrue( $this->gate( 'Harbor Lights Quartet' )['skip'] ?? false );
		$this->assertSame( 'Harbor Lights Quartet', EventSourceTitle::remembered( $post_id ) );

		$this->assertTrue( $this->gate( 'Harbor Lights Quartet' )['skip'] ?? false );
		$this->assertNull( $this->gate( 'HARBOR Lights Quartet' ) );
	}

	private function gate( string $title ): ?array {
		$engine                = $this->event( array( 'title' => $title ) );
		$engine['flow_config'] = array( 'upsert' => array( 'handler_slugs' => array( 'upsert_event' ) ) );
		return PreAIEventDedupGate::check( null, new EngineData( $engine, null ), array(), 994801 );
	}
}

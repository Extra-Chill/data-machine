<?php
/**
 * Daily performer maintenance against real WordPress terms and relationships.
 *
 * @package DataMachineEvents\Tests\Integration
 */

namespace DataMachineEvents\Tests\Integration;

use DataMachine\Core\Database\Flows\Flows;
use DataMachine\Core\Database\Jobs\Jobs;
use DataMachine\Core\WordPress\TermAliases;
use DataMachineEvents\Core\Event_Post_Type;
use DataMachineEvents\Core\Event_Type_Taxonomy;
use DataMachineEvents\Core\EventDatesTable;
use DataMachineEvents\Core\EventLineupCheck;
use DataMachineEvents\Core\EventLineupGrowth;
use DataMachineEvents\Core\EventLineupRepair;
use DataMachineEvents\Core\EventOwnership;
use DataMachineEvents\Core\EventPerformerMaintenance;
use DataMachineEvents\Core\EventTermCheck;
use DataMachineEvents\Core\TextNormalization;
use DataMachineEvents\Steps\Upsert\Events\EventTaxonomyAssigner;
use WP_UnitTestCase;

class EventPerformerMaintenanceTest extends WP_UnitTestCase {

	private const TAXONOMY = 'maintenance_artist';
	private array $modes   = array();
	private array $limits  = array();
	private int $now;

	public function setUp(): void {
		parent::setUp();
		if ( ! post_type_exists( Event_Post_Type::POST_TYPE ) ) {
			Event_Post_Type::register();
		}
		register_taxonomy( self::TAXONOMY, Event_Post_Type::POST_TYPE, array(
			'sort'         => true,
			'hierarchical' => true,
		) );
		add_filter( 'data_machine_events_performer_taxonomy', static fn() => self::TAXONOMY, PHP_INT_MAX );
		add_filter( 'data_machine_events_normalize_performer_name', static fn( $name ) => 'TBD' === $name ? '' : $name );
		add_filter( 'datamachine_events_performer_maintenance_modes', fn() => $this->modes );
		add_filter( 'datamachine_events_performer_maintenance_limits', fn() => $this->limits );
		delete_option( EventLineupCheck::STATE_OPTION );
		wp_set_current_user( 0 );
		$this->now = time() + HOUR_IN_SECONDS;
	}

	public function tearDown(): void {
		unregister_taxonomy( self::TAXONOMY );
		parent::tearDown();
	}

	private function term( string $name, array $args = array() ): int {
		$term = wp_insert_term( $name, self::TAXONOMY, $args );
		$this->assertNotWPError( $term );
		return (int) $term['term_id'];
	}

	private function event( array $terms, string $status = 'publish' ): int {
		$id = self::factory()->post->create( array(
			'post_type'   => Event_Post_Type::POST_TYPE,
			'post_status' => $status,
		) );
		$this->assertNotWPError( wp_set_object_terms( $id, $terms, self::TAXONOMY ) );
		return $id;
	}

	private function bill( int $id ): array {
		return array_map( static fn( $term_id ) => get_term( $term_id )->name, ( new EventTaxonomyAssigner() )->orderedPerformerIds( $id )['ids'] );
	}

	private function run_check( int $elapsed = 0 ): array {
		$this->now += $elapsed;
		return ( new EventLineupCheck() )->run( $this->now )['performer_maintenance'] ?? array();
	}

	private function block( int $id ): void {
		add_filter( 'datamachine_term_merge_blockers', static function ( $blockers, $source ) use ( $id ) {
			if ( $id === $source->term_id ) {
				$blockers[] = array(
					'code'    => 'test_protected',
					'message' => 'Manually protected term.',
				);
			}
			return $blockers;
		}, 10, 2 );
	}

	public function test_changed_events_preserve_order_and_leave_human_owned_and_curated_terms_alone(): void {
		$this->modes = array(
			'changed' => 'apply',
			'merge'   => 'apply',
		);
		$joined      = $this->term( 'Zulu; Shy, Low; Dan + Shay' );
		$placeholder = $this->term( 'TBD' );
		$protected   = $this->term( 'Alias Owned; Billing' );
		$incoming    = $this->term( 'Already; Curated' );
		$nested      = $this->term( 'Band (with Guest; Friend)' );
		$after       = $this->term( 'Closer' );
		$this->assertNotWPError( TermAliases::add( self::TAXONOMY, $protected, 'Curated Name' ) );
		$this->assertNotWPError( TermAliases::add( self::TAXONOMY, $after, 'Already; Curated' ) );
		$event = $this->event( array( $after, $joined, $placeholder, $protected, $incoming, $nested ) );
		$human = $this->event( array( $placeholder ) );
		EventOwnership::markHumanOwned( $human, 1 );
		$redirects = array();
		add_action( 'datamachine_term_merged', static function ( $source, $target, $old_url ) use ( &$redirects ) {
			$redirects[] = array( $source->term_id, $target->name, $old_url );
		}, 10, 3 );

		$run = $this->run_check();
		$this->assertSame( array( 'Closer', 'Zulu', 'Shy, Low', 'Dan + Shay', 'Alias Owned; Billing', 'Already; Curated', 'Band (with Guest; Friend)' ), $this->bill( $event ) );
		$this->assertSame( array( 'TBD' ), $this->bill( $human ) );
		$this->assertSame( 1, $run['applied']['billing_split'] );
		$this->assertSame( 1, $run['applied']['placeholder_removed'] );
		$this->assertSame( 1, $run['applied']['joined_merged'] );
		$this->assertSame( array( $joined, 'Zulu' ), array_slice( $redirects[0], 0, 2 ) );
		$this->assertNotEmpty( $redirects[0][2] );
		$this->assertNull( TermAliases::find( 'Zulu; Shy, Low; Dan + Shay', self::TAXONOMY ) );
		$this->assertNull( get_term( $joined, self::TAXONOMY ) );
		update_post_meta( $event, EventLineupGrowth::CHANGED_META_KEY, gmdate( 'Y-m-d H:i:s', $this->now ) );
		$this->assertSame( 0, array_sum( $this->run_check( HOUR_IN_SECONDS )['applied'] ) );
	}

	public function test_report_lists_candidates_without_changing_terms_or_relationships(): void {
		$joined     = $this->term( 'One; Two' );
		$event      = $this->event( array( $joined ) );
		$unused     = $this->term( 'Unused' );
		$empty_bill = $this->term( 'Existing; Other' );
		$target     = $this->term( 'Existing' );
		$this->event( array( $target ) );
		$this->assertSame( array(), $this->run_check() );
		$this->modes = array(
			'archive' => 'report',
			'merge'   => 'report',
			'unused'  => 'report',
		);
		$run         = $this->run_check();
		$this->assertSame( 1, $run['planned']['billing_split'] );
		$this->assertSame( 1, $run['planned']['unused_marked'] );
		$this->assertSame( 1, $run['planned']['joined_merged'] );
		$this->assertSame( $target, $run['listing'][1]['target_id'] );
		$this->assertNotNull( get_term( $empty_bill, self::TAXONOMY ) );
		$this->assertSame( array( 'One', 'Two' ), $run['listing'][0]['acts'] );
		$this->assertSame( $event, $run['listing'][0]['event_id'] );
		$this->assertSame( $run, EventLineupCheck::summary()['last_run']['performer_maintenance'] );
		$this->assertSame( array( 'One; Two' ), $this->bill( $event ) );
		$this->assertNull( term_exists( 'One', self::TAXONOMY ) );
		$this->assertSame( array(), get_term_meta( $unused ) );
	}

	private function set_billing( int $id, string $billing, array $details = array() ): void {
		wp_update_post( array(
			'ID'           => $id,
			'post_content' => wp_slash( '<!-- wp:' . Event_Post_Type::EVENT_DETAILS_BLOCK_NAME . ' ' . wp_json_encode( array( 'performer' => $billing ) + $details ) . ' /-->' ),
		) );
	}

	private function leak_event( array $acts, array $extras, string $venue, string $title = '' ): int {
		$id = $this->event( array_merge( $acts, $extras ) );
		$names = array_map( static fn( int $term_id ): string => get_term( $term_id )->name, $acts );
		wp_update_post( array( 'ID' => $id, 'post_title' => $title ?: $names[0] ) );
		$this->set_billing( $id, implode( ' | ', $names ) );
		$this->assertNotWPError( wp_set_object_terms( $id, $venue, 'venue' ) );
		EventDatesTable::upsert( $id, '2031-06-04 20:00:00', '2031-06-04 23:00:00', 'publish' );
		return $id;
	}

	public function test_co_leaks_on_old_bills_are_reported_then_applied_in_billing_order(): void {
		$leak = array_map( $this->term( ... ), array( 'Bramble Transit', 'Mica Parade', 'Quartz Echo' ) );
		$solo = $this->term( 'VĒLORA' );
		$opener = $this->term( 'Aster Weather' );
		$band = $this->term( 'The Lantern Revue' );
		$crew = array();
		for ( $i = 1; $i <= 12; ++$i ) {
			$crew[] = $this->term( 'Cipher Act ' . $i );
		}
		$solo_show = $this->leak_event( array( $solo ), array_merge( $leak, array( $opener ) ), 'Paper Room' );
		$band_show = $this->leak_event( array( $band ), $leak, 'Copper Hall' );
		$crew_leak = array_map( $this->term( ... ), array( 'Tern Assembly', 'Winter Loom' ) );
		$crew_show = $this->leak_event( $crew, $crew_leak, 'Signal Loft' );
		$events = array( $solo_show, $band_show );
		foreach ( array( 'Rain Loom', 'Kite Sundial' ) as $headliner ) {
			$events[] = $this->leak_event( array( $this->term( $headliner ) ), $leak, $headliner . ' Theatre' );
		}
		foreach ( array( 'Bóreal Constellation', 'Silver Funnel', 'Tide Projector' ) as $headliner ) {
			$this->leak_event( array( $this->term( $headliner ) ), $crew_leak, $headliner . ' Stage' );
		}
		$before = $this->bill( $solo_show );

		$this->assertSame( array(), $this->run_check() );
		$this->modes = array( 'leaks' => 'report' );
		$this->limits = array( 'leak_limit' => 1 );
		$report = $this->run_check();
		$this->assertSame( 0, EventLineupCheck::summary()['last_run']['checked'] );
		$this->assertSame( 3, $report['planned']['leak_removed'] );
		$this->assertSame( array( $solo_show, $solo_show, $solo_show ), array_column( $report['listing'], 'event_id' ) );
		$this->assertSame( array_slice( $events, 1 ), $report['listing'][0]['evidence_events'] );
		$this->assertSame( 'co_leaked_pair', $report['listing'][0]['reason'] );
		$this->assertSame( $before, $this->bill( $solo_show ) );
		$this->assertSame( '', get_post_meta( $solo_show, EventLineupRepair::RECORD_META_KEY, true ) );
		$this->assertSame( $band_show, $this->run_check()['listing'][0]['event_id'] );

		$this->modes = array( 'leaks' => 'apply' );
		$this->limits = array();
		$this->assertSame( 20, $this->run_check()['applied']['leak_removed'] );
		$this->assertSame( array( 'VĒLORA', 'Aster Weather' ), $this->bill( $solo_show ) );
		$this->assertSame( array( 'The Lantern Revue' ), $this->bill( $band_show ) );
		$this->assertSame( array_map( static fn( int $id ): string => get_term( $id )->name, $crew ), $this->bill( $crew_show ) );
		$this->assertSame( array( $solo_show => 'restored' ), ( new EventLineupRepair() )->restore( array( $solo_show ) ) );
		$this->assertSame( $before, $this->bill( $solo_show ) );
		// Reintroduce the witnesses: the restored relationships still stay put.
		foreach ( array_slice( $events, 1 ) as $id ) {
			$this->assertNotWPError( wp_add_object_terms( $id, $leak, self::TAXONOMY ) );
		}
		$this->assertSame( 0, $this->run_check()['applied']['leak_removed'] );
		$this->assertSame( $before, $this->bill( $solo_show ) );
	}

	public function test_co_leaks_keep_protected_and_incomplete_bills_and_artists_named_by_the_source(): void {
		$leak = array_map( $this->term( ... ), array( 'Juniper Code', 'Amber Circuit' ) );
		$shows = array();
		foreach ( array( 'Violet Quill', 'Ink Caravan', 'Nova Clock', 'Fable Torch', 'Pebble Kite', 'Salt Orchard', 'Indigo Beacon', 'Mint Compass', 'Paper Prism' ) as $headliner ) {
			$shows[] = $this->leak_event( array( $this->term( $headliner ) ), $leak, $headliner . ' Hall' );
		}
		$festival = $this->leak_event( array( $this->term( 'Birch Chorus' ) ), $leak, 'River Stage', 'Brightwater Fest' );
		$typed_festival = $this->leak_event( array( $this->term( 'Grove Works' ) ), $leak, 'Grove Stage' );
		$this->assertNotWPError( wp_set_object_terms( $typed_festival, 'Festival', Event_Type_Taxonomy::TAXONOMY ) );
		$this->set_billing( $shows[0], 'Violet Quill', array( 'eventType' => 'Festival' ) );
		$this->set_billing( $shows[1], 'Ink Caravan | Unattached Act' );
		$this->set_billing( $shows[2], '' );
		EventDatesTable::upsert( $shows[3], '2031-06-04 20:00:00', '2031-06-06 23:00:00', 'publish' );
		EventOwnership::markHumanOwned( $shows[4], 1 );
		register_taxonomy( 'maintenance_series', Event_Post_Type::POST_TYPE );
		wp_set_object_terms( $shows[5], 'Showcase', 'maintenance_series' );
		add_filter( 'data_machine_events_term_checks', static fn() => array( new class implements EventTermCheck {
			public function taxonomy(): string {
				return 'maintenance_series';
			}
			public function removable( array $event_ids ): array {
				return array();
			}
			public function apply( array $rows ): array {
				return array( 'removed' => 0, 'failed' => array() );
			}
			public function suspicious( int $event_id, array $removable ): array {
				return array();
			}
			public function protects_lineup( int $event_id ): bool {
				return has_term( '', $this->taxonomy(), $event_id );
			}
		} ) );
		$job = new Jobs();
		$job_id = (int) $job->create_job( array( 'pipeline_id' => 1, 'flow_id' => 175 ) );
		$this->assertGreaterThan( 0, $job_id );
		$this->assertTrue( $job->store_engine_data( $job_id, array( 'event_id' => $shows[6], 'performer' => 'Juniper Code' ) ) );
		update_post_meta( $shows[6], '_datamachine_post_flow_id', 175 );
		wp_update_post( array(
			'ID'           => $shows[7],
			'post_content' => wp_slash( get_post_field( 'post_content', $shows[7], 'raw' ) . '<p>With Juniper Code.</p>' ),
		) );
		wp_update_post( array( 'ID' => $shows[8], 'post_title' => 'Paper Prism with Juniper Code' ) );
		for ( $i = 1; $i <= 4; ++$i ) {
			$this->leak_event( array( $this->term( 'Witness ' . $i ) ), $leak, 'Witness Stage ' . $i );
		}

		$this->modes = array( 'leaks' => 'apply' );
		$this->assertSame( 8, $this->run_check()['applied']['leak_removed'] );
		foreach ( array_merge( $shows, array( $festival, $typed_festival ) ) as $id ) {
			$this->assertContains( 'Juniper Code', $this->bill( $id ) );
			$this->assertContains( 'Amber Circuit', $this->bill( $id ) );
		}
		unregister_taxonomy( 'maintenance_series' );
	}

	public function test_co_leaks_need_a_pair_on_unrelated_bills_and_skip_overflow(): void {
		$headliner = $this->term( 'Polar Telegraph' );
		$package = array_map( $this->term( ... ), array( 'Cinder Window', 'Plum Atlas' ) );
		$single = $this->term( 'Spruce Radio' );
		$busy = array_map( $this->term( ... ), array( 'Lilac Loom', 'Velvet Code' ) );
		$kept = array();
		for ( $i = 1; $i <= 4; ++$i ) {
			$kept[] = $this->leak_event( array( $headliner ), $package, 'Tour Venue ' . $i );
			$kept[] = $this->leak_event( array( $this->term( 'Singular ' . $i ) ), array( $single ), 'Single Venue ' . $i );
			$kept[] = $this->leak_event( array( $this->term( 'Busy ' . $i ) ), $busy, 'Busy Venue ' . $i );
		}
		for ( $i = 0; $i < 197; ++$i ) {
			$this->event( array( $busy[0] ), 'draft' );
		}
		$this->modes = array( 'leaks' => 'apply' );
		$this->assertSame( 0, $this->run_check()['applied']['leak_removed'] );
		foreach ( $kept as $id ) {
			$this->assertGreaterThan( 1, count( $this->bill( $id ) ) );
		}
	}

	public function test_co_leaks_remove_a_group_left_on_two_unrelated_bills_only(): void {
		$names = array( 'Ember Canal', 'Frost Ledger', 'Gilded Moth', 'Harbor Static', 'Iris Engine' );
		$group = array_map( $this->term( ... ), $names );
		$small = array_map( $this->term( ... ), array( 'Jade Relay', 'Kelp Radio', 'Lunar Attic', 'Moss Signal' ) );
		$tour  = array_map( $this->term( ... ), array( 'Nettle Row', 'Oak Siren', 'Pine Meter', 'Reed Vault', 'Sable Gate' ) );
		$first = $this->leak_event( array( $this->term( 'Thistle King' ) ), $group, 'Umber Hall' );
		$other = $this->leak_event( array( $this->term( 'Vesper Coil' ) ), $group, 'Willow Room' );
		// Four shared artists on two bills are not enough.
		$kept = array(
			$this->leak_event( array( $this->term( 'Xenon Lake' ) ), $small, 'Yarrow Club' ),
			$this->leak_event( array( $this->term( 'Zephyr Mill' ) ), $small, 'Acorn Stage' ),
		);
		// A package tour shares its headliner at every stop.
		$headliner = $this->term( 'Basalt Choir' );
		$kept[]    = $this->leak_event( array( $headliner ), $tour, 'Cedar Arena' );
		$kept[]    = $this->leak_event( array( $headliner ), $tour, 'Dune Arena' );
		$before    = array_map( $this->bill( ... ), $kept );

		$this->modes = array( 'leaks' => 'report' );
		$report = $this->run_check();
		$this->assertSame( 10, $report['planned']['leak_removed'] );
		$this->assertSame( array( 'co_leaked_group' ), array_values( array_unique( array_column( $report['listing'], 'reason' ) ) ) );
		$this->assertSame( array( $other ), $report['listing'][0]['evidence_events'] );

		$this->modes = array( 'leaks' => 'apply' );
		$this->assertSame( 10, $this->run_check()['applied']['leak_removed'] );
		$this->assertSame( array( 'Thistle King' ), $this->bill( $first ) );
		$this->assertSame( array( 'Vesper Coil' ), $this->bill( $other ) );
		$this->assertSame( $before, array_map( $this->bill( ... ), $kept ) );
	}

	public function test_fragments_are_off_then_reported_and_applied_with_undo(): void {
		$first    = $this->term( 'Orchid Vale' );
		$second   = $this->term( 'Copper Lark' );
		$third    = $this->term( 'Dusk Semaphore' );
		$fragment = $this->term( 'Vale Copper' );
		$joined   = $this->term( 'Orchid Vale with Special Guest Copper Lark' );
		$trio     = $this->term( 'Orchid Vale Trio' );
		$skips    = $this->term( 'Orchid Vale Dusk Semaphore' );
		$event    = $this->event( array( $first, $fragment, $second, $joined, $third, $trio, $skips ) );
		$own_show = $this->event( array( $first, $second, $fragment ) );
		$unknown  = $this->event( array( $first, $second, $fragment ) );
		$partial  = $this->event( array( $first, $second, $fragment ) );
		$human    = $this->event( array( $first, $second, $fragment ) );
		$this->set_billing( $event, 'Orchid Vale | Copper Lark | Dusk Semaphore' );
		$this->set_billing( $own_show, 'Vale Copper' );
		$this->set_billing( $partial, 'Orchid Vale | Copper Lark | Missing Act' );
		$this->set_billing( $human, 'Orchid Vale | Copper Lark' );
		EventOwnership::markHumanOwned( $human, 1 );
		$before = $this->bill( $event );

		$this->assertSame( array(), $this->run_check() );
		$this->modes = array( 'fragments' => 'report' );
		$report = $this->run_check();
		$this->assertSame( 2, $report['planned']['fragment_removed'] );
		$this->assertSame( array( $event, $event ), array_column( $report['listing'], 'event_id' ) );
		$this->assertSame( $before, $this->bill( $event ) );
		$this->assertSame( '', get_post_meta( $event, EventLineupRepair::RECORD_META_KEY, true ) );

		$this->modes = array( 'fragments' => 'apply' );
		$this->assertSame( 2, $this->run_check()['applied']['fragment_removed'] );
		$this->assertSame( array( 'Orchid Vale', 'Copper Lark', 'Dusk Semaphore', 'Orchid Vale Trio', 'Orchid Vale Dusk Semaphore' ), $this->bill( $event ) );
		foreach ( array( $own_show, $unknown, $partial, $human ) as $kept ) {
			$this->assertContains( 'Vale Copper', $this->bill( $kept ) );
		}
		$this->assertSame( array( $event => 'restored' ), ( new EventLineupRepair() )->restore( array( $event ) ) );
		$this->assertSame( $before, $this->bill( $event ) );
		$this->assertSame( 0, $this->run_check()['applied']['fragment_removed'] );
	}

	public function test_runtime_cache_drops_earlier_fragment_events(): void {
		if ( wp_using_ext_object_cache() || ! wp_cache_supports( 'flush_runtime' ) ) {
			$this->markTestSkipped( 'Requires the default runtime-only object cache.' );
		}
		$terms = array_map( $this->term( ... ), array( 'Orchid Vale', 'Copper Lark', 'Vale Copper' ) );
		$first = $this->event( $terms );
		$this->set_billing( $first, 'Orchid Vale | Copper Lark' );
		$ids = self::factory()->post->create_many( 50, array(
			'post_type'   => Event_Post_Type::POST_TYPE,
			'post_status' => 'publish',
		) );
		$last = end( $ids );
		$this->modes  = array( 'fragments' => 'report' );
		$this->limits = array( 'fragment_limit' => 51 );
		wp_cache_flush_runtime();

		$maintenance = new EventPerformerMaintenance();
		$progress    = $maintenance->sweep( array(), $this->now, gmdate( 'Y-m-d H:i:s', $this->now ), microtime( true ) + 30 );
		$this->assertSame( $last, $progress['fragments'] );
		$this->assertSame( 1, $maintenance->totals()['planned']['fragment_removed'] );
		$this->assertSame( 0, $maintenance->totals()['failed'] );
		$this->assertFalse( wp_cache_get( $first, 'posts' ) );
		$this->assertNotFalse( wp_cache_get( $last, 'posts' ) );
	}

	public function test_fragments_keep_a_real_act_whose_name_was_split_by_the_billing(): void {
		$whole = $this->term( 'North and South' );
		$event = $this->event( array( $this->term( 'North' ), $this->term( 'South' ), $whole ) );
		$this->event( array( $whole ) );
		$this->set_billing( $event, 'North | South' );

		$this->modes = array( 'fragments' => 'apply' );
		$this->assertSame( 0, $this->run_check()['applied']['fragment_removed'] );
		$this->assertContains( 'North and South', $this->bill( $event ) );
	}

	public function test_fragments_match_billed_names_without_trailing_punctuation(): void {
		$event = $this->event( array( $this->term( 'Orchid Vale' ), $this->term( 'Copper Lark' ), $this->term( 'Vale Copper Lark' ) ) );
		$this->set_billing( $event, 'Orchid Vale | Copper Lark!!!' );

		$this->modes = array( 'fragments' => 'apply' );
		$this->assertSame( 1, $this->run_check()['applied']['fragment_removed'] );
		$this->assertSame( array( 'Orchid Vale', 'Copper Lark' ), $this->bill( $event ) );
	}

	public function test_entity_terminators_do_not_split_stored_performer_names(): void {
		$single = array( 'Nola!&lt;3', 'The &lt;3', 'Edge &lt;3' );
		$bills  = array( 'WOLF; Sunny Side Down', 'A &amp; B; C', 'Heart &lt;3; Opener' );
		$terms  = array_map( $this->term( ... ), array_merge( $single, $bills ) );
		$event  = $this->event( $terms );
		$this->assertSame( array_merge( $single, $bills ), $this->bill( $event ) );

		$this->modes  = array( 'changed' => 'report' );
		$maintenance = new EventPerformerMaintenance();
		$maintenance->changedEvent( $event );
		$this->assertSame(
			array( array( 'WOLF', 'Sunny Side Down' ), array( 'A & B', 'C' ), array( 'Heart &lt;3', 'Opener' ) ),
			array_column( $maintenance->totals()['listing'], 'acts' )
		);

		$this->modes  = array( 'changed' => 'apply' );
		$maintenance = new EventPerformerMaintenance();
		$maintenance->changedEvent( $event );
		$this->assertSame( 3, $maintenance->totals()['applied']['billing_split'] );
		$this->assertSame( 0, $maintenance->totals()['failed'] );
		$this->assertSame(
			array( 'Nola!<3', 'The <3', 'Edge <3', 'WOLF', 'Sunny Side Down', 'A & B', 'C', 'Heart <3', 'Opener' ),
			array_map( TextNormalization::decode_entities( ... ), $this->bill( $event ) )
		);
		$ids = ( new EventTaxonomyAssigner() )->orderedPerformerIds( $event )['ids'];
		$this->assertSame( array_slice( $terms, 0, count( $single ) ), array_slice( $ids, 0, count( $single ) ) );
	}

	public function test_import_splits_decoded_billing_before_sanitizing_individual_acts(): void {
		$assigner = new EventTaxonomyAssigner();
		$this->assertSame(
			array( 'Nola!&lt;3', 'A & B', 'C' ),
			$assigner->mergeLineup( 'Nola!&lt;3; A &amp; B; &lt;b&gt;C&lt;/b&gt;', array() )
		);
	}

	public function test_archive_and_merge_limits_resume_and_never_merge_a_used_or_blocked_term(): void {
		$joined = $this->term( 'One; Two' );
		$first  = $this->event( array( $joined ) );
		$second = $this->event( array( $joined ) );
		$trash  = $this->event( array( $joined ), 'trash' );
		$other  = $this->term( 'Three; Four' );
		$this->term( 'Three' );
		$blocked = $this->term( 'Three; Five' );
		$this->block( $blocked );
		$more = $this->term( 'Three; Six' );
		$this->run_check(); // Advance past these events while maintenance is off.
		$this->modes  = array(
			'archive' => 'apply',
			'merge'   => 'apply',
		);
		$this->limits = array(
			'archive_limit' => 1,
			'merge_limit'   => 1,
		);

		$this->assertSame( 1, $this->run_check()['applied']['billing_split'] );
		$this->assertSame( array( 'One', 'Two' ), $this->bill( $first ) );
		$this->assertSame( array( 'One; Two' ), $this->bill( $second ) );
		$run = $this->run_check();
		$this->assertSame( 1, $run['applied']['billing_split'] );
		// The trashed event is never changed, so the join is still in use.
		$this->assertSame( array( 'One; Two' ), $this->bill( $trash ) );
		$this->assertSame( 1, $run['applied']['joined_merged'] );
		$this->assertNull( get_term( $other, self::TAXONOMY ) );
		$this->assertNotNull( get_term( $more, self::TAXONOMY ) );
		$this->assertSame( 0, $this->run_check()['applied']['joined_merged'] ); // Blocked attempt uses the budget.
		$this->assertSame( 1, $this->run_check()['applied']['joined_merged'] );
		$this->assertNotNull( get_term( $blocked, self::TAXONOMY ) );
	}

	public function test_empty_joined_term_can_retire_when_the_first_act_does_not_exist_yet(): void {
		$joined      = $this->term( 'Missing First; Missing Second' );
		$this->modes = array( 'merge' => 'report' );
		$run         = $this->run_check();
		$this->assertSame( 1, $run['planned']['joined_merged'] );
		$this->assertSame( 'Missing First', $run['listing'][0]['target_name'] );
		$this->assertNull( term_exists( 'Missing First', self::TAXONOMY ) );

		$this->modes = array( 'merge' => 'apply' );
		$this->assertSame( 1, $this->run_check()['applied']['joined_merged'] );
		$this->assertNull( get_term( $joined, self::TAXONOMY ) );
		$this->assertNotNull( term_exists( 'Missing First', self::TAXONOMY ) );
		$this->assertNull( term_exists( 'Missing Second', self::TAXONOMY ) );
		$this->modes = array( 'unused' => 'apply' );
		$this->assertSame( 0, $this->run_check()['applied']['unused_marked'], 'Keep the redirect destination even without an event.' );
	}

	public function test_unused_grace_and_safeguards(): void {
		$this->modes = array( 'unused' => 'apply' );
		$orphan      = $this->term( 'Orphan' );
		$transient   = $this->term( 'Reused' );
		$draft       = $this->term( 'Draft only' );
		$trash       = $this->term( 'Trash only' );
		$post        = $this->event( array( $draft ), 'draft' );
		$this->event( array( $trash ), 'trash' );
		$described = $this->term( 'Described', array( 'description' => 'A saved biography.' ) );
		$parent    = $this->term( 'Parent' );
		$child     = $this->term( 'Child', array( 'parent' => $parent ) );
		$metadata  = $this->term( 'Metadata' );
		$aliased   = $this->term( 'Alias' );
		$blocked   = $this->term( 'Blocked' );
		$this->block( $blocked );
		$configured = $this->term( 'Configured in a flow' );
		$this->assertGreaterThan( 0, ( new Flows() )->create_flow( array(
			'pipeline_id'       => 1,
			'flow_name'         => 'Saved performer selection',
			'flow_config'       => array( 'taxonomy_' . self::TAXONOMY . '_selection' => (string) $configured ),
			'scheduling_config' => array(),
		) ) );
		add_term_meta( $metadata, 'manual', '' );
		add_term_meta( $child, 'manual', '' );
		$this->assertNotWPError( TermAliases::add( self::TAXONOMY, $aliased, 'Recorded spelling' ) );
		$this->limits = array( 'unused_limit' => 1 );
		$this->assertSame( 1, $this->run_check()['applied']['unused_marked'] );
		$this->limits = array();
		$this->assertSame( 1, $this->run_check()['applied']['unused_marked'] );
		$this->assertSame( 0, $this->run_check( 13 * DAY_IN_SECONDS )['applied']['unused_deleted'] );
		wp_add_object_terms( $post, $transient, self::TAXONOMY );
		wp_remove_object_terms( $post, $transient, self::TAXONOMY );
		$this->assertSame( '', get_term_meta( $transient, EventPerformerMaintenance::UNUSED_SINCE, true ) );

		$run = $this->run_check( DAY_IN_SECONDS );
		$this->assertSame( 1, $run['applied']['unused_deleted'] );
		$this->assertSame( 1, $run['applied']['unused_marked'] );
		$this->assertNull( get_term( $orphan, self::TAXONOMY ) );
		foreach ( array( $transient, $draft, $trash, $described, $parent, $child, $metadata, $aliased, $blocked, $configured ) as $id ) {
			$this->assertNotNull( get_term( $id, self::TAXONOMY ) );
		}
		$this->assertSame( 0, array_sum( $this->run_check()['applied'] ) );
	}
}

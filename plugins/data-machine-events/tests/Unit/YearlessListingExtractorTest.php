<?php
/**
 * Regression coverage for yearless listings with a printed weekday.
 *
 * @package DataMachineEvents\Tests\Unit
 */

namespace DataMachineEvents\Tests\Unit;

use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\MusicItemExtractor;
use DataMachineEvents\Steps\EventImport\Handlers\WebScraper\Extractors\RedRocksExtractor;

class YearlessListingExtractorTest extends \WP_UnitTestCase {

	public function test_music_item_keeps_the_date_of_a_recent_show(): void {
		$date   = ( new \DateTimeImmutable( 'today' ) )->modify( '-2 days' );
		$html   = '<div class="music__item"><h2 class="music__artist">Paper Comet</h2><p class="music__date">' . $date->format( 'l, F j' ) . '</p></div>';
		$events = ( new MusicItemExtractor() )->extract( $html, 'https://venue.example.test/' );

		$this->assertSame( array( $date->format( 'Y-m-d' ) ), array_column( $events, 'startDate' ) );
	}

	public function test_event_card_keeps_the_date_and_time_of_a_recent_show(): void {
		$date = ( new \DateTimeImmutable( 'today' ) )->modify( '-2 days' );
		$html = '<main><h2 class="month-header">' . $date->format( 'F Y' ) . '</h2>'
			. '<article class="card-event"><h2 class="card-title">Satin Compass</h2><p class="date">'
			. $date->format( 'D, M j' ) . ', 7:30 pm</p></article></main>';
		$events = ( new RedRocksExtractor() )->extract( $html, 'https://venue.example.test/' );

		$this->assertSame( array( $date->format( 'Y-m-d' ) ), array_column( $events, 'startDate' ) );
		$this->assertSame( array( '19:30' ), array_column( $events, 'startTime' ) );
	}
}

<?php
/**
 * Calendar search radius contract.
 *
 * @package DataMachineEvents\Tests\Unit
 */

// phpcs:disable WordPress.Files.FileName -- PSR-4 test class follows repository naming.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads plugin CSS source.

namespace DataMachineEvents\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The calendar search input and button read a dedicated, host-overridable radius.
 */
class CalendarSearchRadiusTest extends TestCase {

	private function css_block( string $css, string $selector ): string {
		$start = strpos( $css, $selector . ' {' );
		$this->assertNotFalse( $start, $selector . ' must be defined' );
		return substr( $css, $start, strpos( $css, '}', $start ) - $start );
	}

	public function test_root_declares_search_radius_defaulting_to_border_radius(): void {
		$root = file_get_contents( dirname( __DIR__, 2 ) . '/inc/Blocks/root.css' );
		$this->assertMatchesRegularExpression( '/--data-machine-search-radius:\s*var\(--data-machine-border-radius\);/', $root );
	}

	public function test_search_input_and_button_use_search_radius(): void {
		$css = file_get_contents( dirname( __DIR__, 2 ) . '/inc/Blocks/Calendar/style.css' );
		foreach ( array(
			'.data-machine-events-calendar .data-machine-events-filter-bar .data-machine-events-search input.data-machine-events-search-input',
			'.data-machine-events-search-btn',
		) as $selector ) {
			$this->assertStringContainsString(
				'border-radius: var(--data-machine-search-radius, var(--data-machine-border-radius));',
				$this->css_block( $css, $selector ),
				$selector . ' must use the search radius'
			);
		}
	}
}

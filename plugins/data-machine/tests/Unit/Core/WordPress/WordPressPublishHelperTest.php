<?php
/**
 * Tests for WordPressPublishHelper source attribution.
 *
 * @package DataMachine\Tests\Unit\Core\WordPress
 */

namespace DataMachine\Tests\Unit\Core\WordPress;

use DataMachine\Core\WordPress\WordPressPublishHelper;
use WP_UnitTestCase;

/**
 * Source attribution follows the explicit content format.
 */
class WordPressPublishHelperTest extends WP_UnitTestCase {

	/**
	 * Blocks format appends a paragraph block.
	 */
	public function test_appends_block_attribution_for_blocks_format(): void {
		$content = "<!-- wp:paragraph -->\n<p>Content</p>\n<!-- /wp:paragraph -->";

		$result = WordPressPublishHelper::applySourceAttribution(
			$content,
			'https://example.com',
			array(
				'link_handling'  => 'append',
				'content_format' => 'blocks',
			)
		);

		$expected_append = "\n\n<!-- wp:paragraph -->\n<p><strong>Source:</strong> <a href=\"https://example.com\">https://example.com</a></p>\n<!-- /wp:paragraph -->";

		$this->assertSame( $content . $expected_append, $result );
	}

	/**
	 * HTML format appends a paragraph tag.
	 */
	public function test_appends_html_attribution_for_html_format(): void {
		$content = '<p>Content</p>';

		$result = WordPressPublishHelper::applySourceAttribution(
			$content,
			'https://example.com',
			array(
				'link_handling'  => 'append',
				'content_format' => 'html',
			)
		);

		$expected_append = "\n\n<p><strong>Source:</strong> <a href=\"https://example.com\">https://example.com</a></p>";

		$this->assertSame( $content . $expected_append, $result );
	}

	/**
	 * Invalid URLs leave content untouched.
	 */
	public function test_skips_attribution_when_url_is_invalid(): void {
		$content = '<p>Content</p>';

		$result = WordPressPublishHelper::applySourceAttribution(
			$content,
			'not-a-url',
			array( 'link_handling' => 'append' )
		);

		$this->assertSame( $content, $result );
	}
}

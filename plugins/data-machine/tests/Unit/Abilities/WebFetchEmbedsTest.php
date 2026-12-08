<?php
/**
 * Coverage for #4353: web_fetch surfaces iframe/frame embed URLs so agents
 * can follow content that lives in embedded widgets (ticket pages, calendars).
 *
 * @package DataMachine\Tests\Unit\Abilities
 * @see https://github.com/Extra-Chill/data-machine/issues/4353
 */

namespace DataMachine\Tests\Unit\Abilities;

use DataMachine\Abilities\WebFetchAbilities;
use WP_UnitTestCase;

class WebFetchEmbedsTest extends WP_UnitTestCase {

	public function tear_down(): void {
		WebFetchAbilities::$resolver = null;
		WebFetchAbilities::$http_get = null;

		parent::tear_down();
	}

	public function test_extracts_absolute_iframe_src(): void {
		$html = '<html><body><h1>Tickets</h1><iframe class="iframe-class" width="100%" height="1900px" src="https://msb.thundertix.com" frameborder="0"></iframe></body></html>';

		$this->assertSame(
			array( 'https://msb.thundertix.com' ),
			WebFetchAbilities::extract_embeds( $html, 'https://www.marylandstateboychoir.org/tickets' )
		);
	}

	public function test_extracts_frame_and_quoting_variants(): void {
		$html = "<frameset><frame src='https://a.example/one'><frame SRC=https://b.example/two></frameset><IFRAME data-x=\"1\" src=\"https://c.example/three?a=1&amp;b=2\"></IFRAME>";

		$this->assertSame(
			array( 'https://a.example/one', 'https://b.example/two', 'https://c.example/three?a=1&b=2' ),
			WebFetchAbilities::extract_embeds( $html, 'https://host.example/' )
		);
	}

	public function test_resolves_relative_src_against_final_url(): void {
		$html = '<iframe src="/widget/cal"></iframe>'
			. '<iframe src="embed.html"></iframe>'
			. '<iframe src="//cdn.example/frame"></iframe>'
			. '<iframe src="?view=list"></iframe>';

		$this->assertSame(
			array(
				'https://site.example/widget/cal',
				'https://site.example/events/embed.html',
				'https://cdn.example/frame',
				'https://site.example/events/page?view=list',
			),
			WebFetchAbilities::extract_embeds( $html, 'https://site.example/events/page' )
		);
	}

	public function test_deduplicates_and_skips_non_http_sources(): void {
		$html = '<iframe src="https://w.example/x"></iframe>'
			. '<iframe src="https://w.example/x#frag"></iframe>'
			. '<iframe src="/x"></iframe>'
			. '<iframe src="about:blank"></iframe>'
			. '<iframe src="javascript:alert(1)"></iframe>'
			. '<iframe src="data:text/html,hi"></iframe>'
			. '<iframe src=""></iframe>'
			. '<iframe srcdoc="<p>x</p>"></iframe>'
			. '<!-- <iframe src="https://commented.example/"></iframe> -->';

		$this->assertSame(
			array( 'https://w.example/x' ),
			WebFetchAbilities::extract_embeds( $html, 'https://w.example/page' )
		);
	}

	public function test_caps_embed_count(): void {
		$html = '';
		for ( $i = 0; $i < 25; $i++ ) {
			$html .= '<iframe src="https://e.example/' . $i . '"></iframe>';
		}

		$embeds = WebFetchAbilities::extract_embeds( $html, 'https://e.example/' );
		$this->assertCount( WebFetchAbilities::MAX_EMBEDS, $embeds );
		$this->assertSame( 'https://e.example/0', $embeds[0] );
		$this->assertSame( 'https://e.example/9', $embeds[9] );
		$this->assertSame( array(), WebFetchAbilities::extract_embeds( $html, 'https://e.example/', 0 ) );
	}

	public function test_fetch_returns_embeds_resolved_against_final_url(): void {
		WebFetchAbilities::$resolver = static fn() => array( '93.184.216.34' );
		WebFetchAbilities::$http_get = static function ( $url ) {
			if ( 'https://old.example/tickets' === $url ) {
				return array(
					'success'     => false,
					'status_code' => 301,
					'headers'     => array( 'location' => 'https://new.example/shop/tickets' ),
				);
			}
			return array(
				'success'     => true,
				'status_code' => 200,
				'data'        => '<html><head><title>Tickets</title></head><body><p>Buy tickets</p><iframe src="widget"></iframe></body></html>',
			);
		};

		$result = WebFetchAbilities::fetch( 'https://old.example/tickets' );

		$this->assertIsArray( $result );
		$this->assertSame( array( 'https://new.example/shop/widget' ), $result['embeds'] );
		foreach ( array( 'url', 'final_url', 'title', 'content', 'content_length', 'content_truncated', 'fetch_timestamp' ) as $key ) {
			$this->assertArrayHasKey( $key, $result );
		}
	}
}

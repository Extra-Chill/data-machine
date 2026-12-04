<?php
namespace DataMachineSocials\Tests\Unit\Abilities\Instagram;

use DataMachine\Abilities\AuthAbilities;
use DataMachineSocials\Abilities\Instagram\InstagramPostImageAbility;
use DataMachineSocials\Handlers\Instagram\InstagramAuth;
use WP_UnitTestCase;

class InstagramPostImageAbilityTest extends WP_UnitTestCase {
	private const CDN = 'https://scontent-xxc1-1.cdninstagram.com/v/';

	private InstagramAuth $auth;

	/** @var array<int,string> */
	private array $requested = array();

	public function set_up(): void {
		parent::set_up();
		delete_site_option( 'datamachine_auth_data' );
		$this->auth = new InstagramAuth();
		$this->auth->save_account( array(
			'access_token'     => 'test-token',
			'user_id'          => '12345',
			'token_expires_at' => time() + 30 * DAY_IN_SECONDS,
		) );
		AuthAbilities::clearCache();
		add_filter( 'datamachine_auth_providers', function ( $providers ) {
			$providers['instagram'] = $this->auth;
			return $providers;
		} );
		$this->requested = array();
	}

	public function tear_down(): void {
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'datamachine_auth_providers' );
		AuthAbilities::clearCache();
		delete_site_option( 'datamachine_auth_data' );
		parent::tear_down();
	}

	private static function jpeg( int $width, int $height ): string {
		$image = imagecreatetruecolor( $width, $height );
		imagefilledrectangle( $image, 0, 0, $width - 1, $height - 1, imagecolorallocate( $image, 200, 30, 90 ) );
		ob_start();
		imagejpeg( $image, null, 70 );
		imagedestroy( $image );
		return (string) ob_get_clean();
	}

	private function post( string $code, string $type = 'IMAGE', array $extra = array() ): array {
		return array_merge( array(
			'id'            => 'id-' . $code,
			'media_type'    => $type,
			'caption'       => 'Lineup ' . $code,
			'media_url'     => self::CDN . $code . '.jpg',
			'thumbnail_url' => self::CDN . $code . '-thumb.jpg',
			'permalink'     => 'https://www.instagram.com/p/' . $code . '/',
		), $extra );
	}

	/**
	 * Mock Graph pages, CDN downloads, and the public post page.
	 *
	 * @param array<int,array> $pages  Business Discovery media pages.
	 * @param array<string,string> $images URL => bytes.
	 */
	private function mock( array $pages, array $images = array(), string $post_page = '' ): void {
		add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( $pages, $images, $post_page ) {
			$this->requested[] = $url;
			if ( str_starts_with( $url, 'https://graph.facebook.com/' ) ) {
				parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
				$this->assertSame( 'Bearer test-token', $args['headers']['Authorization'] );
				$this->assertStringContainsString( 'business_discovery.username(venue)', $query['fields'] );
				$index = count( array_filter( $this->requested, static fn( $u ) => str_starts_with( $u, 'https://graph.facebook.com/' ) ) ) - 1;
				$this->assertArrayHasKey( $index, $pages, 'Unexpected extra Graph request' );
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => wp_json_encode( array( 'business_discovery' => array( 'media' => $pages[ $index ] ) ) ),
				);
			}
			if ( isset( $images[ $url ] ) ) {
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => $images[ $url ],
				);
			}
			if ( str_starts_with( $url, 'https://www.instagram.com/p/' ) ) {
				return array(
					'response' => array( 'code' => $post_page ? 200 : 404 ),
					'body'     => $post_page,
				);
			}
			$this->fail( 'Unexpected HTTP request: ' . $url );
		}, 10, 3 );
	}

	private function run_ability( array $input ) {
		return ( new InstagramPostImageAbility() )->execute( $input );
	}

	public function test_registered_read_only_with_shared_permission(): void {
		$wrong = array();
		if ( ! wp_has_ability( 'datamachine-socials/instagram-post-image' ) ) {
			add_action( 'doing_it_wrong_run', static function ( $fn, $msg ) use ( &$wrong ) {
				$wrong[] = $fn . ': ' . $msg;
			}, 10, 2 );
			$flag = new \ReflectionProperty( InstagramPostImageAbility::class, 'registered' );
			$flag->setValue( null, false );
			// Register inside the init action, as WordPress requires.
			$GLOBALS['wp_current_filter'][] = 'wp_abilities_api_init';
			try {
				new InstagramPostImageAbility();
			} finally {
				array_pop( $GLOBALS['wp_current_filter'] );
			}
		}
		$ability = wp_has_ability( 'datamachine-socials/instagram-post-image' ) ? wp_get_ability( 'datamachine-socials/instagram-post-image' ) : null;
		$this->assertNotNull( $ability, implode( "\n", $wrong ) );
		$this->assertSame( array( 'url' ), $ability->get_input_schema()['required'] );
		$this->assertTrue( $ability->get_meta()['show_in_rest'] );
		$this->assertTrue( $ability->get_meta()['annotations']['readonly'] );
		$slide_schema = $ability->get_input_schema()['properties']['slide'];
		$this->assertTrue( rest_validate_value_from_schema( 2, $slide_schema, 'slide' ) );
		$this->assertTrue( rest_validate_value_from_schema( 'all', $slide_schema, 'slide' ) );
		$this->assertWPError( rest_validate_value_from_schema( 'some', $slide_schema, 'slide' ) );
		$this->assertWPError( rest_validate_value_from_schema( -1, $slide_schema, 'slide' ) );

		wp_set_current_user( 0 );
		$this->assertFalse( ( new InstagramPostImageAbility() )->checkPermission() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertFalse( ( new InstagramPostImageAbility() )->checkPermission() );
	}

	public function test_parse_input_variants(): void {
		$this->assertSame( array( 'shortcode' => 'DgaQbNiDWRn', 'username' => '' ), InstagramPostImageAbility::parseInput( 'https://www.instagram.com/p/DgaQbNiDWRn/?igsh=abc' ) );
		$this->assertSame( array( 'shortcode' => 'DgaQbNiDWRn', 'username' => 'railbirdfestival' ), InstagramPostImageAbility::parseInput( 'https://www.instagram.com/railbirdfestival/p/DgaQbNiDWRn/' ) );
		$this->assertSame( 'Cabc_-123', InstagramPostImageAbility::parseInput( 'instagram.com/reel/Cabc_-123' )['shortcode'] ?? null );
		$this->assertSame( 'Cabc123', InstagramPostImageAbility::parseInput( 'https://instagram.com/tv/Cabc123/' )['shortcode'] );
		$this->assertSame( 'DgaQbNiDWRn', InstagramPostImageAbility::parseInput( 'DgaQbNiDWRn' )['shortcode'] );
		$this->assertNull( InstagramPostImageAbility::parseInput( 'https://example.com/p/DgaQbNiDWRn/' ) );
		$this->assertNull( InstagramPostImageAbility::parseInput( 'https://www.instagram.com/railbirdfestival/' ) );
	}

	public function test_single_image_returns_image_result(): void {
		$this->mock( array( array( 'data' => array( $this->post( 'AAAAA1' ), $this->post( 'BBBBB2' ) ) ) ), array( self::CDN . 'BBBBB2.jpg' => self::jpeg( 400, 500 ) ) );
		$result = $this->run_ability( array( 'url' => 'https://www.instagram.com/venue/p/BBBBB2/' ) );
		$this->assertIsArray( $result );
		$this->assertSame( 'image', $result['type'] );
		$this->assertSame( 'image/jpeg', $result['mimeType'] );
		$this->assertSame( array( 400, 500 ), array( $result['width'], $result['height'] ) );
		$this->assertNotFalse( imagecreatefromstring( base64_decode( $result['image_base64'], true ) ) );
		$this->assertSame( self::CDN . 'BBBBB2.jpg', $result['url'] );
		$this->assertSame( 0, $result['slide'] );
		$this->assertSame( 1, $result['slide_count'] );
		$this->assertSame( 'Lineup BBBBB2', $result['caption'] );
		$this->assertSame( 'venue', $result['username'] );
		$this->assertStringNotContainsString( 'test-token', wp_json_encode( $result ) );
	}

	public function test_video_uses_thumbnail(): void {
		$this->mock( array( array( 'data' => array( $this->post( 'VIDEO1', 'VIDEO' ) ) ) ), array( self::CDN . 'VIDEO1-thumb.jpg' => self::jpeg( 50, 50 ) ) );
		$result = $this->run_ability( array( 'url' => 'https://www.instagram.com/reel/VIDEO1/', 'username' => '@venue' ) );
		$this->assertSame( self::CDN . 'VIDEO1-thumb.jpg', $result['url'] );
		$this->assertSame( 'VIDEO', $result['media_type'] );
	}

	public function test_carousel_slide_selection_and_paging(): void {
		$carousel = $this->post( 'CAROU1', 'CAROUSEL_ALBUM', array(
			'children' => array(
				'data' => array(
					array( 'media_type' => 'IMAGE', 'media_url' => self::CDN . 's0.jpg' ),
					array( 'media_type' => 'VIDEO', 'media_url' => self::CDN . 's1.mp4', 'thumbnail_url' => self::CDN . 's1-thumb.jpg' ),
					array( 'media_type' => 'IMAGE', 'media_url' => self::CDN . 's2.jpg' ),
				),
			),
		) );
		$pages    = array(
			array(
				'data'   => array( $this->post( 'OTHER1' ) ),
				'paging' => array( 'cursors' => array( 'after' => 'next' ) ),
			),
			array( 'data' => array( $carousel ) ),
		);
		$this->mock( array_merge( $pages, $pages ), array(
			self::CDN . 's2.jpg'       => self::jpeg( 30, 30 ),
			self::CDN . 's1-thumb.jpg' => self::jpeg( 20, 20 ),
		) );
		$result = $this->run_ability( array( 'url' => 'CAROU1', 'username' => 'venue', 'slide' => 2 ) );
		$this->assertSame( self::CDN . 's2.jpg', $result['url'] );
		$this->assertSame( 3, $result['slide_count'] );
		$this->assertSame( 2, $result['slide'] );
		$this->assertStringContainsString( '.after(next)', urldecode( $this->requested[1] ) );

		$video_slide = $this->run_ability( array( 'url' => 'CAROU1', 'username' => 'venue', 'slide' => 1 ) );
		$this->assertSame( self::CDN . 's1-thumb.jpg', $video_slide['url'] );
	}

	public function test_all_slides_returns_every_carousel_child_without_downloading(): void {
		$carousel = $this->post( 'CAROU2', 'CAROUSEL_ALBUM', array(
			'children' => array(
				'data' => array(
					array( 'media_type' => 'IMAGE', 'media_url' => self::CDN . 'a0.jpg', 'width' => 1080, 'height' => 1350 ),
					array( 'media_type' => 'VIDEO', 'media_url' => self::CDN . 'a1.mp4', 'thumbnail_url' => self::CDN . 'a1-thumb.jpg' ),
					array( 'media_type' => 'IMAGE', 'media_url' => self::CDN . 'a2.jpg' ),
				),
			),
		) );
		$this->mock( array( array( 'data' => array( $carousel ) ) ) );
		$result = $this->run_ability( array( 'url' => 'CAROU2', 'username' => 'venue', 'slide' => 'all' ) );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( 3, $result['slide_count'] );
		$this->assertSame( 'Lineup CAROU2', $result['caption'] );
		$this->assertSame( 'CAROUSEL_ALBUM', $result['media_type'] );
		$this->assertArrayNotHasKey( 'image_base64', $result );
		$this->assertSame(
			array(
				array( 'index' => 0, 'url' => self::CDN . 'a0.jpg', 'media_type' => 'IMAGE', 'width' => 1080, 'height' => 1350 ),
				array( 'index' => 1, 'url' => self::CDN . 'a1-thumb.jpg', 'media_type' => 'VIDEO' ),
				array( 'index' => 2, 'url' => self::CDN . 'a2.jpg', 'media_type' => 'IMAGE' ),
			),
			$result['slides']
		);
		// Only the Graph lookup ran; no CDN downloads.
		$this->assertCount( 1, $this->requested );
	}

	public function test_all_slides_single_image_and_video_posts(): void {
		$image = InstagramPostImageAbility::selectAllSlides( $this->post( 'ONE001' ) );
		$this->assertSame( array( array( 'index' => 0, 'url' => self::CDN . 'ONE001.jpg', 'media_type' => 'IMAGE' ) ), $image );

		$video = InstagramPostImageAbility::selectAllSlides( $this->post( 'VID001', 'VIDEO' ) );
		$this->assertSame( self::CDN . 'VID001-thumb.jpg', $video[0]['url'] );

		$empty = InstagramPostImageAbility::selectAllSlides( $this->post( 'EMPTY1', 'CAROUSEL_ALBUM', array( 'children' => array( 'data' => array() ) ) ) );
		$this->assertWPError( $empty );
		$this->assertSame( 'instagram_no_image', $empty->get_error_code() );
	}

	public function test_out_of_range_slide_reports_slide_count(): void {
		$this->mock( array( array( 'data' => array( $this->post( 'AAAAA1' ) ) ) ) );
		$result = $this->run_ability( array( 'url' => 'AAAAA1', 'username' => 'venue', 'slide' => 3 ) );
		$this->assertWPError( $result );
		$this->assertSame( 'invalid_param', $result->get_error_code() );
		$this->assertSame( 1, $result->get_error_data()['slide_count'] );
	}

	public function test_non_cdn_host_is_rejected_without_download(): void {
		$this->mock( array( array( 'data' => array( $this->post( 'EVIL01', 'IMAGE', array( 'media_url' => 'https://evil.example/x.jpg' ) ) ) ) ) );
		$result = $this->run_ability( array( 'url' => 'EVIL01', 'username' => 'venue' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'instagram_image_host', $result->get_error_code() );
		$this->assertNotContains( 'https://evil.example/x.jpg', $this->requested );
		$this->assertFalse( InstagramPostImageAbility::isCdnUrl( 'http://scontent.cdninstagram.com/a.jpg' ) );
		$this->assertFalse( InstagramPostImageAbility::isCdnUrl( 'https://cdninstagram.com.evil.example/a.jpg' ) );
		$this->assertTrue( InstagramPostImageAbility::isCdnUrl( 'https://scontent.xx.fbcdn.net/a.jpg' ) );
	}

	public function test_post_not_found(): void {
		$this->mock( array( array( 'data' => array( $this->post( 'AAAAA1' ) ) ) ) );
		$result = $this->run_ability( array( 'url' => 'MISSING1', 'username' => 'venue' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'instagram_post_not_found', $result->get_error_code() );
	}

	public function test_paging_is_capped(): void {
		$page = array(
			'data'   => array( $this->post( 'AAAAA1' ) ),
			'paging' => array( 'cursors' => array( 'after' => 'c' ) ),
		);
		$pages = array();
		for ( $i = 0; $i < InstagramPostImageAbility::MAX_PAGES; $i++ ) {
			$page['paging']['cursors']['after'] = 'c' . $i;
			$pages[]                            = $page;
		}
		$this->mock( $pages );
		$result = $this->run_ability( array( 'url' => 'MISSING1', 'username' => 'venue' ) );
		$this->assertSame( 'instagram_post_not_found', $result->get_error_code() );
		$this->assertCount( InstagramPostImageAbility::MAX_PAGES, $this->requested );
	}

	public function test_owner_resolved_from_public_post_page(): void {
		$html = '<meta name="twitter:title" content="Venue (&#064;venue) &#x2022; Instagram photo" />'
			. '<meta property="og:url" content="https://www.instagram.com/venue/p/PAGE01/" />';
		$this->mock( array( array( 'data' => array( $this->post( 'PAGE01' ) ) ) ), array( self::CDN . 'PAGE01.jpg' => self::jpeg( 10, 10 ) ), $html );
		$result = $this->run_ability( array( 'url' => 'https://www.instagram.com/p/PAGE01/' ) );
		$this->assertSame( 'venue', $result['username'] );
	}

	public function test_unresolvable_owner_asks_for_username(): void {
		$this->mock( array() );
		$result = $this->run_ability( array( 'url' => 'https://www.instagram.com/p/NOPAGE1/' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'instagram_owner_unknown', $result->get_error_code() );
		$this->assertWPError( $this->run_ability( array( 'url' => 'https://example.com/nope' ) ) );
	}

	public function test_large_image_is_downscaled_to_max_edge(): void {
		$this->mock( array( array( 'data' => array( $this->post( 'BIGIMG' ) ) ) ), array( self::CDN . 'BIGIMG.jpg' => self::jpeg( 2416, 3008 ) ) );
		$result = $this->run_ability( array( 'url' => 'BIGIMG', 'username' => 'venue' ) );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( InstagramPostImageAbility::MAX_EDGE, max( $result['width'], $result['height'] ) );
		$size = getimagesizefromstring( base64_decode( $result['image_base64'], true ) );
		$this->assertSame( array( $result['width'], $result['height'] ), array( $size[0], $size[1] ) );
	}

	public function test_non_image_download_is_rejected(): void {
		$this->mock( array( array( 'data' => array( $this->post( 'NOTIMG' ) ) ) ), array( self::CDN . 'NOTIMG.jpg' => '<html>nope</html>' ) );
		$result = $this->run_ability( array( 'url' => 'NOTIMG', 'username' => 'venue' ) );
		$this->assertSame( 'instagram_image_process', $result->get_error_code() );
	}
}

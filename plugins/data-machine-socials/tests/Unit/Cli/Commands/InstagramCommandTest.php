<?php
/**
 * Instagram CLI dispatch and command synopsis regression tests.
 *
 * @package DataMachineSocials\Tests\Unit\Cli\Commands
 */

namespace DataMachineSocials\Tests\Unit\Cli\Commands;

use DataMachineSocials\Cli\Commands\InstagramCommand;
use WP_UnitTestCase;

class InstagramCommandTest extends WP_UnitTestCase {

	public function test_keyword_dm_enable_passes_destination_url_to_ability(): void {
		$media_id    = '18125124394961514';
		$destination = 'https://example.com/story';
		$previous_id = get_current_user_id();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$inspect_input = function ( $ability_name, $input ) use ( $media_id, $destination ) {
			$this->assertSame( 'datamachine/instagram-keyword-dm-enable', $ability_name );
			$this->assertSame(
				array(
					'media_id'        => $media_id,
					'destination_url' => $destination,
					'keywords'        => 'GUIDE',
					'template'        => 'Read it: {url}',
				),
				$input
			);
			// Stop after inspecting the dispatch, before any writes or WP-CLI output.
			throw new \RuntimeException( 'Captured keyword DM enable input.' );
		};
		add_action( 'wp_before_execute_ability', $inspect_input, 10, 2 );

		try {
			$this->expectException( \RuntimeException::class );
			$this->expectExceptionMessage( 'Captured keyword DM enable input.' );
			( new InstagramCommand() )->keyword_dm(
				array( 'enable' ),
				array(
					'media-id'        => $media_id,
					'destination-url' => $destination,
					'keyword'         => 'GUIDE',
					'template'        => 'Read it: {url}',
				)
			);
		} finally {
			remove_action( 'wp_before_execute_ability', $inspect_input, 10 );
			wp_set_current_user( $previous_id );
		}
	}

	public function test_multi_word_subcommands_have_hyphenated_names_and_underscore_aliases(): void {
		$methods = array( 'account_insights', 'edit_caption', 'keyword_dm', 'private_reply', 'publish_reel', 'publish_story', 'reply_comment' );
		foreach ( $methods as $name ) {
			$method = new \ReflectionMethod( InstagramCommand::class, $name );
			$doc    = $method->getDocComment();
			$this->assertStringContainsString( '@subcommand ' . str_replace( '_', '-', $name ), $doc );
			$this->assertStringContainsString( '@alias ' . $name, $doc );
		}
	}

	public function test_command_docblocks_do_not_declare_wp_cli_global_options(): void {
		$files = glob( dirname( __DIR__, 4 ) . '/inc/Cli/Commands/*Command.php' );
		$this->assertNotEmpty( $files );
		foreach ( $files as $file ) {
			foreach ( token_get_all( file_get_contents( $file ) ) as $token ) {
				if ( is_array( $token ) && T_DOC_COMMENT === $token[0] ) {
					$this->assertDoesNotMatchRegularExpression(
						'/^\h*\*\h+\[?--(?:url|path|user|skip-plugins|skip-themes|http|ssh|require|exec|context)(?=[=\]\s])/m',
						$token[1],
						basename( $file ) . ' declares a reserved WP-CLI option.'
					);
				}
			}
		}
	}

	public function test_publish_image_synopsis_is_repeatable(): void {
		$method = new \ReflectionMethod( InstagramCommand::class, 'publish' );
		$this->assertStringContainsString( '[--image=<url>...]', $method->getDocComment() );
	}

	public function test_all_publish_media_flags_documented_as_repeatable_have_ellipsis(): void {
		$files = glob( dirname( __DIR__, 4 ) . '/inc/Cli/Commands/*Command.php' );
		$this->assertNotEmpty( $files );
		$audited = 0;
		// Tokenize rather than load every platform command and its dependencies.
		foreach ( $files as $file ) {
			$doc         = '';
			$is_function = false;
			foreach ( token_get_all( file_get_contents( $file ) ) as $token ) {
				if ( ! is_array( $token ) ) {
					continue;
				}
				if ( T_DOC_COMMENT === $token[0] ) {
					$doc = $token[1];
				}
				if ( T_FUNCTION === $token[0] ) {
					$is_function = true;
				} elseif ( $is_function && T_STRING === $token[0] ) {
					$is_function = false;
					if ( ! str_starts_with( $token[1], 'publish' ) ) {
						continue;
					}
					preg_match_all( '/\[--(?:image|video|media)[\w-]*=<[^>]+>([^\]]*)\]\s*\*\s*:\s*([^\n]+)/', $doc, $flags, PREG_SET_ORDER );
					foreach ( $flags as $flag ) {
						if ( preg_match( '/repeat|multiple times/i', $flag[2] ) ) {
							++$audited;
							$this->assertSame( '...', $flag[1], basename( $file ) . '::' . $token[1] . ' repeatable media flag needs an ellipsis: ' . $flag[0] );
						}
					}
				}
			}
		}
		$this->assertGreaterThan( 0, $audited, 'The audit must discover repeatable publish media flags.' );
	}
}

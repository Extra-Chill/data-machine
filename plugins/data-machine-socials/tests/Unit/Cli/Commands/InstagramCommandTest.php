<?php
/**
 * Instagram CLI command regression tests.
 *
 * @package DataMachineSocials\Tests\Unit\Cli\Commands
 */

namespace DataMachineSocials\Tests\Unit\Cli\Commands;

use DataMachineSocials\Cli\Commands\InstagramCommand;
use ReflectionClass;
use ReflectionMethod;
use WP_UnitTestCase;

class InstagramCommandTest extends WP_UnitTestCase {

	public function test_documented_subcommands_resolve_to_public_methods(): void {
		$class    = new ReflectionClass( InstagramCommand::class );
		$examples = array( 'InstagramCommand' => (string) $class->getDocComment() );
		$commands = array();

		// Mirror WP-CLI's method-name fallback without requiring WP-CLI in PHPUnit.
		foreach ( $class->getMethods( ReflectionMethod::IS_PUBLIC ) as $method ) {
			$name = $method->getName();
			if ( $method->isStatic() || str_starts_with( $name, '__' ) ) {
				continue;
			}

			$doc = (string) $method->getDocComment();
			preg_match( '/^\h*\*\h*@subcommand\h+([a-z0-9_-]+)/m', $doc, $tag );
			$command = $tag[1] ?? $name;
			$this->assertArrayNotHasKey( $command, $commands );
			$commands[ $command ] = $name;
			$examples[ 'InstagramCommand::' . $name ] = $doc;
		}

		foreach ( glob( dirname( __DIR__, 4 ) . '/docs/handlers/*.md' ) as $file ) {
			$examples[ basename( $file ) ] = file_get_contents( $file );
		}

		$audited = 0;
		foreach ( $examples as $source => $text ) {
			// Only the first token is a WP-CLI subcommand; e.g. `settings` is a keyword-dm argument.
			preg_match_all( '/\bwp\h+datamachine-socials\h+instagram\h+([a-z0-9_-]+)/', $text, $matches );
			foreach ( $matches[1] as $command ) {
				$this->assertArrayHasKey( $command, $commands, "$source documents an unregistered Instagram subcommand: $command" );
				++$audited;
			}
		}

		$this->assertGreaterThan( 0, $audited );
	}

	public function test_multiword_subcommands_keep_underscore_aliases(): void {
		$class = new ReflectionClass( InstagramCommand::class );
		foreach ( $class->getMethods( ReflectionMethod::IS_PUBLIC ) as $method ) {
			$name = $method->getName();
			if ( $method->isStatic() || str_starts_with( $name, '__' ) || ! str_contains( $name, '_' ) ) {
				continue;
			}

			$doc = (string) $method->getDocComment();
			preg_match( '/^\h*\*\h*@subcommand\h+([a-z0-9_-]+)/m', $doc, $subcommand );
			preg_match( '/^\h*\*\h*@alias\h+([a-z0-9_-]+)/m', $doc, $alias );
			$this->assertSame( str_replace( '_', '-', $name ), $subcommand[1] ?? null, "Canonical name for $name" );
			$this->assertSame( $name, $alias[1] ?? null, "Legacy alias for $name" );
			// WP-CLI stops reading the help text at the first tag.
			$this->assertDoesNotMatchRegularExpression( '/^\h*\*\h*@(subcommand|alias)\b[\s\S]*^\h*\*\h*## (OPTIONS|EXAMPLES)\b/m', $doc, "Keep help sections before tags for $name" );
		}
	}

	public function test_publish_image_synopsis_is_repeatable(): void {
		$method = new ReflectionMethod( InstagramCommand::class, 'publish' );
		$this->assertStringContainsString( '[--image=<url>...]', $method->getDocComment() );
	}

	public function test_all_publish_media_flags_documented_as_repeatable_have_ellipsis(): void {
		$files = glob( dirname( __DIR__, 4 ) . '/inc/Cli/Commands/*Command.php' );
		$this->assertNotEmpty( $files );
		$audited = 0;
		// Tokenize rather than load every platform command and its dependencies.
		foreach ( $files as $file ) {
			$doc = '';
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

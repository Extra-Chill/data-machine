<?php
/**
 * Subcommand naming regression tests (#4254).
 *
 * WP-CLI derives subcommand names from method names, so methods suffixed
 * with `_` to dodge PHP reserved words (e.g. `list_`) must declare an
 * explicit `@subcommand` tag or they register as `list_`.
 *
 * @package DataMachineSocials\Tests\Unit\Cli\Commands
 */

namespace DataMachineSocials\Tests\Unit\Cli\Commands;

use WP_UnitTestCase;

class SubcommandNameTest extends WP_UnitTestCase {

	public function test_underscore_suffixed_public_methods_declare_subcommand(): void {
		$files = glob( dirname( __DIR__, 4 ) . '/inc/Cli/Commands/*.php' );
		$this->assertNotEmpty( $files );
		$audited = 0;

		foreach ( $files as $file ) {
			$doc       = '';
			$is_public = false;
			$expect    = false;
			foreach ( token_get_all( file_get_contents( $file ) ) as $token ) {
				if ( ! is_array( $token ) ) {
					$doc       = '';
					$is_public = false;
					continue;
				}
				switch ( $token[0] ) {
					case T_DOC_COMMENT:
						$doc       = $token[1];
						$is_public = false;
						break;
					case T_PUBLIC:
						$is_public = true;
						break;
					case T_FUNCTION:
						$expect = $is_public;
						break;
					case T_STRING:
						if ( $expect ) {
							$name = $token[1];
							if ( '_' === substr( $name, -1 ) ) {
								++$audited;
								$this->assertMatchesRegularExpression(
									'/@subcommand\s+\S+/',
									$doc,
									sprintf( '%s::%s() must declare @subcommand.', basename( $file ), $name )
								);
							}
						}
						$expect    = false;
						$doc       = '';
						$is_public = false;
						break;
					case T_WHITESPACE:
					case T_COMMENT:
					case T_STATIC:
					case T_FINAL:
					case T_ABSTRACT:
						break;
					default:
						$expect    = false;
						$is_public = false;
				}
			}
		}

		$this->assertGreaterThan( 0, $audited );
	}
}

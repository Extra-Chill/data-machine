<?php
/**
 * Verify checkbox settings accept typed JSON values and form strings.
 *
 * Run with: php tests/settings-handler-checkbox-smoke.php
 *
 * @package DataMachine\Tests
 */

namespace DataMachine\Tests;

use DataMachine\Core\Steps\Settings\SettingsHandler;

define( 'ABSPATH', __DIR__ . '/' );
require_once dirname( __DIR__ ) . '/inc/Core/Steps/Settings/SettingsHandler.php';

$handler = new class() extends SettingsHandler {
	public static function get_fields(): array {
		return array( 'enabled' => array( 'type' => 'checkbox' ) );
	}
};

$cases = array(
	'boolean true'  => array( array( 'enabled' => true ), true ),
	'boolean false' => array( array( 'enabled' => false ), false ),
	'integer 1'     => array( array( 'enabled' => 1 ), true ),
	'integer 0'     => array( array( 'enabled' => 0 ), false ),
	'string 1'      => array( array( 'enabled' => '1' ), true ),
	'string 0'      => array( array( 'enabled' => '0' ), false ),
	'string true'   => array( array( 'enabled' => 'true' ), true ),
	'string on'     => array( array( 'enabled' => 'on' ), true ),
	'string yes'    => array( array( 'enabled' => 'yes' ), true ),
	'string false'  => array( array( 'enabled' => 'false' ), false ),
	'invalid value' => array( array( 'enabled' => 'invalid' ), false ),
	'missing field' => array( array(), false ),
);

foreach ( $cases as $label => list( $raw_settings, $expected ) ) {
	if ( array( 'enabled' => $expected ) !== $handler::sanitize( $raw_settings ) ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Standalone CLI test with fixed case labels.
		throw new \RuntimeException( "Unexpected sanitized checkbox value for {$label}." );
	}
}

echo 'PASS: Checkbox sanitization (' . count( $cases ) . " cases).\n";

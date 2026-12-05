<?php
/**
 * Minimal network-option and filesystem stubs for pure-PHP smokes that resolve
 * Data Machine's private root (DirectoryManager::get_private_base_directory()).
 */

$GLOBALS['datamachine_smoke_site_options'] = $GLOBALS['datamachine_smoke_site_options'] ?? array();

if ( ! function_exists( 'get_site_option' ) ) {
	function get_site_option( $option, $default_value = false ) {
		return $GLOBALS['datamachine_smoke_site_options'][ $option ] ?? $default_value;
	}
}

if ( ! function_exists( 'add_site_option' ) ) {
	function add_site_option( $option, $value ) {
		if ( array_key_exists( $option, $GLOBALS['datamachine_smoke_site_options'] ) ) {
			return false;
		}
		$GLOBALS['datamachine_smoke_site_options'][ $option ] = $value;
		return true;
	}
}

if ( ! function_exists( 'update_site_option' ) ) {
	function update_site_option( $option, $value ) {
		$GLOBALS['datamachine_smoke_site_options'][ $option ] = $value;
		return true;
	}
}

if ( ! function_exists( 'wp_mkdir_p' ) ) {
	function wp_mkdir_p( $target ) {
		return is_dir( $target ) || mkdir( $target, 0777, true );
	}
}

if ( ! function_exists( 'is_multisite' ) ) {
	function is_multisite() {
		return false;
	}
}

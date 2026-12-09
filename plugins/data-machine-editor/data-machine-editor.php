<?php
/**
 * Plugin Name:       Data Machine Editor
 * Plugin URI:        https://github.com/Extra-Chill/data-machine
 * Description:       Review Data Machine content changes in the block editor: staged edits show as inline diffs the user accepts or rejects.
 * Version:           0.3.11
 * Author:            Chris Huber
 * Author URI:        https://chubes.net
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       data-machine-editor
 * Requires Plugins:  data-machine
 * Requires PHP:      8.2
 * Requires at least: 6.9
 */

defined( 'ABSPATH' ) || exit;

define( 'DATAMACHINE_EDITOR_VERSION', '0.3.11' );
define( 'DATAMACHINE_EDITOR_PATH', plugin_dir_path( __FILE__ ) );
define( 'DATAMACHINE_EDITOR_URL', plugin_dir_url( __FILE__ ) );

add_action( 'init', 'datamachine_editor_register_block' );
add_action( 'enqueue_block_editor_assets', 'datamachine_editor_enqueue_show_diff' );

/**
 * Registers the datamachine/diff block and its editor assets.
 */
function datamachine_editor_register_block(): void {
	$asset_file = DATAMACHINE_EDITOR_PATH . 'build/diff-block.asset.php';
	if ( ! file_exists( $asset_file ) ) {
		return;
	}
	$asset = require $asset_file;

	wp_register_script( 'datamachine-diff-block', DATAMACHINE_EDITOR_URL . 'build/diff-block.js', $asset['dependencies'], $asset['version'], true );
	wp_register_style( 'datamachine-diff-block', DATAMACHINE_EDITOR_URL . 'build/style-diff-block.css', array(), $asset['version'] );
	register_block_type( DATAMACHINE_EDITOR_PATH . 'inc/Blocks/Diff' );
}

/**
 * Loads datamachine/show-diff, a client-side ability (@wordpress/abilities), in the block editor.
 */
function datamachine_editor_enqueue_show_diff(): void {
	wp_enqueue_script_module(
		'datamachine-editor-show-diff',
		DATAMACHINE_EDITOR_URL . 'assets/show-diff-ability.js',
		array( array( 'id' => '@wordpress/abilities' ) ),
		DATAMACHINE_EDITOR_VERSION
	);
}

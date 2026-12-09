<?php
/**
 * Plugin Name:       Data Machine Editor
 * Plugin URI:        https://github.com/Extra-Chill/data-machine-editor
 * Description:       Editor integration extension for Data Machine. Inline diff visualization, accept/reject review workflow, and Gutenberg editor tools for AI-powered content editing.
 * Version:           0.3.10
 * Author:            Chris Huber
 * Author URI:        https://chubes.net
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       data-machine-editor
 * Domain Path:       /languages
 * Requires Plugins:  data-machine
 * Requires PHP:      8.2
 * Requires at least: 6.5
 */

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Plugin constants.
 */
define( 'DATAMACHINE_EDITOR_VERSION', '0.3.10' );
define( 'DATAMACHINE_EDITOR_PATH', plugin_dir_path( __FILE__ ) );
define( 'DATAMACHINE_EDITOR_URL', plugin_dir_url( __FILE__ ) );

/**
 * PSR-4 autoloader.
 */
if ( file_exists( __DIR__ . '/vendor/autoload.php' ) ) {
	require_once __DIR__ . '/vendor/autoload.php';
}

/**
 * Bootstrap the plugin at plugins_loaded priority 20 (after DM core).
 */
add_action( 'plugins_loaded', function () {

	// Guard: Data Machine core must be active.
	if ( ! class_exists( 'DataMachine\Abilities\PermissionHelper' ) ) {
		add_action( 'admin_notices', function () {
			echo '<div class="notice notice-error"><p>';
			echo '<strong>Data Machine Editor</strong> requires the <strong>Data Machine</strong> plugin to be active.';
			echo '</p></div>';
		} );
		return;
	}

	// Register editor execution mode.
	add_action( 'datamachine_agent_modes', function () {
		\DataMachine\Engine\AI\AgentModeRegistry::register( 'editor', 40, array(
			'label'       => __( 'Editor Agent', 'data-machine-editor' ),
			'description' => __( 'Content editing in the Gutenberg block editor. Inline diff visualization with accept/reject workflow.', 'data-machine-editor' ),
		) );
	} );

	// Register editor mode guidance via directive filter.
	add_filter( 'datamachine_agent_mode_editor', 'datamachine_editor_mode_guidance', 10, 2 );

	// Register the diff block (and its editor asset handles) on init.
	add_action( 'init', 'datamachine_editor_register_blocks' );

	// Enqueue editor assets in the block editor context.
	add_action( 'enqueue_block_editor_assets', 'datamachine_editor_enqueue_assets' );

	// Give the editor chat (Agents Manager) the datamachine/show-diff tool.
	add_filter( 'agents_manager_agent_providers', 'datamachine_editor_agents_manager_provider' );
}, 20 );

/**
 * Adds the module that gives Agents Manager's chat the datamachine/show-diff tool.
 *
 * @param string[] $providers Provider module URLs.
 * @return string[]
 */
function datamachine_editor_agents_manager_provider( $providers ): array {
	$providers   = is_array( $providers ) ? $providers : array();
	$providers[] = add_query_arg( 'ver', DATAMACHINE_EDITOR_VERSION, DATAMACHINE_EDITOR_URL . 'assets/agents-manager-provider.js' );
	return $providers;
}

/**
 * Provide editor mode guidance via the datamachine_agent_mode_editor filter.
 *
 * Returns the full guidance string for the editor execution mode.
 * This replaces the former contexts/editor.md scaffolded file approach.
 *
 * @since 0.4.0
 *
 * @param string $content Current guidance text (empty for editor since no built-in default).
 * @param array  $payload Full request payload.
 * @return string Editor mode guidance.
 */
function datamachine_editor_mode_guidance( string $content, array $payload ): string {
	return <<<'MD'
# Editor Context

This context is active when you are editing post content through the Gutenberg block editor. You have tools for surgical block-level edits with inline diff visualization.

## Diff Workflow

When editing content, changes are presented as inline diffs using `<ins>` (additions) and `<del>` (removals) tags inside `datamachine/diff` blocks. The user reviews each change and accepts or rejects it individually.

Three diff modes are available:
- **edit** — Surgical text replacement within an existing block. Shows word-level changes.
- **write** — Full block replacement. Shows the complete before/after with word-level diff.
- **insert** — New content added between existing blocks. Shows the addition only.

## Review Protocol

- Present changes as diffs — never silently modify content.
- Each diff block can be accepted or rejected independently.
- When all diffs in a tool call are resolved, chat continuation fires automatically.
- Bulk accept/reject is available for batching multiple changes.

## Content Editing Principles

- Preserve the author's voice — suggest improvements, don't rewrite.
- Focus on clarity, grammar, and factual accuracy.
- When restructuring, explain why in the diff context.
- Never remove content without a clear reason.
MD;
}

/**
 * Register Gutenberg blocks.
 *
 * The diff block's editorScript/editorStyle handles (declared in block.json)
 * are registered here, at init, so they exist for register_block_type() in
 * every context the block metadata claims. Enqueueing happens separately on
 * the block editor hook. The diff block has no frontend output (save returns
 * null), so it declares no frontend `style` handle.
 */
function datamachine_editor_register_blocks(): void {
	datamachine_editor_register_block_assets();
	register_block_type( DATAMACHINE_EDITOR_PATH . 'inc/Blocks/Diff' );
}

/**
 * Register the diff block's editor asset handles.
 *
 * Registration (not just enqueue) guarantees the handle names referenced by
 * block.json are known to WordPress when register_block_type() reads the
 * metadata on init, rather than relying on a separate editor-only hook.
 */
function datamachine_editor_register_block_assets(): void {
	$diff_asset_file = DATAMACHINE_EDITOR_PATH . 'build/diff-block.asset.php';
	if ( ! file_exists( $diff_asset_file ) ) {
		return;
	}

	$asset = require $diff_asset_file;

	wp_register_script(
		'datamachine-diff-block',
		DATAMACHINE_EDITOR_URL . 'build/diff-block.js',
		$asset['dependencies'],
		$asset['version'],
		true
	);

	wp_register_style(
		'datamachine-diff-block',
		DATAMACHINE_EDITOR_URL . 'build/style-diff-block.css',
		array(),
		$asset['version']
	);
}

/**
 * Enqueue editor scripts and styles.
 */
function datamachine_editor_enqueue_assets(): void {
	// Diff block assets (handles registered at init in
	// datamachine_editor_register_block_assets()).
	if ( wp_script_is( 'datamachine-diff-block', 'registered' ) ) {
		wp_enqueue_script( 'datamachine-diff-block' );
	}
	if ( wp_style_is( 'datamachine-diff-block', 'registered' ) ) {
		wp_enqueue_style( 'datamachine-diff-block' );
	}

	// Editor chat sidebar assets.
	$sidebar_asset_file = DATAMACHINE_EDITOR_PATH . 'build/editor-sidebar.asset.php';
	if ( file_exists( $sidebar_asset_file ) ) {
		$sidebar_asset = require $sidebar_asset_file;

		wp_enqueue_script(
			'datamachine-editor-sidebar',
			DATAMACHINE_EDITOR_URL . 'build/editor-sidebar.js',
			$sidebar_asset['dependencies'],
			$sidebar_asset['version'],
			true
		);

		wp_enqueue_style(
			'datamachine-editor-sidebar',
			DATAMACHINE_EDITOR_URL . 'build/editor-sidebar.css',
			array(),
			$sidebar_asset['version']
		);
	}
}

<?php
/**
 * Approval for tools discovered from the site's abilities, not registered tools.
 *
 * @package DataMachine\Engine\AI\Tools
 */

namespace DataMachine\Engine\AI\Tools;

use AgentsAPI\AI\Tools\WP_Agent_Tool_Parameters;
use DataMachine\Engine\AI\Actions\PendingActionHandler;

defined( 'ABSPATH' ) || exit;

final class SiteAbilityToolPolicy {

	public const KIND = 'datamachine_site_ability';

	public static function register(): void {
		add_filter( 'wp_agent_pending_action_handlers', array( self::class, 'handlers' ) );
	}

	/** Keep the handler registered even if the ability disappears after staging. */
	public static function handlers( array $handlers ): array {
		$handlers[ self::KIND ] = new PendingActionHandler( array( self::class, 'apply' ) );
		return $handlers;
	}

	/** Add policy to a declaration made by siteAbilities(), and nowhere else. */
	public static function declaration( array $tool ): array {
		if ( empty( $tool ) ) {
			return $tool;
		}
		return $tool + array(
			'action_policy'        => true === ( $tool['annotations']['readonly'] ?? null ) ? 'direct' : 'preview',
			'action_kind'          => self::KIND,
			'build_action_summary' => array( self::class, 'summary' ),
			'build_action_preview' => array( self::class, 'preview' ),
		);
	}

	/** The target comes from the declaration; caller parameters are only ability input. */
	public static function applyInput( array $parameters, array $tool ): array {
		return array(
			'ability' => $tool['execution_ability'],
			'input'   => $parameters,
		);
	}

	/** Replay the receipt's input through WordPress, including the approver's permissions. */
	public static function apply( array $stored ): mixed {
		$name    = $stored['ability'];
		$ability = wp_has_ability( $name ) ? wp_get_ability( $name ) : null;
		if ( ! $ability ) {
			return new \WP_Error( 'datamachine_site_ability_missing', sprintf( 'The ability "%s" is no longer registered.', $name ) );
		}
		$input = $stored['input'];
		return $ability->execute( array() === $input && array() === $ability->get_input_schema() ? null : $input );
	}

	/** Omit marked parameters from both the preview and the summary. */
	public static function preview( array $input, array $tool ): array {
		$paths    = WP_Agent_Tool_Parameters::sensitiveParameterPaths( $tool );
		$redacted = array_diff_key( WP_Agent_Tool_Parameters::redactedParameters( $input, $tool ), $paths );
		return array_replace( array_intersect_key( $input, $redacted ), $redacted );
	}

	public static function summary( array $input, array $tool ): string {
		$settings = array();
		foreach ( self::preview( $input, $tool ) as $key => $value ) {
			if ( ! is_scalar( $value ) ) {
				continue;
			}
			$text       = is_bool( $value ) ? ( $value ? 'true' : 'false' ) : wp_trim_words( (string) $value, 12, '…' );
			$settings[] = $key . ' ' . wp_html_excerpt( $text, 80, '…' );
		}
		return $tool['label'] . ( $settings ? ': ' . wp_html_excerpt( implode( ', ', $settings ), 300, '…' ) : '' );
	}
}

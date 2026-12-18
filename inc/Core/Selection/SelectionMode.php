<?php
/**
 * SelectionMode — Three-mode selection pattern utility.
 *
 * Standardizes the skip / AI-decides / pre-selected pattern used across
 * handlers. Provides mode detection, settings field helpers, and sanitization.
 *
 * Usage:
 *   SelectionMode::detect( $value )          → SKIP | AI_DECIDES | PRE_SELECTED
 *   SelectionMode::isSkip( $value )          → bool
 *   SelectionMode::isAiDecides( $value )     → bool
 *   SelectionMode::isPreSelected( $value )   → bool
 *   SelectionMode::buildOptions(...)          → settings field options array
 *   SelectionMode::sanitize(...)             → sanitized value
 *
 * @package DataMachine\Core\Selection
 * @since 0.33.0
 */

namespace DataMachine\Core\Selection;

defined( 'ABSPATH' ) || exit;

class SelectionMode {

	/**
	 * Mode constants.
	 */
	const SKIP         = 'skip';
	const AI_DECIDES   = 'ai_decides';
	const PRE_SELECTED = 'pre_selected';

	/**
	 * Reserved mode values that are not pre-selected values.
	 *
	 * @var array
	 */
	const RESERVED_MODES = array( 'skip', 'ai_decides' );

	/**
	 * Detect the selection mode from a raw value.
	 *
	 * @param mixed $value The selection value from handler config.
	 * @return string One of SKIP, AI_DECIDES, or PRE_SELECTED.
	 */
	public static function detect( $value ): string {
		if ( empty( $value ) || self::SKIP === $value ) {
			return self::SKIP;
		}

		if ( self::AI_DECIDES === $value ) {
			return self::AI_DECIDES;
		}

		return self::PRE_SELECTED;
	}

	/**
	 * Check if the value means "skip this selection entirely".
	 *
	 * @param mixed $value Selection value.
	 * @return bool
	 */
	public static function isSkip( $value ): bool {
		return self::SKIP === self::detect( $value );
	}

	/**
	 * Check if the value means "let AI decide at runtime".
	 *
	 * @param mixed $value Selection value.
	 * @return bool
	 */
	public static function isAiDecides( $value ): bool {
		return self::AI_DECIDES === self::detect( $value );
	}

	/**
	 * Check if the value is a pre-selected concrete value.
	 *
	 * @param mixed $value Selection value.
	 * @return bool
	 */
	public static function isPreSelected( $value ): bool {
		return self::PRE_SELECTED === self::detect( $value );
	}

	/**
	 * Build a settings field options array with standard mode options
	 * followed by a separator and domain-specific options.
	 *
	 * @param array $mode_options  Mode options (e.g., ['skip' => 'Skip', 'ai_decides' => 'AI Decides']).
	 * @param array $value_options Domain-specific pre-select options (e.g., term_id => term_name).
	 * @return array Combined options array for a select field.
	 */
	public static function buildOptions( array $mode_options, array $value_options = array() ): array {
		$options = $mode_options;

		if ( ! empty( $value_options ) ) {
			$options['separator'] = '──────────';
			$options              = $options + $value_options;
		}

		return $options;
	}

	/**
	 * Sanitize a selection value.
	 *
	 * If the value is a reserved mode (skip/ai_decides), returns it directly.
	 * Otherwise, validates the value as a pre-selected option using the
	 * provided callback. Falls back to the default value on invalid input.
	 *
	 * @param mixed    $value             Raw value to sanitize.
	 * @param callable $validate_callback Callback to validate pre-selected values.
	 *                                    Receives the raw value, returns sanitized value or null.
	 * @param string   $default           Default value if validation fails (default: 'skip').
	 * @return mixed Sanitized value.
	 */
	public static function sanitize( $value, callable $validate_callback, string $default_value = 'skip' ) {
		// Reserved modes pass through directly.
		if ( in_array( $value, self::RESERVED_MODES, true ) ) {
			return $value;
		}

		// Empty values fall back to default.
		if ( empty( $value ) ) {
			return $default_value;
		}

		// Validate the pre-selected value via callback.
		$validated = $validate_callback( $value );

		return null !== $validated ? $validated : $default_value;
	}
}

<?php
/**
 * Comment-keyword DM settings.
 *
 * Site defaults live in one option; per-post overrides live in one post meta
 * entry on the WordPress post the Instagram media was published from. The
 * effective settings for a post are the defaults with the non-empty per-post
 * overrides layered on top.
 *
 * Keyword DMs are opt-in: the site default `enabled` is always false and
 * cannot be turned on site-wide. A media item sends only when its media-keyed
 * config (MediaKeywordDmConfig) or its post's override enables it. Site
 * keywords, template and public reply settings are fallbacks for configs
 * that omit them.
 *
 * DM text is always a fixed, operator-set template. Supported placeholders:
 * `{url}` (destination link) and `{title}` (post title, optional).
 *
 * @package    DataMachineSocials
 * @subpackage KeywordDm
 */

namespace DataMachineSocials\KeywordDm;

defined( 'ABSPATH' ) || exit;

final class KeywordDmSettings {

	/** Site-wide defaults option. */
	public const OPTION = 'datamachine_socials_keyword_dm_settings';

	/** Per-post override meta key. */
	public const POST_META_KEY = '_datamachine_keyword_dm';

	/** Default keyword. */
	public const DEFAULT_KEYWORD = 'LINK';

	/** Placeholder DM wording; operators are expected to replace it. */
	public const DEFAULT_TEMPLATE = 'Here is the link you asked for: {url}';

	/** Placeholder public reply wording (public reply is off by default). */
	public const DEFAULT_PUBLIC_REPLY_TEXT = 'Sent! Check your DMs.';

	/** Polling interval bounds, in minutes. */
	public const DEFAULT_POLL_INTERVAL = 15;
	public const MIN_POLL_INTERVAL     = 5;

	/**
	 * Built-in defaults.
	 *
	 * @return array{enabled: bool, keywords: string[], template: string, public_reply: bool, public_reply_text: string, poll_enabled: bool, poll_interval: int, poll_media_limit: int}
	 */
	public static function builtin_defaults(): array {
		return array(
			'enabled'           => false,
			'keywords'          => array( self::DEFAULT_KEYWORD ),
			'template'          => self::DEFAULT_TEMPLATE,
			'public_reply'      => false,
			'public_reply_text' => self::DEFAULT_PUBLIC_REPLY_TEXT,
			'poll_enabled'      => false,
			'poll_interval'     => self::DEFAULT_POLL_INTERVAL,
			'poll_media_limit'  => 10,
		);
	}

	/**
	 * Site defaults (stored option merged over built-ins).
	 *
	 * @return array
	 */
	public static function get_defaults(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		return self::sanitize( array_merge( self::builtin_defaults(), $stored ), self::builtin_defaults() );
	}

	/**
	 * Update site defaults with a partial patch.
	 *
	 * @param array $patch Settings to change.
	 * @return array Saved defaults.
	 */
	public static function update_defaults( array $patch ): array {
		$current = self::get_defaults();
		$updated = self::sanitize( array_merge( $current, $patch ), $current );
		update_option( self::OPTION, $updated, false );

		return $updated;
	}

	/**
	 * Raw per-post overrides.
	 *
	 * @param int $post_id WordPress post ID.
	 * @return array
	 */
	public static function get_post_overrides( int $post_id ): array {
		if ( $post_id <= 0 ) {
			return array();
		}
		$meta = get_post_meta( $post_id, self::POST_META_KEY, true );

		return is_array( $meta ) ? $meta : array();
	}

	/**
	 * Merge a partial patch into a post's overrides. Null/empty-string values
	 * remove that override so the site default applies again.
	 *
	 * @param int   $post_id WordPress post ID.
	 * @param array $patch   Override values (enabled, keywords, template, public_reply, public_reply_text, destination_url).
	 * @return array Saved overrides.
	 */
	public static function update_post_overrides( int $post_id, array $patch ): array {
		$overrides = self::get_post_overrides( $post_id );

		foreach ( $patch as $key => $value ) {
			if ( ! in_array( $key, array( 'enabled', 'keywords', 'template', 'public_reply', 'public_reply_text', 'destination_url' ), true ) ) {
				continue;
			}
			if ( null === $value || '' === $value || array() === $value ) {
				unset( $overrides[ $key ] );
				continue;
			}
			$overrides[ $key ] = self::sanitize_field( $key, $value );
		}

		if ( empty( $overrides ) ) {
			delete_post_meta( $post_id, self::POST_META_KEY );
		} else {
			update_post_meta( $post_id, self::POST_META_KEY, $overrides );
		}

		return $overrides;
	}

	/**
	 * Effective settings for a post: defaults + per-post overrides.
	 *
	 * @param int $post_id WordPress post ID (0 for defaults only).
	 * @return array
	 */
	public static function resolve( int $post_id ): array {
		$settings  = self::get_defaults();
		$overrides = self::get_post_overrides( $post_id );

		foreach ( array( 'enabled', 'keywords', 'template', 'public_reply', 'public_reply_text' ) as $key ) {
			if ( array_key_exists( $key, $overrides ) ) {
				$settings[ $key ] = self::sanitize_field( $key, $overrides[ $key ] );
			}
		}
		if ( empty( $settings['keywords'] ) ) {
			$settings['keywords'] = self::get_defaults()['keywords'];
		}

		$settings['destination_url'] = isset( $overrides['destination_url'] ) ? esc_url_raw( (string) $overrides['destination_url'] ) : '';

		return $settings;
	}

	/**
	 * Render a DM template. `{url}` is replaced with the destination URL and
	 * `{title}` with the title; a missing title collapses cleanly.
	 *
	 * @param string $template DM template.
	 * @param string $url      Destination URL.
	 * @param string $title    Optional title.
	 * @return string
	 */
	public static function render( string $template, string $url, string $title = '' ): string {
		$title = trim( wp_strip_all_tags( html_entity_decode( $title, ENT_QUOTES, 'UTF-8' ) ) );

		if ( '' === $title ) {
			// Drop the placeholder plus wrapping quotes/brackets and tidy the leftover spacing.
			$template = preg_replace( '/\s*["“\'(\[]?\{title\}["”\')\]]?\s*([:\-–—]\s*)?/u', ' ', $template );
		}

		$rendered = strtr(
			(string) $template,
			array(
				'{url}'   => $url,
				'{title}' => $title,
			)
		);

		// If the template forgot {url}, append it so the DM is never useless.
		if ( '' !== $url && ! str_contains( (string) $template, '{url}' ) ) {
			$rendered = rtrim( $rendered ) . ' ' . $url;
		}

		$rendered = preg_replace( '/[ \t]{2,}/', ' ', $rendered );
		$rendered = preg_replace( '/ +([.,!?:;])/', '$1', $rendered );

		return trim( (string) $rendered );
	}

	/**
	 * Sanitize a full settings array.
	 *
	 * @param array $settings Raw settings.
	 * @param array $fallback Fallback values for invalid entries.
	 * @return array
	 */
	private static function sanitize( array $settings, array $fallback ): array {
		$clean = array();
		foreach ( self::builtin_defaults() as $key => $default ) {
			$value         = array_key_exists( $key, $settings ) ? $settings[ $key ] : ( $fallback[ $key ] ?? $default );
			$clean[ $key ] = self::sanitize_field( $key, $value );
		}

		// Opt-in only: there is no account-wide "all posts" rule.
		$clean['enabled'] = false;

		if ( empty( $clean['keywords'] ) ) {
			$clean['keywords'] = ! empty( $fallback['keywords'] ) ? $fallback['keywords'] : array( self::DEFAULT_KEYWORD );
		}
		if ( '' === $clean['template'] ) {
			$clean['template'] = (string) ( $fallback['template'] ?? self::DEFAULT_TEMPLATE );
		}

		return $clean;
	}

	/**
	 * Sanitize one settings field.
	 *
	 * @param string $key   Field name.
	 * @param mixed  $value Raw value.
	 * @return mixed
	 */
	private static function sanitize_field( string $key, $value ) {
		switch ( $key ) {
			case 'enabled':
			case 'public_reply':
			case 'poll_enabled':
				return filter_var( $value, FILTER_VALIDATE_BOOLEAN );
			case 'keywords':
				return KeywordMatcher::normalize( $value );
			case 'template':
			case 'public_reply_text':
				return trim( sanitize_textarea_field( (string) $value ) );
			case 'poll_interval':
				return max( self::MIN_POLL_INTERVAL, absint( $value ) );
			case 'poll_media_limit':
				return min( 50, max( 1, absint( $value ) ) );
			case 'destination_url':
				return esc_url_raw( (string) $value );
		}

		return $value;
	}
}

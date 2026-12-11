<?php
/**
 * Media-keyed comment-keyword DM configuration.
 *
 * Keyword DMs are opt-in per Instagram media item. This store holds one
 * config per IG `media_id` and needs no WordPress post, so it covers media
 * published through Data Machine (persisted at publish time) as well as
 * already-live media published elsewhere (enabled from the CLI/abilities).
 *
 * Storage: one non-autoloaded option holding a `media_id => config` map.
 * Configs are created explicitly by an operator or a publish call, so the
 * set stays small (dozens to low hundreds of entries); a single option keeps
 * the read on every comment to one cached `get_option()` call with no schema
 * to install or migrate. The comment dedupe log, which grows with traffic,
 * keeps its own table (KeywordDmStore).
 *
 * Config fields (empty keywords/template/public reply fall back to the site
 * defaults at resolve time; an enabled config must end up with keywords and a
 * template from either source — there is no built-in default):
 * - media_id, account (absent = site), enabled, destination_url, keywords, template,
 *   public_reply (null = default), public_reply_text, title, post_id,
 *   permalink, source (`publish` | `manual`), created_at, updated_at.
 *
 * @package    DataMachineSocials
 * @subpackage KeywordDm
 */

namespace DataMachineSocials\KeywordDm;

defined( 'ABSPATH' ) || exit;

/**
 * Option-backed media_id => keyword DM config store.
 */
final class MediaKeywordDmConfig {

	/** Option holding the media_id => config map. */
	public const OPTION = 'datamachine_socials_keyword_dm_media';

	/** Fields a caller may set. */
	private const FIELDS = array( 'enabled', 'destination_url', 'keywords', 'template', 'public_reply', 'public_reply_text', 'title', 'post_id', 'permalink', 'source' );

	/**
	 * All stored configs keyed by media ID (raw option contents; entries are
	 * validated by callers).
	 *
	 * @return array<mixed>
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );

		return is_array( $stored ) ? $stored : array();
	}

	/** Configs owned by the selected account. Missing account fields belong to the site. */
	public static function forAccount( string $account ): array {
		return array_filter( self::all(), static fn( $config ) => is_array( $config ) && ( $config['account'] ?? '' ) === $account );
	}

	/**
	 * Config for one media item, or null when none is stored.
	 *
	 * @param string $media_id Instagram media ID.
	 * @return array|null
	 */
	public static function get( string $media_id ): ?array {
		$media_id = self::normalize_media_id( $media_id );
		if ( '' === $media_id ) {
			return null;
		}
		$all = self::all();

		return isset( $all[ $media_id ] ) && is_array( $all[ $media_id ] ) ? $all[ $media_id ] : null;
	}

	/**
	 * Create or merge a media config. Unknown fields are ignored; null removes
	 * an optional field so the site default applies again.
	 *
	 * @param string $media_id Instagram media ID.
	 * @param array  $patch    Config fields.
	 * @return array|\WP_Error Saved config.
	 */
	public static function save( string $media_id, array $patch, string $account = '' ): array|\WP_Error {
		$media_id = self::normalize_media_id( $media_id );
		if ( '' === $media_id ) {
			return new \WP_Error( 'invalid_media_id', 'A valid Instagram media_id is required', array( 'status' => 400 ) );
		}

		$all     = self::all();
		$now     = time();
		$current = isset( $all[ $media_id ] ) && is_array( $all[ $media_id ] ) ? $all[ $media_id ] : array(
			'media_id'   => $media_id,
			'enabled'    => false,
			'created_at' => $now,
		);

		if ( isset( $all[ $media_id ] ) && ( $current['account'] ?? '' ) !== $account ) {
			return new \WP_Error( 'media_account_conflict', 'This media already belongs to a different keyword DM account.', array( 'status' => 409 ) );
		}
		if ( '' !== $account ) {
			$current['account'] = $account;
		}

		foreach ( $patch as $key => $value ) {
			if ( ! in_array( $key, self::FIELDS, true ) ) {
				continue;
			}
			if ( null === $value ) {
				unset( $current[ $key ] );
				continue;
			}
			$current[ $key ] = self::sanitize_field( $key, $value );
		}

		$current['media_id']   = $media_id;
		$current['enabled']    = ! empty( $current['enabled'] );
		$current['updated_at'] = $now;

		if ( $current['enabled'] && '' === (string) ( $current['destination_url'] ?? '' ) && empty( $current['post_id'] ) ) {
			return new \WP_Error( 'missing_destination', 'An enabled keyword DM config needs a destination_url (or a linked post_id)', array( 'status' => 400 ) );
		}
		if ( $current['enabled'] ) {
			$missing = KeywordDmSettings::missing_requirements( $current['keywords'] ?? null, $current['template'] ?? null );
			if ( ! empty( $missing ) ) {
				return KeywordDmSettings::missing_requirements_error( $missing );
			}
		}

		$all[ $media_id ] = $current;
		update_option( self::OPTION, $all, false );

		return $current;
	}

	/**
	 * Disable one media item, keeping its config for later re-enabling.
	 *
	 * @param string $media_id Instagram media ID.
	 * @return array|null Updated config, or null when none was stored.
	 */
	public static function disable( string $media_id, string $account = '' ): ?array {
		$config = self::get( $media_id );
		if ( null === $config || ( $config['account'] ?? '' ) !== $account ) {
			return null;
		}
		$saved = self::save( $media_id, array( 'enabled' => false ), $account );

		return is_wp_error( $saved ) ? null : $saved;
	}

	/**
	 * Remove a media config entirely.
	 *
	 * @param string $media_id Instagram media ID.
	 */
	public static function delete( string $media_id ): bool {
		$media_id = self::normalize_media_id( $media_id );
		$all      = self::all();
		if ( ! isset( $all[ $media_id ] ) ) {
			return false;
		}
		unset( $all[ $media_id ] );
		update_option( self::OPTION, $all, false );

		return true;
	}

	/**
	 * Effective settings for a media config: site defaults as fallbacks for
	 * omitted keywords/template/public reply, with `enabled` taken only from
	 * the media config (never from the site default).
	 *
	 * @param array $config Stored media config.
	 * @return array
	 */
	public static function effective_settings( array $config ): array {
		$settings = KeywordDmSettings::get_defaults();

		$settings['enabled'] = ! empty( $config['enabled'] );
		if ( ! empty( $config['keywords'] ) ) {
			$settings['keywords'] = KeywordMatcher::normalize( $config['keywords'] );
		}
		if ( '' !== (string) ( $config['template'] ?? '' ) ) {
			$settings['template'] = (string) $config['template'];
		}
		if ( isset( $config['public_reply'] ) ) {
			$settings['public_reply'] = (bool) $config['public_reply'];
		}
		if ( '' !== (string) ( $config['public_reply_text'] ?? '' ) ) {
			$settings['public_reply_text'] = (string) $config['public_reply_text'];
		}
		$settings['destination_url'] = (string) ( $config['destination_url'] ?? '' );

		return $settings;
	}

	/**
	 * Normalize a media ID (Instagram media IDs are numeric strings; only
	 * ID-safe characters are accepted).
	 *
	 * @param string $media_id Raw media ID.
	 */
	public static function normalize_media_id( string $media_id ): string {
		$media_id = trim( $media_id );

		return preg_match( '/^[A-Za-z0-9_]{1,64}$/', $media_id ) ? $media_id : '';
	}

	/**
	 * Sanitize one config field.
	 *
	 * @param string $key   Field name.
	 * @param mixed  $value Raw value.
	 * @return mixed
	 */
	private static function sanitize_field( string $key, $value ) {
		switch ( $key ) {
			case 'enabled':
			case 'public_reply':
				return filter_var( $value, FILTER_VALIDATE_BOOLEAN );
			case 'keywords':
				return KeywordMatcher::normalize( $value );
			case 'template':
			case 'public_reply_text':
				return trim( sanitize_textarea_field( (string) $value ) );
			case 'destination_url':
			case 'permalink':
				return esc_url_raw( (string) $value );
			case 'post_id':
				return absint( $value );
			case 'title':
				return sanitize_text_field( (string) $value );
			case 'source':
				return sanitize_key( (string) $value );
		}

		return $value;
	}
}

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
 * - media_id, enabled, destination_url, keywords, template,
 *   public_reply (null = default), public_reply_text, title, post_id,
 *   permalink, source (`publish` | `manual`), created_at, updated_at.
 * - Alternatively, an ordered `rules` list holds the rule fields, plus IDs;
 *   each rule supplies its own keywords.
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

	/** Fields shared by flat configs and individual rules. */
	public const RULE_FIELDS = array( 'destination_url', 'keywords', 'template', 'public_reply', 'public_reply_text', 'title' );

	private const MEDIA_FIELDS = array( 'enabled', 'post_id', 'permalink', 'source', 'is_story' );

	/** Schema for the ordered rule list on all public surfaces. */
	public static function rules_schema(): array {
		return array(
			'type'        => 'array',
			'minItems'    => 1,
			'description' => 'Ordered replacement list. Cannot be combined with flat rule fields. Each rule needs its own keywords.',
			'items'       => array(
				'type'       => 'object',
				'required'   => array( 'keywords' ),
				'properties' => array(
					'id' => array(
						'type'    => 'string',
						'pattern' => '^[a-z0-9][a-z0-9_-]{0,63}$',
					),
				) + self::flat_schema(),
			),
		);
	}

	/** Schema properties for flat keyword DM fields. */
	public static function flat_schema(): array {
		return array(
			'keywords'          => array(
				'type'  => array( 'string', 'array' ),
				'items' => array( 'type' => 'string' ),
			),
			'destination_url'   => array(
				'type'   => 'string',
				'format' => 'uri',
			),
			'template'          => array( 'type' => 'string' ),
			'public_reply'      => array( 'type' => 'boolean' ),
			'public_reply_text' => array( 'type' => 'string' ),
			'title'             => array( 'type' => 'string' ),
		);
	}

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
	public static function save( string $media_id, array $patch ): array|\WP_Error {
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

		$current = self::prepare( $patch, $current );
		if ( is_wp_error( $current ) ) {
			return $current;
		}

		$current['media_id']   = $media_id;
		$current['updated_at'] = $now;

		$all[ $media_id ] = $current;
		update_option( self::OPTION, $all, false );

		return $current;
	}

	/** Merge, normalize and validate without writing. Publish uses this before creating media. */
	public static function prepare( array $patch, array $current = array(), ?string $source_url = null ): array|\WP_Error {
		$replace = array_key_exists( 'rules', $patch );
		$flat    = array_intersect_key( $patch, array_flip( self::RULE_FIELDS ) );
		if ( $flat && ( $replace || isset( $current['rules'] ) ) ) {
			return self::invalid( 'Use rules or flat keyword DM fields, not both. To edit a rule list, replace rules in full.' );
		}

		foreach ( array_merge( self::MEDIA_FIELDS, self::RULE_FIELDS ) as $key ) {
			if ( ! array_key_exists( $key, $patch ) ) {
				continue;
			}
			if ( null === $patch[ $key ] ) {
				unset( $current[ $key ] );
				continue;
			}
			if ( 'destination_url' === $key && ! self::valid_destination( $patch[ $key ] ) ) {
				return self::invalid( 'destination_url must be a valid http(s) URL.' );
			}
			$current[ $key ] = self::sanitize_field( $key, $patch[ $key ] );
		}

		$current['enabled'] = ! empty( $current['enabled'] );
		$publishing         = null !== $source_url;
		$fallback           = self::post_destination( (int) ( $current['post_id'] ?? 0 ) );
		if ( '' === $fallback ) {
			$fallback = trim( $source_url ?? '' );
		}
		if ( $replace || ( $current['enabled'] && isset( $current['rules'] ) ) ) {
			$rules = self::normalize_rules( $replace ? $patch['rules'] : $current['rules'], $fallback, $publishing );
			if ( is_wp_error( $rules ) ) {
				return $rules;
			}
			$current          = array_diff_key( $current, array_flip( self::RULE_FIELDS ) );
			$current['rules'] = $rules;
		} elseif ( $current['enabled'] ) {
			$url = ! empty( $current['destination_url'] ) ? $current['destination_url'] : $fallback;
			if ( '' === $url || ( $publishing && ! self::valid_destination( $url ) ) ) {
				return new \WP_Error( $publishing ? 'invalid_keyword_dm' : 'missing_destination', 'Keyword DM needs a valid destination_url (or a linked post permalink / publish source_url).', array( 'status' => 400 ) );
			}
			if ( $publishing ) {
				$current['destination_url'] = esc_url_raw( $url );
			}
			$missing = KeywordDmSettings::missing_requirements( $current['keywords'] ?? null, $current['template'] ?? null );
			if ( $missing ) {
				return KeywordDmSettings::missing_requirements_error( $missing );
			}
		}

		return $current;
	}

	/** Normalize rule fields and validate their effective template and destination. */
	private static function normalize_rules( $input, string $fallback, bool $publishing ): array|\WP_Error {
		if ( ! is_array( $input ) || ! array_is_list( $input ) || ! $input ) {
			return self::invalid( 'rules must be a non-empty ordered list.' );
		}

		$rules = array();
		$ids   = array();
		foreach ( $input as $index => $raw ) {
			$label = 'Rule ' . ( $index + 1 );
			if ( ! is_array( $raw ) ) {
				return self::invalid( "$label must be an object." );
			}
			$keywords = $raw['keywords'] ?? null;
			if ( ! is_string( $keywords ) && ( ! is_array( $keywords ) || ! array_is_list( $keywords ) || array_filter( $keywords, 'is_string' ) !== $keywords ) ) {
				return self::invalid( "$label needs its own keywords (text or a list of strings)." );
			}
			$rule = array( 'keywords' => KeywordMatcher::normalize( $keywords ) );
			if ( ! $rule['keywords'] ) {
				return self::invalid( "$label needs its own keywords." );
			}
			foreach ( array( 'destination_url', 'template', 'public_reply_text', 'title', 'public_reply' ) as $field ) {
				if ( ! isset( $raw[ $field ] ) ) {
					continue;
				}
				if ( 'public_reply' === $field ? ! is_bool( $raw[ $field ] ) : ! is_string( $raw[ $field ] ) ) {
					return self::invalid( "$label has an invalid $field." );
				}
				if ( 'destination_url' === $field && ! self::valid_destination( $raw[ $field ] ) ) {
					return self::invalid( "$label destination_url must be a valid http(s) URL." );
				}
				$rule[ $field ] = self::sanitize_field( $field, $raw[ $field ] );
			}
			$url = ! empty( $rule['destination_url'] ) ? $rule['destination_url'] : $fallback;
			if ( '' === $url || ( $publishing && ! self::valid_destination( $url ) ) ) {
				return self::invalid( "$label needs a valid destination_url (or a linked post permalink / publish source_url)." );
			}
			if ( $publishing ) {
				$rule['destination_url'] = esc_url_raw( $url );
			}
			if ( KeywordDmSettings::missing_requirements( $rule['keywords'], $rule['template'] ?? null ) ) {
				return self::invalid( "$label needs a template or a site default template." );
			}

			$identity = $rule['keywords'];
			sort( $identity, SORT_STRING );
			$id = $raw['id'] ?? ( 'rule-' . substr( hash( 'sha256', (string) wp_json_encode( $identity ) ), 0, 24 ) );
			if ( ! is_string( $id ) || ! preg_match( '/^[a-z0-9][a-z0-9_-]{0,63}$/D', $id ) || isset( $ids[ $id ] ) ) {
				return self::invalid( "$label needs a unique slug ID. Provide explicit IDs for rules with the same keywords." );
			}
			$ids[ $id ] = true;
			$rule['id'] = $id;
			$rules[]    = $rule;
		}

		return $rules;
	}

	/** Linked WordPress permalink, if available. */
	public static function post_destination( int $post_id ): string {
		return $post_id ? (string) get_permalink( $post_id ) : '';
	}

	private static function valid_destination( $url ): bool {
		return is_string( $url ) && ( '' === trim( $url ) || (bool) wp_http_validate_url( trim( $url ) ) );
	}

	private static function invalid( string $message ): \WP_Error {
		return new \WP_Error( 'invalid_keyword_dm', $message, array( 'status' => 400 ) );
	}

	/**
	 * Disable one media item, keeping its config for later re-enabling.
	 *
	 * @param string $media_id Instagram media ID.
	 * @return array|null Updated config, or null when none was stored.
	 */
	public static function disable( string $media_id ): ?array {
		if ( null === self::get( $media_id ) ) {
			return null;
		}
		$saved = self::save( $media_id, array( 'enabled' => false ) );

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
			case 'is_story':
			case 'public_reply':
				return filter_var( $value, FILTER_VALIDATE_BOOLEAN );
			case 'keywords':
				return KeywordMatcher::normalize( $value );
			case 'template':
				return KeywordDmSettings::normalize_template( (string) $value );
			case 'public_reply_text':
				return trim( sanitize_textarea_field( (string) $value ) );
			case 'destination_url':
			case 'permalink':
				return esc_url_raw( trim( (string) $value ) );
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

<?php
/**
 * Resolve an Instagram media ID to its keyword-DM destination and settings.
 *
 * Keyword DMs are opt-in per media/post. Resolution order:
 *
 * 1. Media-keyed config (MediaKeywordDmConfig) — set at publish time or by
 *    `keyword-dm enable`; needs no WordPress post. Destination:
 *    config `destination_url` → linked post permalink.
 * 2. Share tracker + per-post overrides — the media was published from a WP
 *    post through Data Machine. Only sends when the post's override sets
 *    `enabled`. Destination: per-post `destination_url` → share record
 *    `destination_url` → post permalink.
 * 3. The `datamachine_socials_keyword_dm_destination` filter.
 *
 * The site default `enabled` is false and never enables a media item on its
 * own; site keywords/template/public reply are fallbacks only. They start
 * empty, and a resolved config without keywords or a template never sends.
 *
 * @package    DataMachineSocials
 * @subpackage KeywordDm
 */

namespace DataMachineSocials\KeywordDm;

use DataMachineSocials\Tracking\SocialShareTracker;

defined( 'ABSPATH' ) || exit;

final class DestinationResolver {

	/**
	 * Resolve destination details for a platform media ID.
	 *
	 * @param string $media_id Platform media ID.
	 * @param string $platform Platform slug.
	 * @return array{post_id: int, url: string, title: string, settings: array, source: string, is_story?: bool, rules?: list<array{id: string, url: string, title: string, settings: array}>}|null
	 */
	public static function resolve( string $media_id, string $platform = 'instagram' ): ?array {
		if ( 'instagram' === $platform ) {
			$config = MediaKeywordDmConfig::get( $media_id );
			if ( null !== $config ) {
				return self::from_media_config( $config );
			}
		}

		$found = SocialShareTracker::find_by_platform_post_id( $platform, $media_id );
		if ( null !== $found ) {
			$resolved = self::from_shared_post( $found );
			if ( null !== $resolved ) {
				return $resolved;
			}
		}

		/**
		 * Resolve media that has neither a media-keyed config nor a shared post.
		 *
		 * Return an array with `url`, optional `post_id`, `title` and `enabled`.
		 * Without `enabled => true` the linked post's per-post override decides
		 * (and the site default is off), so a bare URL does not send.
		 *
		 * @param array|null $resolved Pre-resolved destination, or null.
		 * @param string     $media_id Platform media ID.
		 * @param string     $platform Platform slug.
		 */
		$pre = apply_filters( 'datamachine_socials_keyword_dm_destination', null, $media_id, $platform );
		if ( is_array( $pre ) && ! empty( $pre['url'] ) ) {
			$post_id  = absint( $pre['post_id'] ?? 0 );
			$settings = KeywordDmSettings::resolve( $post_id );
			if ( array_key_exists( 'enabled', $pre ) ) {
				$settings['enabled'] = (bool) $pre['enabled'];
			}

			return array(
				'post_id'  => $post_id,
				'url'      => esc_url_raw( (string) $pre['url'] ),
				'title'    => (string) ( $pre['title'] ?? ( $post_id ? get_the_title( $post_id ) : '' ) ),
				'settings' => $settings,
				'source'   => 'filter',
			);
		}

		return null;
	}

	/**
	 * Build a destination from a media-keyed config.
	 *
	 * @param array $config Stored media config.
	 * @return array{post_id: int, url: string, title: string, settings: array, source: string, is_story: bool, rules?: list<array{id: string, url: string, title: string, settings: array}>}
	 */
	private static function from_media_config( array $config ): array {
		$post_id  = absint( $config['post_id'] ?? 0 );
		$settings = MediaKeywordDmConfig::effective_settings( $config );
		$fallback = MediaKeywordDmConfig::post_destination( $post_id );
		$url      = ! empty( $config['destination_url'] ) ? $config['destination_url'] : $fallback;
		$title    = (string) ( $config['title'] ?? '' );
		if ( '' === $title && $post_id ) {
			$title = (string) get_the_title( $post_id );
		}
		if ( isset( $config['rules'] ) ) {
			$rules = array();
			foreach ( $config['rules'] as $rule ) {
				$rules[] = array(
					'id'       => $rule['id'],
					'url'      => ! empty( $rule['destination_url'] ) ? $rule['destination_url'] : $fallback,
					'title'    => '' !== ( $rule['title'] ?? '' ) ? $rule['title'] : $title,
					'settings' => MediaKeywordDmConfig::effective_settings( $rule ),
				);
			}
		} elseif ( '' === $url ) {
			$settings['enabled'] = false;
		}

		return array(
			'post_id'  => $post_id,
			'url'      => $url,
			'title'    => $title,
			'settings' => $settings,
			'source'   => 'media_config',
			'is_story' => ! empty( $config['is_story'] ),
		) + ( isset( $rules ) ? array( 'rules' => $rules ) : array() );
	}

	/**
	 * Build a destination from a share-tracker hit and per-post overrides.
	 *
	 * @param array{post_id: int, share: array} $found Share tracker match.
	 * @return array{post_id: int, url: string, title: string, settings: array, source: string}|null
	 */
	private static function from_shared_post( array $found ): ?array {
		$post_id  = (int) $found['post_id'];
		$settings = KeywordDmSettings::resolve( $post_id );
		$url      = $settings['destination_url'];
		if ( '' === $url ) {
			$url = (string) ( $found['share']['destination_url'] ?? '' );
		}
		if ( '' === $url ) {
			$permalink = get_permalink( $post_id );
			$url       = is_string( $permalink ) ? $permalink : '';
		}
		if ( '' === $url ) {
			return null;
		}

		return array(
			'post_id'  => $post_id,
			'url'      => $url,
			'title'    => (string) get_the_title( $post_id ),
			'settings' => $settings,
			'source'   => 'post',
		);
	}
}

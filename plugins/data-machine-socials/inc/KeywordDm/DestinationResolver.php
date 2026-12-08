<?php
/**
 * Resolve an Instagram media ID to its WordPress post and destination link.
 *
 * Uses the existing SocialShareTracker share history as the media_id → post
 * map. Destination precedence: per-post override (`_datamachine_keyword_dm`
 * meta `destination_url`) → share record `destination_url` → post permalink.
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
	 * @return array{post_id: int, url: string, title: string, settings: array}|null Null when the media is not mapped to a post.
	 */
	public static function resolve( string $media_id, string $platform = 'instagram' ): ?array {
		/**
		 * Short-circuit destination resolution (e.g. media published outside Data Machine).
		 *
		 * Return an array with `post_id`, `url` and optional `title` to override.
		 *
		 * @param array|null $resolved Pre-resolved destination, or null to continue.
		 * @param string     $media_id Platform media ID.
		 * @param string     $platform Platform slug.
		 */
		$pre = apply_filters( 'datamachine_socials_keyword_dm_destination', null, $media_id, $platform );
		if ( is_array( $pre ) && ! empty( $pre['url'] ) ) {
			$post_id = absint( $pre['post_id'] ?? 0 );

			return array(
				'post_id'  => $post_id,
				'url'      => esc_url_raw( (string) $pre['url'] ),
				'title'    => (string) ( $pre['title'] ?? ( $post_id ? get_the_title( $post_id ) : '' ) ),
				'settings' => KeywordDmSettings::resolve( $post_id ),
			);
		}

		$found = SocialShareTracker::find_by_platform_post_id( $platform, $media_id );
		if ( null === $found ) {
			return null;
		}

		$post_id  = $found['post_id'];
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
		);
	}
}

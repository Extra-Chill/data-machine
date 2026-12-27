<?php
/**
 * The last title an event's source sent.
 *
 * The event's own title may be worded by the AI step or corrected by a
 * person, so it cannot show whether the source renamed the show. Comparing
 * the source's title with the last one it sent can (#4542).
 *
 * @package DataMachineEvents\Core
 */

namespace DataMachineEvents\Core;

use DataMachine\Core\EngineData;
use DataMachineEvents\Core\DuplicateDetection\EventIdentity;

defined( 'ABSPATH' ) || exit;

/** Reads, normalizes, and stores an event's remembered source title. */
final class EventSourceTitle {

	/** Written only for the event's primary source identity. */
	public const META_KEY = '_datamachine_event_source_title';

	/**
	 * Normalize a title exactly as the upsert does before saving it.
	 *
	 * @param string $title Raw title.
	 * @return string
	 */
	public static function normalize( string $title ): string {
		return EventTitleCleaner::clean( sanitize_text_field( TextNormalization::decode_entities( $title ) ) )['title'];
	}

	/**
	 * The source's own title for the incoming event.
	 *
	 * Only engine data counts: the tool call's title is the AI step's wording,
	 * which can differ on every run. An item that may list several events has
	 * no per-event source title; its engine title names the item.
	 *
	 * @param EngineData $engine Engine data.
	 * @return string Normalized title, or '' when the source supplied none.
	 */
	public static function incoming( EngineData $engine ): string {
		$title = $engine->get( 'title' );

		return is_scalar( $title ) && EventIdentity::itemIsSingleEvent( $engine ) ? self::normalize( (string) $title ) : '';
	}

	/**
	 * The remembered source title.
	 *
	 * @param int $post_id Event post ID.
	 * @return string Normalized title, or '' when none is remembered.
	 */
	public static function remembered( int $post_id ): string {
		return $post_id > 0 ? (string) get_post_meta( $post_id, self::META_KEY, true ) : '';
	}

	/**
	 * Remember a normalized source title.
	 *
	 * @param int    $post_id Event post ID.
	 * @param string $title   Title from incoming().
	 */
	public static function remember( int $post_id, string $title ): void {
		if ( '' !== $title && self::remembered( $post_id ) !== $title ) {
			update_post_meta( $post_id, self::META_KEY, wp_slash( $title ) );
		}
	}
}

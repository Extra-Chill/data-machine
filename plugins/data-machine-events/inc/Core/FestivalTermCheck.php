<?php
/**
 * Term check for the festival taxonomy.
 *
 * @package DataMachineEvents\Core
 */

namespace DataMachineEvents\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Wraps the festival-term repair and the series check. Registered by FestivalTermDefaults.
 */
final class FestivalTermCheck implements EventTermCheck {

	private const TAXONOMY = 'festival';

	/** Caches the dates of the festivals it reads. */
	private FestivalSeriesCheck $series;

	public function __construct() {
		$this->series = new FestivalSeriesCheck();
	}

	public function taxonomy(): string {
		return self::TAXONOMY;
	}

	public function removable( array $event_ids ): array {
		$rows = array();
		foreach ( FestivalTermRepair::find( 0, $event_ids ) as $row ) {
			if ( $row['removable'] ) {
				$rows[ $row['event_id'] ][] = $row;
			}
		}
		return $rows;
	}

	public function apply( array $rows ): array {
		return FestivalTermRepair::apply( $rows );
	}

	public function suspicious( int $event_id, array $removable ): array {
		return $this->series->find( $event_id, array_column( $removable, 'festival_id' ) );
	}

	/**
	 * Whether the event may be a real festival, whose lineup is merged on purpose.
	 *
	 * Only a term the festival-term repair would remove by itself is known to
	 * be false. Any other festival term, or a festival title, counts as real.
	 *
	 * @param int $event_id Event post ID.
	 */
	public function protects_lineup( int $event_id ): bool {
		$post = get_post( $event_id );
		if ( ! $post ) {
			return false;
		}
		if ( preg_match( '/(?<!\p{L})\p{L}*fest(?:ival)?(?!\p{L})/iu', $post->post_title ) ) {
			return true;
		}
		$festivals = taxonomy_exists( self::TAXONOMY ) ? wp_get_post_terms( $event_id, self::TAXONOMY, array( 'fields' => 'ids' ) ) : array();
		if ( is_wp_error( $festivals ) || ! $festivals ) {
			return false;
		}
		$derived = array_column( $this->removable( array( $event_id ) )[ $event_id ] ?? array(), 'festival_id' );
		return array() !== array_diff( array_map( 'intval', $festivals ), $derived );
	}
}

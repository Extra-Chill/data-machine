<?php
/**
 * Staged Blocks
 *
 * Block edits staged for approval address blocks by index, and the post can
 * change before the approval. The original blocks are saved with the staged
 * edit and must still be at the same indexes when it is applied.
 *
 * @package DataMachine\Abilities\Content
 */

namespace DataMachine\Abilities\Content;

defined( 'ABSPATH' ) || exit;

class StagedBlocks {

	/**
	 * Serialized original of every block the operations target.
	 *
	 * The whole block is kept, not just its innerHTML: containers of different
	 * content share the same innerHTML.
	 *
	 * @param array $blocks     Parsed blocks, before any operation is applied.
	 * @param array $operations Operations with a valid block_index.
	 * @return array<int,string> Block markup by index.
	 */
	public static function originals( array $blocks, array $operations ): array {
		$originals = array();
		foreach ( $operations as $operation ) {
			$index               = absint( $operation['block_index'] );
			$originals[ $index ] = serialize_block( $blocks[ $index ] );
		}

		return $originals;
	}

	/**
	 * Check that every targeted block is still the one the edit was staged for.
	 *
	 * An edit staged without its originals cannot be checked and is refused.
	 *
	 * @param array $blocks     Parsed blocks of the current post.
	 * @param array $operations Approved operations.
	 * @param array $originals  Originals saved at staging.
	 * @return \WP_Error|null Error for the first block that does not match.
	 */
	public static function verify( array $blocks, array $operations, array $originals ): ?\WP_Error {
		foreach ( $operations as $operation ) {
			$index = absint( $operation['block_index'] ?? 0 );
			if ( isset( $blocks[ $index ], $originals[ $index ] ) && serialize_block( $blocks[ $index ] ) === $originals[ $index ] ) {
				continue;
			}

			return new \WP_Error(
				'staged_block_changed',
				sprintf( 'Block %d does not match the original saved when this change was staged, so nothing was changed. Stage the change again.', $index ),
				array(
					'status'      => 409,
					'block_index' => $index,
				)
			);
		}

		return null;
	}
}

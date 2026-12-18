<?php
/**
 * REST controller for the guideline substrate.
 *
 * @package AgentsAPI
 */

defined( 'ABSPATH' ) || exit;

/**
 * Serves `wp_guideline` posts over REST with per-post read enforcement.
 *
 * Guideline access is carried by scope metadata rather than post status, so
 * every item and collection read is gated on `read_post` for the specific post,
 * regardless of whether its status is public. Collection queries are
 * constrained to readable posts before pagination so totals only count posts
 * the caller may read.
 */
class WP_Guidelines_REST_Controller extends WP_REST_Posts_Controller {

	/**
	 * Checks whether the current user can read a guideline post.
	 *
	 * @param WP_Post $post Post object.
	 * @return bool Whether the post can be read.
	 */
	public function check_read_permission( $post ) {
		$post_type = get_post_type_object( $post->post_type );
		if ( ! $post_type instanceof WP_Post_Type || ! $this->check_is_post_type_allowed( $post_type ) ) {
			return false;
		}

		return current_user_can( 'read_post', $post->ID );
	}

	/**
	 * Restricts collection queries to guideline posts the current user can read.
	 *
	 * @param array<string, mixed> $prepared_args Optional. Prepared WP_Query arguments. Default empty array.
	 * @param WP_REST_Request|null $request       Optional. Full details about the request.
	 * @return array<mixed> Query arguments limited to readable posts.
	 */
	protected function prepare_items_query( $prepared_args = array(), $request = null ) {
		$query_args = parent::prepare_items_query( $prepared_args, $request );

		$candidate_args                   = $query_args;
		$candidate_args['fields']         = 'ids';
		$candidate_args['posts_per_page'] = -1;
		$candidate_args['no_found_rows']  = true;
		unset( $candidate_args['paged'], $candidate_args['offset'] );

		$candidate_query = new WP_Query();
		$candidate_ids   = array();
		foreach ( $candidate_query->query( $candidate_args ) as $candidate ) {
			$candidate_ids[] = is_object( $candidate ) ? (int) $candidate->ID : (int) $candidate;
		}

		$readable_ids = self::filter_readable_ids( $candidate_ids );

		// An empty post__in means "no constraint" to WP_Query, so pin to a non-existent ID.
		$query_args['post__in'] = array() === $readable_ids ? array( 0 ) : $readable_ids;

		return $query_args;
	}

	/**
	 * Returns the subset of guideline post IDs the current user can read.
	 *
	 * @param int[] $post_ids Candidate post IDs.
	 * @return int[] Readable post IDs, in their original order.
	 */
	public static function filter_readable_ids( array $post_ids ): array {
		$readable = array();
		foreach ( $post_ids as $post_id ) {
			$post_id = (int) $post_id;
			if ( $post_id > 0 && current_user_can( 'read_post', $post_id ) ) {
				$readable[] = $post_id;
			}
		}

		return $readable;
	}
}

<?php
/**
 * Internal Linking Task for System Agent.
 *
 * Semantically weaves internal links into post content by finding related
 * posts via shared taxonomy terms and using AI to insert anchor tags
 * naturally into individual paragraphs via block-level editing.
 *
 * @package DataMachine\Engine\AI\System\Tasks
 * @since 0.24.0
 * @since 0.72.0 Migrated to getWorkflow() + executeTask() contract.
 */

namespace DataMachine\Engine\AI\System\Tasks;

defined( 'ABSPATH' ) || exit;

use DataMachine\Abilities\Content\GetPostBlocksAbility;
use DataMachine\Abilities\Content\ReplacePostBlocksAbility;
use DataMachine\Core\PluginSettings;
use DataMachine\Engine\AI\RequestBuilder;

class InternalLinkingTask extends SystemTask {

	private const MIN_RELEVANCE_SCORE   = 3;
	private const TITLE_WORD_MAX_WEIGHT = 5.0;

	/**
	 * Execute internal linking for a specific post.
	 *
	 * @param int   $jobId  Job ID from DM Jobs table.
	 * @param array $params Task parameters from engine_data.
	 */
	public function executeTask( int $jobId, array $params ): void {
		$post_id        = absint( $params['post_id'] ?? 0 );
		$links_per_post = absint( $params['links_per_post'] ?? 3 );
		$force          = ! empty( $params['force'] );

		if ( $post_id <= 0 ) {
			$this->failJob( $jobId, 'Missing or invalid post_id' );
			return;
		}

		$post = get_post( $post_id );

		$post_status = get_post_status( $post_id );
		if ( ! $post instanceof \WP_Post || 'publish' !== $post_status ) {
			$this->failJob( $jobId, "Post #{$post_id} does not exist or is not published" );
			return;
		}

		if ( ! $force ) {
			$existing_links = get_post_meta( $post_id, '_datamachine_internal_links', true );
			if ( ! empty( $existing_links ) ) {
				$this->completeJob( $jobId, array(
					'skipped' => true,
					'post_id' => $post_id,
					'reason'  => 'Already processed (use force to re-run)',
				) );
				return;
			}
		}

		$categories = wp_get_post_categories( $post_id, array( 'fields' => 'ids' ) );
		$tags       = wp_get_post_tags( $post_id, array( 'fields' => 'ids' ) );
		$categories = is_array( $categories ) ? $categories : array();
		$tags       = is_array( $tags ) ? $tags : array();

		$related = $this->findRelatedPosts( $post, $categories, $tags, $links_per_post );

		if ( empty( $related ) ) {
			$this->completeJob( $jobId, array(
				'skipped' => true,
				'post_id' => $post_id,
				'reason'  => 'No related posts found',
			) );
			return;
		}

		$blocks_result = GetPostBlocksAbility::execute( array(
			'post_id'     => $post_id,
			'block_types' => array( 'core/paragraph' ),
		) );

		if ( is_wp_error( $blocks_result ) || empty( $blocks_result['success'] ) || empty( $blocks_result['blocks'] ) ) {
			$this->completeJob( $jobId, array(
				'skipped' => true,
				'post_id' => $post_id,
				'reason'  => 'No paragraph blocks found in post',
			) );
			return;
		}

		$paragraph_blocks = $blocks_result['blocks'];

		$all_block_html = implode( "\n", array_column( $paragraph_blocks, 'inner_html' ) );
		$related        = $this->filterAlreadyLinked( $related, $all_block_html );

		if ( empty( $related ) ) {
			$this->completeJob( $jobId, array(
				'skipped' => true,
				'post_id' => $post_id,
				'reason'  => 'No unlinked related posts found',
			) );
			return;
		}

		$system_defaults = $this->resolveSystemModel( $params );
		$provider        = $system_defaults['provider'];
		$model           = $system_defaults['model'];

		if ( empty( $provider ) || empty( $model ) ) {
			$this->failJob( $jobId, 'No default AI provider/model configured' );
			return;
		}

		$replacements   = array();
		$inserted_links = array();

		foreach ( $related as $related_post ) {
			$candidate = $this->findCandidateParagraph( $paragraph_blocks, $related_post, $replacements );

			if ( null === $candidate ) {
				continue;
			}

			$prompt     = $this->buildBlockPrompt( $candidate['inner_html'], $related_post );
			$ai_payload = array(
				'post_id'         => $post_id,
				// System task — no human caller. See MetaDescriptionTask for the
				// rationale on why per-user OAuth resolution must see 0 here.
				'calling_user_id' => 0,
			);
			if ( ! empty( $params['agent_id'] ) ) {
				$ai_payload['agent_id'] = (int) $params['agent_id'];
			}
			if ( ! empty( $params['user_id'] ) ) {
				$ai_payload['user_id'] = (int) $params['user_id'];
			}
			$response = RequestBuilder::build(
				array(
					\DataMachine\Engine\AI\ConversationManager::buildConversationMessage( 'user', $prompt ),
				),
				$provider,
				$model,
				array(),
				array( 'system' ),
				$ai_payload
			);

			if ( $response instanceof \WP_Error ) {
				continue;
			}

			$new_html = trim( RequestBuilder::resultText( $response ) );

			if ( empty( $new_html ) || $new_html === $candidate['inner_html'] ) {
				continue;
			}

			if ( ! $this->detectInsertedLink( $new_html, $related_post['url'] ) ) {
				continue;
			}

			// Mark the inserted anchor in code, not via the prompt, so rendered
			// HTML can tell it apart from a hand-written link.
			$new_html = self::markInsertedLink( $new_html, $related_post['url'] );

			$replacements[] = array(
				'block_index' => $candidate['index'],
				'new_content' => $new_html,
			);

			$inserted_links[] = array(
				'url'     => $related_post['url'],
				'post_id' => $related_post['id'],
				'title'   => $related_post['title'],
			);

			foreach ( $paragraph_blocks as &$block ) {
				if ( $block['index'] === $candidate['index'] ) {
					$block['inner_html'] = $new_html;
					break;
				}
			}
			unset( $block );
		}

		if ( empty( $inserted_links ) ) {
			$this->completeJob( $jobId, array(
				'skipped' => true,
				'post_id' => $post_id,
				'reason'  => 'AI found no natural insertion points',
			) );
			return;
		}

		$revision_id = wp_save_post_revision( $post_id );

		$replace_result = ReplacePostBlocksAbility::execute( array(
			'post_id'      => $post_id,
			'replacements' => $replacements,
		) );

		if ( is_wp_error( $replace_result ) ) {
			$this->failJob( $jobId, 'Failed to save block replacements: ' . $replace_result->get_error_message() );
			return;
		}

		if ( empty( $replace_result['success'] ) ) {
			$this->failJob( $jobId, 'Failed to save block replacements: ' . ( $replace_result['error'] ?? 'Unknown error' ) );
			return;
		}

		$existing_meta = get_post_meta( $post_id, '_datamachine_internal_links', true );
		$link_tracking = self::mergeLinkTracking( $existing_meta, $inserted_links, $jobId, current_time( 'mysql' ) );
		update_post_meta( $post_id, '_datamachine_internal_links', $link_tracking );

		$effects = array();

		if ( ! empty( $revision_id ) && ! is_wp_error( $revision_id ) ) {
			$effects[] = array(
				'type'        => 'post_content_modified',
				'target'      => array( 'post_id' => $post_id ),
				'revision_id' => $revision_id,
			);
		}

		$effects[] = array(
			'type'           => 'post_meta_set',
			'target'         => array(
				'post_id'  => $post_id,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Undo-effect target metadata; not a database query.
				'meta_key' => '_datamachine_internal_links',
			),
			'previous_value' => ! empty( $existing_meta ) ? $existing_meta : null,
		);

		$this->completeJob( $jobId, array(
			'post_id'        => $post_id,
			'links_inserted' => count( $inserted_links ),
			'links'          => $inserted_links,
			'effects'        => $effects,
			'completed_at'   => current_time( 'mysql' ),
		) );
	}

	/**
	 * @return string
	 */
	public function getTaskType(): string {
		return 'internal_linking';
	}

	/**
	 * @return bool
	 */
	public function supportsUndo(): bool {
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public static function getTaskMeta(): array {
		return array(
			'label'           => 'Internal Linking',
			'description'     => 'Semantically weave internal links into published post content using AI.',
			'setting_key'     => null,
			'default_enabled' => true,
			'trigger'         => 'On demand via CLI, ability, or pipeline',
			'trigger_type'    => 'manual',
			'supports_run'    => false,
		);
	}

	/**
	 * @return array
	 * @since 0.41.0
	 */
	public function getPromptDefinitions(): array {
		return array(
			'insert_link' => array(
				'label'       => __( 'Internal Link Insertion Prompt', 'data-machine' ),
				'description' => __( 'Prompt used to weave internal links into existing paragraph text.', 'data-machine' ),
				'default'     => "Weave an internal link into this paragraph by wrapping a relevant existing phrase in an anchor tag.\n\n"
					. "Rules:\n"
					. "- Do NOT add new text or change meaning\n"
					. "- Return ONLY the updated paragraph HTML\n"
					. "- If no natural insertion point exists, return the paragraph unchanged\n\n"
					. "URL: {{url}}\n"
					. "Title: {{title}}\n\n"
					. "Paragraph:\n{{paragraph}}",
				'variables'   => array(
					'url'       => 'URL of the related post to link to',
					'title'     => 'Title of the related post',
					'paragraph' => 'The paragraph HTML to insert the link into',
				),
			),
		);
	}

	// ─── Private helpers (unchanged from pre-migration) ───────────────

	private function findCandidateParagraph( array $blocks, array $related_post, array $replacements ): ?array {
		$used_indices = array_column( $replacements, 'block_index' );

		$split_title_words = preg_split( '/\s+/', strtolower( $related_post['title'] ) );
		$title_words       = array_filter(
			false !== $split_title_words ? $split_title_words : array(),
			fn( $word ) => strlen( $word ) >= 3
		);

		// Off-site / filter-injected candidates carry id 0 and have no local
		// tags to read; fall back to title-word matching only.
		$related_post_id = absint( $related_post['id'] ?? 0 );
		$related_tags    = $related_post_id > 0 ? wp_get_post_tags( $related_post_id, array( 'fields' => 'names' ) ) : array();
		$related_tags    = is_array( $related_tags ) ? array_map( 'strtolower', $related_tags ) : array();

		$best_block = null;
		$best_score = 0;

		foreach ( $blocks as $block ) {
			if ( in_array( $block['index'], $used_indices, true ) ) {
				continue;
			}

			if ( false !== stripos( $block['inner_html'], $related_post['url'] ) ) {
				continue;
			}

			$html_lower = strtolower( $block['inner_html'] );
			$score      = 0;

			foreach ( $title_words as $word ) {
				if ( false !== strpos( $html_lower, $word ) ) {
					$score += 2;
				}
			}

			foreach ( $related_tags as $tag ) {
				if ( false !== strpos( $html_lower, $tag ) ) {
					$score += 3;
				}
			}

			if ( $score > $best_score ) {
				$best_score = $score;
				$best_block = $block;
			}
		}

		return $best_block;
	}

	private function buildBlockPrompt( string $paragraph_html, array $related_post ): string {
		return $this->buildPromptFromTemplate(
			'insert_link',
			array(
				'url'       => $related_post['url'],
				'title'     => $related_post['title'],
				'paragraph' => $paragraph_html,
			)
		);
	}

	/**
	 * Stamp `data-dm-link="internal"` on every anchor in $html pointing at $url.
	 *
	 * @param string $html Paragraph HTML returned by the model.
	 * @param string $url  Inserted link URL.
	 * @return string
	 */
	public static function markInsertedLink( string $html, string $url ): string {
		if ( ! class_exists( '\\WP_HTML_Tag_Processor' ) ) {
			return $html;
		}
		$processor = new \WP_HTML_Tag_Processor( $html );
		while ( $processor->next_tag( array( 'tag_name' => 'a' ) ) ) {
			$href = $processor->get_attribute( 'href' );
			if ( is_string( $href ) && html_entity_decode( $href, ENT_QUOTES ) === $url ) {
				$processor->set_attribute( 'data-dm-link', 'internal' );
			}
		}
		return $processor->get_updated_html();
	}

	/**
	 * Merge newly inserted links into the post's link record.
	 *
	 * Each linking pass adds to the record instead of replacing it, so links
	 * from earlier passes stay attributable. Entries are unique by URL; a
	 * re-inserted URL keeps its first entry.
	 *
	 * @param mixed  $existing     Current `_datamachine_internal_links` value.
	 * @param array  $new_links    Links inserted by this pass.
	 * @param int    $job_id       Job ID of this pass.
	 * @param string $processed_at Timestamp of this pass.
	 * @return array{processed_at: string, links: array, job_id: int, job_ids: int[]}
	 */
	public static function mergeLinkTracking( $existing, array $new_links, int $job_id, string $processed_at ): array {
		$existing = is_array( $existing ) ? $existing : array();
		$links    = array();
		foreach ( array_merge( (array) ( $existing['links'] ?? array() ), $new_links ) as $link ) {
			$url = is_array( $link ) ? (string) ( $link['url'] ?? '' ) : '';
			if ( '' !== $url && ! isset( $links[ $url ] ) ) {
				$links[ $url ] = $link;
			}
		}

		$job_ids = array_map( 'intval', (array) ( $existing['job_ids'] ?? array() ) );
		if ( empty( $job_ids ) && ! empty( $existing['job_id'] ) ) {
			$job_ids[] = (int) $existing['job_id'];
		}
		$job_ids[] = $job_id;

		return array(
			'processed_at' => $processed_at,
			'links'        => array_values( $links ),
			'job_id'       => $job_id,
			'job_ids'      => array_values( array_unique( $job_ids ) ),
		);
	}

	private function detectInsertedLink( string $html, string $url ): bool {
		$escaped_url = preg_quote( $url, '/' );
		return (bool) preg_match( '/<a\s[^>]*href=["\']' . $escaped_url . '["\'][^>]*>/', $html );
	}

	private function discoverRelatedPosts( int $post_id, string $post_type, string $source_title, array $categories, array $tags, int $limit ): array {
		if ( empty( $categories ) && empty( $tags ) ) {
			return array();
		}

		$tax_query = array( 'relation' => 'OR' );

		if ( ! empty( $categories ) ) {
			$tax_query[] = array(
				'taxonomy' => 'category',
				'field'    => 'term_id',
				'terms'    => $categories,
			);
		}

		if ( ! empty( $tags ) ) {
			$tax_query[] = array(
				'taxonomy' => 'post_tag',
				'field'    => 'term_id',
				'terms'    => $tags,
			);
		}

		$query = new \WP_Query( array(
			'post_type'      => $post_type,
			'post_status'    => 'publish',
			'posts_per_page' => 51,
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Related-post discovery intentionally matches shared categories/tags.
			'tax_query'      => $tax_query,
			'fields'         => 'ids',
			'no_found_rows'  => true,
		) );

		$candidate_ids = array_slice( array_values( array_filter( array_map( static fn( $candidate ): int => $candidate instanceof \WP_Post ? (int) $candidate->ID : (int) $candidate, $query->posts ), static fn( int $candidate_id ): bool => $candidate_id !== $post_id ) ), 0, 50 );

		if ( empty( $candidate_ids ) ) {
			return array();
		}

		$source_words = $this->extractTitleWords( $source_title );

		$candidate_titles = array();
		foreach ( $candidate_ids as $candidate_id ) {
			$candidate_titles[ $candidate_id ] = get_the_title( $candidate_id );
		}

		$idf_weights = $this->computeWordIDF( $candidate_titles );

		$scored = array();

		foreach ( $candidate_ids as $candidate_id ) {
			$score          = 0;
			$candidate_cats = wp_get_post_categories( $candidate_id, array( 'fields' => 'ids' ) );
			$candidate_tags = wp_get_post_tags( $candidate_id, array( 'fields' => 'ids' ) );
			$candidate_cats = is_array( $candidate_cats ) ? $candidate_cats : array();
			$candidate_tags = is_array( $candidate_tags ) ? $candidate_tags : array();

			$shared_cats = array_intersect( $categories, $candidate_cats );
			$shared_tags = array_intersect( $tags, $candidate_tags );

			$score += count( $shared_cats ) * 1;
			$score += count( $shared_tags ) * 3;

			$candidate_words = $this->extractTitleWords( $candidate_titles[ $candidate_id ] );
			$shared_words    = array_intersect( $source_words, $candidate_words );

			foreach ( $shared_words as $word ) {
				$weight = $idf_weights[ $word ] ?? 0;
				$score += $weight;
			}

			if ( $score >= self::MIN_RELEVANCE_SCORE ) {
				$scored[ $candidate_id ] = $score;
			}
		}

		arsort( $scored );

		$top_ids = array_slice( array_keys( $scored ), 0, $limit, true );
		$related = array();

		foreach ( $top_ids as $rel_id ) {
			$content   = get_post_field( 'post_content', $rel_id );
			$content   = is_string( $content ) ? $content : '';
			$related[] = array(
				'id'      => $rel_id,
				'url'     => get_permalink( $rel_id ),
				'title'   => get_the_title( $rel_id ),
				'excerpt' => wp_trim_words( $content, 30, '...' ),
				'score'   => $scored[ $rel_id ],
			);
		}

		return $related;
	}

	private function findRelatedPosts( \WP_Post $post, array $categories, array $tags, int $limit ): array {
		$post_id      = (int) $post->ID;
		$source_title = get_the_title( $post_id );
		$related      = $this->discoverRelatedPosts( $post_id, $post->post_type, $source_title, $categories, $tags, $limit );

		/**
		 * Filter the ranked list of internal-linking candidates for a post.
		 *
		 * Core discovers candidates of the same post type on the same site
		 * that share categories or tags with the source post. The filter also
		 * runs when core discovers no candidates. A platform layer can inject
		 * additional candidates — for example, relevant targets on
		 * sibling sites of a multisite network (events, community, news) — so
		 * traffic can be routed toward forward surfaces rather than deepening a
		 * single-site silo. Returned candidates are re-sorted by `score` and
		 * capped at `$limit`.
		 *
		 * Each candidate is an associative array with:
		 *   - url     (string, required) Absolute URL to link to.
		 *   - title   (string, required) Human title of the target.
		 *   - score   (float,  optional) Relevance score; higher ranks higher.
		 *   - id      (int,    optional) Local post ID; 0 for off-site targets.
		 *   - excerpt (string, optional) Short summary for prompt context.
		 *
		 * Core stays network-agnostic: it never names specific sites. Any
		 * cross-site / forward-surface knowledge lives in the platform plugin
		 * that hooks this filter.
		 *
		 * @since 0.74.0
		 *
		 * @param array  $related      Ranked candidates discovered by core.
		 * @param int    $post_id      Source post being linked from.
		 * @param string $source_title Title of the source post.
		 * @param array  $categories   Source post category term IDs.
		 * @param array  $tags         Source post tag term IDs.
		 * @param int    $limit        Maximum candidates to return.
		 */
		$related = apply_filters(
			'datamachine_internal_linking_candidates',
			$related,
			$post_id,
			$source_title,
			$categories,
			$tags,
			$limit
		);

		return $this->normalizeCandidates( $related, $limit );
	}

	/**
	 * Normalize and re-rank the candidate list after filtering.
	 *
	 * Keeps only well-formed candidates (a non-empty url + title), backfills
	 * optional keys so downstream consumers never hit undefined indices,
	 * re-sorts by score descending, and caps to the requested limit.
	 *
	 * @param mixed $candidates Filtered candidate list (untrusted shape).
	 * @param int   $limit      Maximum candidates to return.
	 * @return array<int, array<string, mixed>>
	 */
	private function normalizeCandidates( $candidates, int $limit ): array {
		if ( ! is_array( $candidates ) ) {
			return array();
		}

		$normalized = array();
		foreach ( $candidates as $candidate ) {
			if ( ! is_array( $candidate ) ) {
				continue;
			}

			$url   = isset( $candidate['url'] ) ? esc_url_raw( (string) $candidate['url'] ) : '';
			$title = isset( $candidate['title'] ) ? trim( (string) $candidate['title'] ) : '';

			if ( '' === $url || '' === $title ) {
				continue;
			}

			$normalized[] = array(
				'id'      => isset( $candidate['id'] ) ? absint( $candidate['id'] ) : 0,
				'url'     => $url,
				'title'   => $title,
				'excerpt' => isset( $candidate['excerpt'] ) ? (string) $candidate['excerpt'] : '',
				'score'   => isset( $candidate['score'] ) ? (float) $candidate['score'] : 0.0,
			);
		}

		usort(
			$normalized,
			static fn( array $a, array $b ): int => $b['score'] <=> $a['score']
		);

		return array_slice( $normalized, 0, max( 0, $limit ) );
	}

	private function computeWordIDF( array $candidate_titles ): array {
		$total_docs = count( $candidate_titles );

		if ( $total_docs <= 1 ) {
			$all_words = array();
			foreach ( $candidate_titles as $title ) {
				foreach ( $this->extractTitleWords( $title ) as $word ) {
					$all_words[ $word ] = self::TITLE_WORD_MAX_WEIGHT;
				}
			}
			return $all_words;
		}

		$doc_frequency = array();
		foreach ( $candidate_titles as $title ) {
			$words = array_unique( $this->extractTitleWords( $title ) );
			foreach ( $words as $word ) {
				$doc_frequency[ $word ] = ( $doc_frequency[ $word ] ?? 0 ) + 1;
			}
		}

		$weights = array();
		$log_n   = log( $total_docs );

		foreach ( $doc_frequency as $word => $df ) {
			if ( $df >= $total_docs ) {
				$weights[ $word ] = 0.0;
			} else {
				$weights[ $word ] = round( self::TITLE_WORD_MAX_WEIGHT * log( $total_docs / $df ) / $log_n, 2 );
			}
		}

		return $weights;
	}

	private function extractTitleWords( string $title ): array {
		$stop_words = array(
			'the',
			'and',
			'for',
			'are',
			'but',
			'not',
			'you',
			'all',
			'can',
			'had',
			'her',
			'was',
			'one',
			'our',
			'out',
			'has',
			'his',
			'how',
			'its',
			'may',
			'new',
			'now',
			'old',
			'see',
			'way',
			'who',
			'did',
			'get',
			'let',
			'say',
			'she',
			'too',
			'use',
			'what',
			'when',
			'where',
			'which',
			'why',
			'will',
			'with',
			'this',
			'that',
			'from',
			'they',
			'been',
			'have',
			'many',
			'some',
			'them',
			'than',
			'each',
			'make',
			'like',
			'into',
			'over',
			'such',
			'your',
			'about',
			'their',
			'would',
			'could',
			'other',
			'these',
			'there',
			'after',
			'being',
		);

		$words = preg_split( '/[\s\-—:,.|]+/', strtolower( $title ) );
		$words = array_filter( false !== $words ? $words : array(), fn( $w ) => strlen( $w ) >= 3 );
		$words = array_diff( $words, $stop_words );

		return array_values( $words );
	}

	private function filterAlreadyLinked( array $related, string $post_content ): array {
		return array_values( array_filter( $related, function ( $item ) use ( $post_content ) {
			$url = preg_quote( $item['url'], '/' );
			return ! preg_match( '/' . $url . '/', $post_content );
		} ) );
	}
}

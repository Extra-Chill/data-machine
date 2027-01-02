<?php
/**
 * WP-CLI Taxonomy Command
 *
 * Wraps registered Taxonomy abilities for taxonomy term management.
 *
 * @package DataMachine\Cli\Commands
 * @since 0.41.0
 */

namespace DataMachine\Cli\Commands;

use WP_CLI;
use DataMachine\Abilities\Taxonomy\CreateTaxonomyTermAbility;
use DataMachine\Abilities\Taxonomy\MergeTermsAbility;
use DataMachine\Abilities\Taxonomy\TermAliasAbility;
use DataMachine\Cli\AbilityRunner;
use DataMachine\Cli\BaseCommand;

defined( 'ABSPATH' ) || exit;

/**
 * Taxonomy term management.
 *
 * @since 0.41.0
 */
class TaxonomyCommand extends BaseCommand {

	/**
	 * List taxonomy terms.
	 *
	 * ## OPTIONS
	 *
	 * --taxonomy=<taxonomy>
	 * : Taxonomy slug (category, post_tag, etc.).
	 *
	 * [--search=<search>]
	 * : Filter terms by name.
	 *
	 * [--parent=<parent>]
	 * : Parent term ID.
	 *
	 * [--number=<number>]
	 * : Maximum number of terms to return.
	 * ---
	 * default: 50
	 * ---
	 *
	 * [--offset=<offset>]
	 * : Number of terms to skip.
	 * ---
	 * default: 0
	 * ---
	 *
	 * [--orderby=<orderby>]
	 * : Order by field.
	 * ---
	 * default: name
	 * options:
	 *   - name
	 *   - slug
	 *   - term_id
	 *   - count
	 * ---
	 *
	 * [--order=<order>]
	 * : Sort order.
	 * ---
	 * default: ASC
	 * options:
	 *   - ASC
	 *   - DESC
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine taxonomy list --taxonomy=category
	 *     wp datamachine taxonomy list --taxonomy=post_tag --search=php
	 *     wp datamachine taxonomy list --taxonomy=category --format=json
	 *
	 * @subcommand list
	 */
	public function list_terms( array $args, array $assoc_args ): void {
		$taxonomy = $assoc_args['taxonomy'] ?? '';
		$format   = $assoc_args['format'] ?? 'table';

		if ( empty( $taxonomy ) ) {
			WP_CLI::error( 'Taxonomy is required (--taxonomy=<slug>).' );
			return;
		}

		$input = array(
			'taxonomy'   => $taxonomy,
			'hide_empty' => false,
			'number'     => (int) ( $assoc_args['number'] ?? 50 ),
			'offset'     => (int) ( $assoc_args['offset'] ?? 0 ),
			'orderby'    => $assoc_args['orderby'] ?? 'name',
			'order'      => $assoc_args['order'] ?? 'ASC',
		);

		if ( ! empty( $assoc_args['search'] ) ) {
			$input['search'] = $assoc_args['search'];
		}
		if ( isset( $assoc_args['parent'] ) ) {
			$input['parent'] = (int) $assoc_args['parent'];
		}

		$result = AbilityRunner::execute( 'datamachine/get-taxonomy-terms', $input );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return;
		}

		if ( 'json' === $format ) {
			WP_CLI::line( (string) wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}

		$terms = $result['terms'] ?? array();

		if ( empty( $terms ) ) {
			WP_CLI::warning( sprintf( 'No terms found in taxonomy "%s".', $taxonomy ) );
			return;
		}

		$items = array();
		foreach ( $terms as $term ) {
			$items[] = array(
				'term_id' => $term['term_id'] ?? '',
				'name'    => $term['name'] ?? '',
				'slug'    => $term['slug'] ?? '',
				'parent'  => $term['parent'] ?? 0,
				'count'   => $term['count'] ?? 0,
			);
		}

		$fields = array( 'term_id', 'name', 'slug', 'parent', 'count' );
		$this->format_items( $items, $fields, $assoc_args, 'term_id' );

		$total = $result['total'] ?? count( $items );
		$this->output_pagination( $input['offset'], count( $items ), $total, $format, 'terms' );
	}

	/**
	 * Create a taxonomy term.
	 *
	 * ## OPTIONS
	 *
	 * --name=<name>
	 * : Term name.
	 *
	 * --taxonomy=<taxonomy>
	 * : Taxonomy slug.
	 *
	 * [--parent=<parent>]
	 * : Parent term ID.
	 *
	 * [--slug=<slug>]
	 * : Term slug.
	 *
	 * [--description=<description>]
	 * : Term description.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine taxonomy create --name="New Category" --taxonomy=category
	 *     wp datamachine taxonomy create --name="Sub Cat" --taxonomy=category --parent=5
	 *
	 * @subcommand create
	 */
	public function create( array $args, array $assoc_args ): void {
		$name     = $assoc_args['name'] ?? '';
		$taxonomy = $assoc_args['taxonomy'] ?? '';
		$format   = $assoc_args['format'] ?? 'table';

		if ( empty( $name ) ) {
			WP_CLI::error( 'Term name is required (--name=<name>).' );
			return;
		}

		if ( empty( $taxonomy ) ) {
			WP_CLI::error( 'Taxonomy is required (--taxonomy=<slug>).' );
			return;
		}

		$input = array(
			'name'     => $name,
			'taxonomy' => $taxonomy,
		);

		if ( isset( $assoc_args['parent'] ) ) {
			$input['parent'] = (int) $assoc_args['parent'];
		}
		if ( isset( $assoc_args['slug'] ) ) {
			$input['slug'] = $assoc_args['slug'];
		}
		if ( isset( $assoc_args['description'] ) ) {
			$input['description'] = $assoc_args['description'];
		}

		$result = AbilityRunner::execute( CreateTaxonomyTermAbility::ABILITY_NAME, $input );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return;
		}

		WP_CLI::success( sprintf( 'Created term "%s" (ID: %d).', $result['term_name'] ?? $name, $result['term_id'] ?? 0 ) );

		if ( 'json' === $format ) {
			WP_CLI::line( (string) wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
		}
	}

	/**
	 * Update a taxonomy term.
	 *
	 * ## OPTIONS
	 *
	 * <term_id>
	 * : Term ID to update.
	 *
	 * --taxonomy=<taxonomy>
	 * : Taxonomy slug.
	 *
	 * [--name=<name>]
	 * : New term name.
	 *
	 * [--slug=<slug>]
	 * : New term slug.
	 *
	 * [--description=<description>]
	 * : New term description.
	 *
	 * [--parent=<parent>]
	 * : New parent term ID.
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine taxonomy update 5 --taxonomy=category --name="Renamed Category"
	 *     wp datamachine taxonomy update 5 --taxonomy=category --slug=renamed-cat
	 *
	 * @subcommand update
	 */
	public function update( array $args, array $assoc_args ): void {
		$term_id  = (int) ( $args[0] ?? 0 );
		$taxonomy = $assoc_args['taxonomy'] ?? '';

		if ( $term_id <= 0 ) {
			WP_CLI::error( 'Valid term ID is required.' );
			return;
		}

		if ( empty( $taxonomy ) ) {
			WP_CLI::error( 'Taxonomy is required (--taxonomy=<slug>).' );
			return;
		}

		$input = array(
			'term'     => (string) $term_id,
			'taxonomy' => $taxonomy,
		);

		if ( isset( $assoc_args['name'] ) ) {
			$input['name'] = $assoc_args['name'];
		}
		if ( isset( $assoc_args['slug'] ) ) {
			$input['slug'] = $assoc_args['slug'];
		}
		if ( isset( $assoc_args['description'] ) ) {
			$input['description'] = $assoc_args['description'];
		}
		if ( isset( $assoc_args['parent'] ) ) {
			$input['parent'] = (int) $assoc_args['parent'];
		}

		$result = AbilityRunner::execute( 'datamachine/update-taxonomy-term', $input );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return;
		}

		WP_CLI::success( sprintf( 'Updated term %d.', $term_id ) );
	}

	/**
	 * Delete a taxonomy term.
	 *
	 * ## OPTIONS
	 *
	 * <term_id>
	 * : Term ID to delete.
	 *
	 * --taxonomy=<taxonomy>
	 * : Taxonomy slug.
	 *
	 * [--yes]
	 * : Skip confirmation prompt.
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine taxonomy delete 5 --taxonomy=category
	 *     wp datamachine taxonomy delete 5 --taxonomy=category --yes
	 *
	 * @subcommand delete
	 */
	public function delete( array $args, array $assoc_args ): void {
		$term_id      = (int) ( $args[0] ?? 0 );
		$taxonomy     = $assoc_args['taxonomy'] ?? '';
		$skip_confirm = isset( $assoc_args['yes'] );

		if ( $term_id <= 0 ) {
			WP_CLI::error( 'Valid term ID is required.' );
			return;
		}

		if ( empty( $taxonomy ) ) {
			WP_CLI::error( 'Taxonomy is required (--taxonomy=<slug>).' );
			return;
		}

		if ( ! $skip_confirm ) {
			WP_CLI::confirm( sprintf( 'Delete term %d?', $term_id ) );
		}

		$result = AbilityRunner::execute( 'datamachine/delete-taxonomy-term', array(
			'term'     => (string) $term_id,
			'taxonomy' => $taxonomy,
		) );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return;
		}

		WP_CLI::success( sprintf( 'Deleted term %d.', $term_id ) );
	}

	/**
	 * Preview or merge duplicate taxonomy terms by ID.
	 *
	 * ## OPTIONS
	 *
	 * <source_id>...
	 * : Source term IDs.
	 *
	 * --into=<target_id>
	 * : Surviving term ID.
	 *
	 * --taxonomy=<taxonomy>
	 * : Taxonomy slug.
	 *
	 * [--apply]
	 * : Apply the merge. Without this flag no changes are made.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 */
	public function merge( array $args, array $assoc_args ): void {
		$parse_id = static fn( string $value ): int|false => filter_var( $value, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		$sources  = array_map( $parse_id, $args );
		$target   = $parse_id( $assoc_args['into'] );
		if ( false === $target || in_array( false, $sources, true ) ) {
			WP_CLI::error( 'Source and target must be positive term IDs.' );
			return;
		}
		$result = AbilityRunner::execute(
			MergeTermsAbility::ABILITY_NAME,
			array(
				'taxonomy'        => $assoc_args['taxonomy'],
				'source_term_ids' => $sources,
				'target_term_id'  => $target,
				'apply'           => true === ( $assoc_args['apply'] ?? false ),
			)
		);
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return;
		}

		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			WP_CLI::line( (string) wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
		} else {
			WP_CLI::log( sprintf( '%s into #%d (%s)', $result['apply'] ? 'Merge' : 'Dry run', $result['target']['term_id'], $result['target']['slug'] ) );
			$rows = array();
			foreach ( $result['sources'] as $source ) {
				foreach ( $source as $field => $value ) {
					$rows[] = array(
						'source' => $source['term_id'],
						'field'  => $field,
						'value'  => is_string( $value ) ? $value : wp_json_encode( $value, JSON_UNESCAPED_SLASHES ),
					);
				}
			}
			$this->format_items( $rows, array( 'source', 'field', 'value' ), $assoc_args );
		}
		if ( ! $result['success'] ) {
			WP_CLI::halt( 1 );
		}
	}

	/**
	 * Add a recorded name for an existing term.
	 *
	 * ## OPTIONS
	 *
	 * <term_id>
	 * : Target term ID.
	 *
	 * <alias>
	 * : Name to record.
	 *
	 * --taxonomy=<taxonomy>
	 * : Taxonomy slug.
	 *
	 * @subcommand add-alias
	 */
	public function add_alias( array $args, array $assoc_args ): void {
		$result = $this->run_alias_ability( TermAliasAbility::ADD, $args, $assoc_args );
		WP_CLI::success( sprintf( 'Recorded alias "%s".', $result['alias'] ) );
	}

	/**
	 * List the recorded names for an existing term.
	 *
	 * ## OPTIONS
	 *
	 * <term_id>
	 * : Target term ID.
	 *
	 * --taxonomy=<taxonomy>
	 * : Taxonomy slug.
	 *
	 * [--format=<format>]
	 * : Output format (table or json).
	 *
	 * @subcommand list-aliases
	 */
	public function list_aliases( array $args, array $assoc_args ): void {
		$result = $this->run_alias_ability( TermAliasAbility::LIST_ALIASES, $args, $assoc_args );
		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			WP_CLI::line( (string) wp_json_encode( $result['aliases'] ) );
			return;
		}
		$items = array_map( static fn( $alias ) => array( 'alias' => $alias ), $result['aliases'] );
		\WP_CLI\Utils\format_items( 'table', $items, array( 'alias' ) );
	}

	/**
	 * Remove a recorded name from an existing term.
	 *
	 * ## OPTIONS
	 *
	 * <term_id>
	 * : Target term ID.
	 *
	 * <alias>
	 * : Name to remove.
	 *
	 * --taxonomy=<taxonomy>
	 * : Taxonomy slug.
	 *
	 * @subcommand remove-alias
	 */
	public function remove_alias( array $args, array $assoc_args ): void {
		$result = $this->run_alias_ability( TermAliasAbility::REMOVE, $args, $assoc_args );
		WP_CLI::success( $result['removed'] ? 'Alias removed.' : 'Alias was not recorded for this term.' );
	}

	private function run_alias_ability( string $ability, array $args, array $assoc_args ): array {
		$term_id = filter_var( $args[0] ?? '', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		if ( false === $term_id ) {
			WP_CLI::error( 'A positive term ID is required.' );
		}
		$input = array(
			'taxonomy' => $assoc_args['taxonomy'],
			'term_id'  => $term_id,
		);
		if ( isset( $args[1] ) ) {
			$input['alias'] = $args[1];
		}

		$result = AbilityRunner::execute( $ability, $input );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}
		return $result;
	}

	/**
	 * Resolve a term by ID, recorded alias, name, or slug.
	 *
	 * ## OPTIONS
	 *
	 * <identifier>
	 * : Term name, slug, or numeric ID.
	 *
	 * --taxonomy=<taxonomy>
	 * : Taxonomy slug.
	 *
	 * [--create]
	 * : Create the term if not found.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine taxonomy resolve "Uncategorized" --taxonomy=category
	 *     wp datamachine taxonomy resolve "New Tag" --taxonomy=post_tag --create
	 *     wp datamachine taxonomy resolve 42 --taxonomy=category
	 *
	 * @subcommand resolve
	 */
	public function resolve( array $args, array $assoc_args ): void {
		$identifier = $args[0] ?? '';
		$taxonomy   = $assoc_args['taxonomy'] ?? '';
		$create     = isset( $assoc_args['create'] );
		$format     = $assoc_args['format'] ?? 'table';

		if ( empty( $identifier ) ) {
			WP_CLI::error( 'Term identifier is required.' );
			return;
		}

		if ( empty( $taxonomy ) ) {
			WP_CLI::error( 'Taxonomy is required (--taxonomy=<slug>).' );
			return;
		}

		$result = AbilityRunner::execute( 'datamachine/resolve-term', array(
			'identifier' => (string) $identifier,
			'taxonomy'   => $taxonomy,
			'create'     => $create,
		) );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return;
		}

		if ( 'json' === $format ) {
			WP_CLI::line( (string) wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}

		$action = ! empty( $result['created'] ) ? 'Created' : 'Resolved';
		WP_CLI::success( sprintf( '%s term "%s".', $action, $result['name'] ) );
		WP_CLI::log( sprintf( 'Term ID:  %d', $result['term_id'] ) );
		WP_CLI::log( sprintf( 'Name:     %s', $result['name'] ) );
		WP_CLI::log( sprintf( 'Slug:     %s', $result['slug'] ) );
		WP_CLI::log( sprintf( 'Taxonomy: %s', $result['taxonomy'] ) );
		if ( ! empty( $result['alias_used'] ) ) {
			WP_CLI::log( 'Matched a recorded alias.' );
		}
	}
}

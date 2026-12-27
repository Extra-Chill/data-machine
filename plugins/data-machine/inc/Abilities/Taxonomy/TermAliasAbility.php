<?php
/**
 * Manage curated term aliases through the WordPress Abilities API.
 *
 * @package DataMachine\Abilities\Taxonomy
 */

namespace DataMachine\Abilities\Taxonomy;

use DataMachine\Abilities\AbilityRegistration;
use DataMachine\Core\WordPress\TermAliases;

defined( 'ABSPATH' ) || exit;

final class TermAliasAbility extends AbstractTaxonomyAbility {

	public const ADD          = 'datamachine/add-term-alias';
	public const LIST_ALIASES = 'datamachine/list-term-aliases';
	public const REMOVE       = 'datamachine/remove-term-alias';

	/**
	 * @param 'add'|'list'|'remove' $operation Alias operation to register.
	 */
	public function __construct( private string $operation ) {
		// Register the three definitions together so lifecycle de-duplication
		// does not treat them as the same AbstractTaxonomyAbility callback.
	}

	public static function register(): void {
		AbilityRegistration::on_abilities_api_init(
			static function (): void {
				foreach ( array( 'add', 'list', 'remove' ) as $operation ) {
					$ability = new self( $operation );
					wp_register_ability( $ability->getAbilityName(), $ability->getAbilityArgs() );
				}
			}
		);
	}

	protected function getAbilityName(): string {
		return match ( $this->operation ) {
			'add'    => self::ADD,
			'list'   => self::LIST_ALIASES,
			'remove' => self::REMOVE,
		};
	}

	protected function isReadOnly(): bool {
		return 'list' === $this->operation;
	}

	protected function getAbilityArgs(): array {
		$label = match ( $this->operation ) {
			'add'    => __( 'Add Term Alias', 'data-machine' ),
			'list'   => __( 'List Term Aliases', 'data-machine' ),
			'remove' => __( 'Remove Term Alias', 'data-machine' ),
		};
		$description = match ( $this->operation ) {
			'add'    => __( 'Record an alternate name that resolves to an existing term in this taxonomy.', 'data-machine' ),
			'list'   => __( 'List the recorded alternate names of an existing term.', 'data-machine' ),
			'remove' => __( 'Remove a recorded alternate name from an existing term.', 'data-machine' ),
		};
		$properties = array(
			'taxonomy' => array( 'type' => 'string' ),
			'term_id'  => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
		);
		if ( ! $this->isReadOnly() ) {
			$properties['alias'] = array(
				'type'      => 'string',
				'minLength' => 1,
			);
		}

		return array(
			'label'               => $label,
			'description'         => $description,
			'category'            => 'datamachine-taxonomy',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => $properties,
				'required'   => array_keys( $properties ),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'success' => array( 'type' => 'boolean' ),
					'alias'   => array( 'type' => 'string' ),
					'aliases' => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'removed' => array( 'type' => 'boolean' ),
				),
			),
			'execute_callback'    => array( $this, 'execute' ),
			'permission_callback' => array( $this, 'checkPermission' ),
			'meta'                => array( 'show_in_rest' => true ),
		);
	}

	public function execute( array $input ): array|\WP_Error {
		$taxonomy = trim( (string) ( $input['taxonomy'] ?? '' ) );
		$term_id  = (int) ( $input['term_id'] ?? 0 );
		$alias    = (string) ( $input['alias'] ?? '' );

		$result = match ( $this->operation ) {
			'add'    => TermAliases::add( $taxonomy, $term_id, $alias ),
			'list'   => TermAliases::get( $taxonomy, $term_id ),
			'remove' => TermAliases::remove( $taxonomy, $term_id, $alias ),
		};
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$key = match ( $this->operation ) {
			'add'    => 'alias',
			'list'   => 'aliases',
			'remove' => 'removed',
		};
		return array(
			'success' => true,
			$key      => $result,
		);
	}
}

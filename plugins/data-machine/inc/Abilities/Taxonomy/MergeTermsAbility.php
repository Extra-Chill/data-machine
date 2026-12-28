<?php
/**
 * Preview or merge duplicate taxonomy terms by ID.
 *
 * @package DataMachine\Abilities\Taxonomy
 */

namespace DataMachine\Abilities\Taxonomy;

use DataMachine\Abilities\PermissionHelper;
use DataMachine\Core\WordPress\TermMerge;

defined( 'ABSPATH' ) || exit;

final class MergeTermsAbility extends AbstractTaxonomyAbility {

	public const ABILITY_NAME = 'datamachine/merge-terms';

	protected function getAbilityName(): string {
		return self::ABILITY_NAME;
	}

	protected function getAbilityArgs(): array {
		$id = array(
			'type'    => 'integer',
			'minimum' => 1,
		);
		return array(
			'label'               => __( 'Merge Terms', 'data-machine' ),
			'description'         => __( 'Preview or apply a merge of duplicate taxonomy terms by ID.', 'data-machine' ),
			'category'            => 'datamachine-taxonomy',
			'input_schema'        => array(
				'type'       => 'object',
				'properties' => array(
					'taxonomy'        => array( 'type' => 'string' ),
					'source_term_ids' => array(
						'type'     => 'array',
						'minItems' => 1,
						'items'    => $id,
					),
					'target_term_id'  => $id,
					'apply'           => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
				'required'   => array( 'taxonomy', 'source_term_ids', 'target_term_id' ),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'success' => array( 'type' => 'boolean' ),
					'apply'   => array( 'type' => 'boolean' ),
					'target'  => array( 'type' => 'object' ),
					'sources' => array(
						'type'  => 'array',
						'items' => array( 'type' => 'object' ),
					),
				),
			),
			'execute_callback'    => array( $this, 'execute' ),
			'permission_callback' => array( $this, 'checkPermission' ),
			'meta'                => array( 'show_in_rest' => true ),
		);
	}

	/** A merge can change relationships on objects the caller cannot otherwise edit. */
	public function checkPermission( $input = null ): bool {
		return PermissionHelper::can_manage();
	}

	public function execute( array $input ): array|\WP_Error {
		$apply = $input['apply'] ?? false;
		return TermMerge::run(
			$input['taxonomy'],
			array_map( 'intval', $input['source_term_ids'] ),
			(int) $input['target_term_id'],
			true === $apply
		);
	}
}

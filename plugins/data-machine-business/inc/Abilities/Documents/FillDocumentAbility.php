<?php
/**
 * Fill a readable media-library Word template.
 *
 * @package DataMachineBusiness
 */

// phpcs:disable WordPress.Files.FileName -- PSR-4 class layout.

namespace DataMachineBusiness\Abilities\Documents;

use DataMachine\Abilities\AbilityRegistration;
use DataMachine\Abilities\PermissionHelper;

defined( 'ABSPATH' ) || exit;

/** Registers the Word template ability. */
final class FillDocumentAbility {

	/** Queue registration through the Abilities API. */
	public function __construct() {
		AbilityRegistration::on_abilities_api_init( array( $this, 'register' ) );
	}

	/** Register the input and output contract. */
	public function register(): void {
		wp_register_ability(
			'datamachine/fill-document',
			array(
				'label'               => __( 'Fill Document', 'data-machine-business' ),
				'description'         => __( 'Fill the {{fields}} of a Word template (.docx) from the media library and save the result as a new private file. All other wording stays the same. Returns the file path, which can be attached to an email draft, the template hash and the values used. Missing or unknown fields are errors that list the expected fields and their types.', 'data-machine-business' ),
				'category'            => 'datamachine-publishing',
				'input_schema'        => array(
					'type'                 => 'object',
					'required'             => array( 'attachment_id', 'values', 'filename' ),
					'properties'           => array(
						'attachment_id' => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => 'Media library ID of the template.',
						),
						'values'        => array(
							'type'                 => 'object',
							'description'          => 'Value of each field by name: text or a number, true or false for an optional section, and a list of objects for a repeating row.',
							'additionalProperties' => true,
						),
						'filename'      => array(
							'type'        => 'string',
							'description' => 'Output basename ending in .docx.',
						),
					),
					'additionalProperties' => false,
				),
				'output_schema'       => array( 'type' => 'object' ),
				'permission_callback' => array( $this, 'check_permission' ),
				'execute_callback'    => array( $this, 'execute' ),
				'meta'                => array(
					'show_in_rest'         => true,
					'sensitive_parameters' => array( 'values' ),
				),
			)
		);
	}

	/** Require WordPress read access to this attachment, including for agents. */
	public function check_permission( array $input ): bool {
		$id      = (int) ( $input['attachment_id'] ?? 0 );
		$user_id = PermissionHelper::acting_user_id();
		return $id > 0 && $user_id > 0 && 'attachment' === get_post_type( $id )
			&& user_can( $user_id, 'read_post', $id ) && PermissionHelper::can_wp_capability( 'read_post', $id );
	}

	/** Fill the authorized attachment, without sending it. */
	public function execute( array $input ): array|\WP_Error {
		if ( ! $this->check_permission( $input ) ) {
			return new \WP_Error( 'document_template_forbidden', 'You may not read this template attachment.' );
		}

		$source   = get_attached_file( (int) $input['attachment_id'] );
		$filename = $input['filename'] ?? '';
		$values   = $input['values'] ?? null;
		if ( ! is_string( $filename ) || ! preg_match( '/\A[a-z0-9][a-z0-9 _.-]{0,119}\.docx\z/i', $filename ) || str_starts_with( strtolower( $filename ), 'wp-config' ) || ! is_array( $values ) ) {
			return new \WP_Error( 'document_invalid_input', 'Provide a values object and a safe output basename ending in .docx.' );
		}

		return ( new DocumentFiller() )->fill( (string) $source, $values, $filename );
	}
}

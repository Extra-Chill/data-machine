<?php
/**
 * Shared Taxonomy Ability scaffolding.
 *
 * @package DataMachine\Abilities\Taxonomy
 */

namespace DataMachine\Abilities\Taxonomy;

use DataMachine\Abilities\PermissionHelper;

defined( 'ABSPATH' ) || exit;

abstract class AbstractTaxonomyAbility {

	public function __construct() {
		$this->registerAbility();
	}

	/**
	 * Ability name registered with the WordPress Abilities API.
	 *
	 * @return string
	 */
	abstract protected function getAbilityName(): string;

	/**
	 * Ability registration arguments.
	 *
	 * @return array
	 */
	abstract protected function getAbilityArgs(): array;

	/**
	 * Build a native Abilities API failure.
	 *
	 * @param string $code    Machine-readable error code.
	 * @param string $message Human-readable error message.
	 * @param int    $status  HTTP status for REST presentation.
	 * @return \WP_Error
	 */
	protected function abilityError( string $code, string $message, int $status = 400 ): \WP_Error {
		return new \WP_Error( $code, $message, array( 'status' => $status ) );
	}

	private function registerAbility(): void {
		$register_callback = function () {
			wp_register_ability( $this->getAbilityName(), $this->getAbilityArgs() );
		};

		\DataMachine\Abilities\AbilityRegistration::on_abilities_api_init( $register_callback );
	}

	/**
	 * Writes are the default, including resolve-with-create.
	 *
	 * @return bool
	 */
	protected function isReadOnly(): bool {
		return false;
	}

	/**
	 * Taxonomy capability property (on `$taxonomy->cap`) a write requires.
	 *
	 * Create and update map to `edit_terms`; delete overrides this with
	 * `delete_terms`.
	 *
	 * @return string
	 */
	protected function getTermCapability(): string {
		return 'edit_terms';
	}

	/**
	 * Check permission for taxonomy abilities.
	 *
	 * Reads require read_content. Writes are input-aware: the Abilities API
	 * passes the ability input to permission_callback, so the target
	 * taxonomy's own term capability (`cap->edit_terms` / `cap->delete_terms`)
	 * is checked through PermissionHelper::can_wp_capability(), which keeps
	 * the WP-CLI / Action Scheduler / agent-token-ceiling semantics. This lets
	 * editorial roles (e.g. editors holding manage_categories) manage terms
	 * without operator capabilities. can_manage() remains an allow path, and
	 * an unknown or missing taxonomy falls back to can_manage() only.
	 *
	 * @param mixed $input Ability input (array with `taxonomy`), if provided.
	 * @return bool True if user has permission.
	 */
	public function checkPermission( $input = null ): bool {
		if ( $this->isReadOnly() ) {
			return PermissionHelper::can( 'read_content' );
		}

		if ( PermissionHelper::can_manage() ) {
			return true;
		}

		$taxonomy = is_array( $input ) && isset( $input['taxonomy'] ) && is_string( $input['taxonomy'] )
			? $input['taxonomy']
			: '';
		if ( '' === $taxonomy || ! function_exists( 'get_taxonomy' ) ) {
			return false;
		}

		$tax_object = get_taxonomy( $taxonomy );
		if ( ! is_object( $tax_object ) || ! isset( $tax_object->cap ) ) {
			return false;
		}

		$cap_key    = $this->getTermCapability();
		$capability = $tax_object->cap->{$cap_key} ?? '';
		if ( ! is_string( $capability ) || '' === $capability ) {
			return false;
		}

		return PermissionHelper::can_wp_capability( $capability );
	}
}

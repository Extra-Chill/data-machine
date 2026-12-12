<?php
/**
 * Rewrap unfingerprinted credential envelopes in the shared auth option.
 *
 * @package DataMachine\Core\OAuth
 */

namespace DataMachine\Core\OAuth;

use DataMachine\Core\Database\Migrations\Migration;

defined( 'ABSPATH' ) || exit;

class AuthLegacyEnvelopeMigration extends Migration {

	public const ID = 'auth.legacy-envelopes';

	private const AUTH_OPTION = 'datamachine_auth_data';

	private const COUNTS_OPTION = 'datamachine_auth_legacy_envelopes_v1_counts';

	public function id(): string {
		return self::ID;
	}

	public function description(): string {
		return 'Rewrap legacy credential envelopes that the current auth key can decrypt.';
	}

	/** Show pending counts or the counts from the last successful rewrap. */
	public function inspect(): array {
		$result = BaseAuthProvider::upgrade_legacy_envelopes( $this->stored_data(), false );
		unset( $result['data'] );
		if ( $result['legacy_found'] > $result['undecryptable'] ) {
			return $result + array( 'status' => 'migration_required' );
		}

		$counts = get_site_option( self::COUNTS_OPTION, $result );
		return array(
			'legacy_found'  => (int) ( $counts['legacy_found'] ?? $result['legacy_found'] ),
			'rewrapped'     => (int) ( $counts['rewrapped'] ?? 0 ),
			'undecryptable' => (int) ( $counts['undecryptable'] ?? $result['undecryptable'] ),
			'status'        => 'complete',
		);
	}

	public function isComplete(): bool {
		return 'complete' === $this->inspect()['status'];
	}

	public function apply( int $limit ): array {
		// The auth option is a single migration entry; update it in one write.
		$result = BaseAuthProvider::upgrade_legacy_envelopes( $this->stored_data() );
		$data   = $result['data'];
		unset( $result['data'] );

		if ( $result['legacy_found'] > $result['rewrapped'] + $result['undecryptable'] ) {
			$result['rewrapped'] = 0;
			$result['error']     = 'Could not re-encrypt every recoverable credential.';
		} elseif ( $result['rewrapped'] > 0 ) {
			if ( update_site_option( self::AUTH_OPTION, $data ) ) {
				update_site_option( self::COUNTS_OPTION, $result );
			} else {
				$result['rewrapped'] = 0;
				$result['error']     = 'Could not update the stored credentials.';
			}
		}

		$result['success']  = ! isset( $result['error'] );
		$result['complete'] = $result['success'];
		return $result;
	}

	/** @return array<string, mixed> */
	private function stored_data(): array {
		$data = get_site_option( self::AUTH_OPTION, array() );
		return is_array( $data ) ? $data : array();
	}
}

<?php
/**
 * ContentActionHandlers Tests
 *
 * Validates that the three content abilities (edit_post_blocks,
 * replace_post_blocks, insert_content) stage previews through the unified
 * PendingActionStore lane and resolve correctly via
 * ResolvePendingActionAbility.
 *
 * @package DataMachine\Tests\Unit\Abilities\Content
 * @since   0.79.0
 */

namespace DataMachine\Tests\Unit\Abilities\Content;

use AgentsAPI\AI\Approvals\WP_Agent_Resolution_Actor;
use AgentsAPI\AI\WP_Agent_Execution_Principal;
use DataMachine\Abilities\Content\EditPostBlocksAbility;
use DataMachine\Abilities\Content\InsertContentAbility;
use DataMachine\Abilities\Content\ReplacePostBlocksAbility;
use DataMachine\Engine\AI\Actions\PendingActionStore;
use DataMachine\Engine\AI\Actions\PendingActionAuthorizationReceipt;
use DataMachine\Engine\AI\Actions\ResolvePendingActionAbility;
use WP_UnitTestCase;

class ContentActionHandlersTest extends WP_UnitTestCase {

	private int $admin_id;
	private int $post_id;

	public function set_up(): void {
		parent::set_up();

		$this->admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin_id );
		add_filter( 'agents_api_execution_principal', array( $this, 'resolution_principal' ) );

		$this->post_id = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_author'  => $this->admin_id,
				'post_content' => "<!-- wp:paragraph -->\n<p>Hello world.</p>\n<!-- /wp:paragraph -->",
			)
		);
	}

	public function tear_down(): void {
		remove_filter( 'agents_api_execution_principal', array( $this, 'resolution_principal' ) );
		parent::tear_down();
	}

	public function resolution_principal(): WP_Agent_Execution_Principal {
		return WP_Agent_Execution_Principal::user_session( get_current_user_id(), WP_Agent_Resolution_Actor::WORDPRESS_USER_AGENT_ID );
	}

	public function test_three_kinds_register_on_handlers_filter(): void {
		$handlers = apply_filters( 'datamachine_pending_action_handlers', array() );

		$this->assertArrayHasKey( 'edit_post_blocks', $handlers );
		$this->assertArrayHasKey( 'replace_post_blocks', $handlers );
		$this->assertArrayHasKey( 'insert_content', $handlers );

		foreach ( array( 'edit_post_blocks', 'replace_post_blocks', 'insert_content' ) as $kind ) {
			$this->assertIsCallable( $handlers[ $kind ]['apply'], "apply for {$kind}" );
			$this->assertIsCallable( $handlers[ $kind ]['can_resolve'], "can_resolve for {$kind}" );
		}
	}

	public function test_direct_callbacks_return_stable_native_errors(): void {
		$edit = EditPostBlocksAbility::execute( array() );
		$this->assertWPError( $edit );
		$this->assertSame( 'invalid_edit_post_id', $edit->get_error_code() );

		$replace = ReplacePostBlocksAbility::execute( array() );
		$this->assertWPError( $replace );
		$this->assertSame( 'invalid_replace_post_id', $replace->get_error_code() );

		$insert = InsertContentAbility::execute(
			array(
				'post_id'  => $this->post_id,
				'content'  => 'Content',
				'position' => 'sideways',
			)
		);
		$this->assertWPError( $insert );
		$this->assertSame( 'invalid_insert_position', $insert->get_error_code() );
	}

	public function test_edit_post_blocks_preview_stages_and_resolves(): void {
		$result = EditPostBlocksAbility::execute(
			array(
				'post_id' => $this->post_id,
				'edits'   => array(
					array(
						'block_index' => 0,
						'find'        => 'Hello world.',
						'replace'     => 'Hello cosmos.',
					),
				),
				'preview' => true,
			)
		);

		$this->assertTrue( $result['success'] );
		$this->assertTrue( $result['is_preview'] );
		$this->assertNotEmpty( $result['action_id'] );
		$this->assertStringStartsWith( 'act_', $result['action_id'] );
		$this->assertSame( 'edit_post_blocks', $result['kind'] );
		$this->assertIsArray( $result['preview'] );
		$this->assertSame( $result['action_id'], $result['preview']['actionId'] ?? null, 'preview_data.actionId should equal top-level action_id' );

		// Payload shape on disk.
		$payload = PendingActionStore::get( $result['action_id'] );
		$this->assertIsArray( $payload );
		$this->assertSame( 'edit_post_blocks', $payload['kind'] );
		$this->assertArrayNotHasKey( 'preview', $payload['apply_input'], 'apply_input must not carry preview flag' );
		$this->assertSame( $this->post_id, $payload['apply_input']['post_id'] );

		// Post content unchanged until resolution.
		$this->assertStringContainsString( 'Hello world.', get_post( $this->post_id )->post_content );

		// Accept.
		$resolution = ResolvePendingActionAbility::execute(
			array(
				'action_id' => $result['action_id'],
				'decision'  => 'accepted',
			)
		);

		$this->assertTrue( $resolution['success'] );
		$this->assertSame( 'accepted', $resolution['decision'] );
		$this->assertStringContainsString( 'Hello cosmos.', get_post( $this->post_id )->post_content );
		$this->assertNull( PendingActionStore::get( $result['action_id'] ), 'transient must be deleted post-resolution' );
	}

	public function test_edit_post_blocks_preview_rejects_without_applying(): void {
		$result = EditPostBlocksAbility::execute(
			array(
				'post_id' => $this->post_id,
				'edits'   => array(
					array(
						'block_index' => 0,
						'find'        => 'Hello world.',
						'replace'     => 'Goodbye.',
					),
				),
				'preview' => true,
			)
		);

		$this->assertTrue( $result['success'] );

		$resolution = ResolvePendingActionAbility::execute(
			array(
				'action_id' => $result['action_id'],
				'decision'  => 'rejected',
			)
		);

		$this->assertTrue( $resolution['success'] );
		$this->assertSame( 'rejected', $resolution['decision'] );
		$this->assertStringContainsString( 'Hello world.', get_post( $this->post_id )->post_content );
		$this->assertStringNotContainsString( 'Goodbye.', get_post( $this->post_id )->post_content );
		$this->assertNull( PendingActionStore::get( $result['action_id'] ) );
	}

	public function test_replace_post_blocks_preview_stages_and_resolves(): void {
		$result = ReplacePostBlocksAbility::execute(
			array(
				'post_id'      => $this->post_id,
				'replacements' => array(
					array(
						'block_index' => 0,
						'new_content' => 'Rewritten paragraph.',
					),
				),
				'preview'      => true,
			)
		);

		$this->assertTrue( $result['success'] );
		$this->assertSame( 'replace_post_blocks', $result['kind'] );
		$this->assertStringStartsWith( 'act_', $result['action_id'] );

		$payload = PendingActionStore::get( $result['action_id'] );
		$this->assertSame( 'replace_post_blocks', $payload['kind'] );
		$this->assertArrayNotHasKey( 'preview', $payload['apply_input'] );

		$resolution = ResolvePendingActionAbility::execute(
			array(
				'action_id' => $result['action_id'],
				'decision'  => 'accepted',
			)
		);

		$this->assertTrue( $resolution['success'] );
		$this->assertStringContainsString( 'Rewritten paragraph.', get_post( $this->post_id )->post_content );
	}

	public function test_insert_content_preview_stages_and_resolves(): void {
		$result = InsertContentAbility::execute(
			array(
				'post_id'  => $this->post_id,
				'content'  => 'Fresh insertion.',
				'position' => 'end',
				'preview'  => true,
			)
		);

		$this->assertTrue( $result['success'] );
		$this->assertSame( 'insert_content', $result['kind'] );
		$this->assertStringStartsWith( 'act_', $result['action_id'] );

		$payload = PendingActionStore::get( $result['action_id'] );
		$this->assertSame( 'insert_content', $payload['kind'] );
		$this->assertSame( 'end', $payload['apply_input']['position'] );

		$resolution = ResolvePendingActionAbility::execute(
			array(
				'action_id' => $result['action_id'],
				'decision'  => 'accepted',
			)
		);

		$this->assertTrue( $resolution['success'] );
		$this->assertStringContainsString( 'Fresh insertion.', get_post( $this->post_id )->post_content );
	}

	public function test_content_pending_mutators_require_exact_one_time_receipts_before_side_effects(): void {
		$handlers = apply_filters( 'datamachine_pending_action_handlers', array() );
		$original = "<!-- wp:paragraph -->\n<p>Hello world.</p>\n<!-- /wp:paragraph -->";

		foreach ( array( 'edit_post_blocks', 'replace_post_blocks', 'insert_content' ) as $kind ) {
			wp_update_post( array( 'ID' => $this->post_id, 'post_content' => $original ) );
			$apply = $handlers[ $kind ]['apply'];
			list( $input, $payload, $receipt ) = $this->claimed_content_action( $kind );

			$absent = $apply( $input, array( 'kind' => $kind, 'workspace' => array() ), array() );
			$this->assertWPError( $absent, "{$kind} rejects an absent receipt" );
			$this->assertSame( $original, get_post( $this->post_id )->post_content, "{$kind} absent receipt has zero post side effects" );

			$mismatched = $input;
			if ( 'edit_post_blocks' === $kind ) {
				$mismatched['edits'][0]['replace'] = 'Mismatched edit.';
			} elseif ( 'replace_post_blocks' === $kind ) {
				$mismatched['replacements'][0]['new_content'] = 'Mismatched replacement.';
			} else {
				$mismatched['content'] = 'Mismatched insertion.';
			}
			$mismatch_result = $apply( $mismatched, $payload, $receipt );
			$this->assertWPError( $mismatch_result, "{$kind} rejects mismatched input" );
			$this->assertSame( 'authorization_receipt_mismatch', $mismatch_result->get_error_code() );
			$this->assertSame( $original, get_post( $this->post_id )->post_content, "{$kind} mismatch has zero post side effects" );

			$expired_claims               = $receipt['claims'];
			$expired_claims['expires_at'] = time() - 1;
			$expired_result = $apply( $input, $payload, $this->sign_receipt_claims( $expired_claims ) );
			$this->assertWPError( $expired_result, "{$kind} rejects an expired receipt" );
			$this->assertSame( 'authorization_receipt_expired', $expired_result->get_error_code() );
			$this->assertSame( $original, get_post( $this->post_id )->post_content, "{$kind} expiry has zero post side effects" );

			$success = $apply( $input, $payload, $receipt );
			$this->assertTrue( $success['success'], "{$kind} applies once" );
			$after_success = get_post( $this->post_id )->post_content;
			$this->assertNotSame( $original, $after_success );

			$replay = $apply( $input, $payload, $receipt );
			$this->assertWPError( $replay, "{$kind} rejects replay" );
			$this->assertSame( 'authorization_receipt_consumed', $replay->get_error_code() );
			$this->assertSame( $after_success, get_post( $this->post_id )->post_content, "{$kind} replay has zero duplicate post side effects" );
		}
	}

	public function test_consumed_receipt_crash_policy_blocks_mutator_retry(): void {
		$handlers = apply_filters( 'datamachine_pending_action_handlers', array() );
		$apply    = $handlers['insert_content']['apply'];
		$original = get_post( $this->post_id )->post_content;
		list( $input, $payload, $receipt ) = $this->claimed_content_action( 'insert_content' );
		$subject   = (string) ( $payload['agent'] ?? $payload['creator'] ?? '' );
		$workspace = is_array( $payload['workspace'] ?? null ) ? $payload['workspace'] : array();

		$consumed = PendingActionAuthorizationReceipt::consume( $receipt, 'insert_content', 'insert_content', $input, $input, $subject, $workspace );
		$this->assertTrue( $consumed );
		$inspected = PendingActionStore::inspect( (string) $payload['action_id'] );
		$this->assertSame( 'applying', $inspected['status'] );
		$this->assertGreaterThan( 0, $inspected['receipt_consumed_at'] );

		$retry = $apply( $input, $payload, $receipt );
		$this->assertWPError( $retry );
		$this->assertSame( 'authorization_receipt_consumed', $retry->get_error_code() );
		$this->assertSame( $original, get_post( $this->post_id )->post_content );
		$this->assertNull( PendingActionStore::claim_for_resolution( (string) $payload['action_id'], 'user:' . $this->admin_id ), 'An ambiguous consumed claim cannot be acquired for automatic retry.' );
	}

	/** @return array{0:array<string,mixed>,1:array<string,mixed>,2:array<string,mixed>} */
	private function claimed_content_action( string $kind ): array {
		if ( 'edit_post_blocks' === $kind ) {
			$preview = EditPostBlocksAbility::execute(
				array(
					'post_id' => $this->post_id,
					'edits'   => array( array( 'block_index' => 0, 'find' => 'Hello world.', 'replace' => 'Authorized edit.' ) ),
					'preview' => true,
				)
			);
		} elseif ( 'replace_post_blocks' === $kind ) {
			$preview = ReplacePostBlocksAbility::execute(
				array(
					'post_id'      => $this->post_id,
					'replacements' => array( array( 'block_index' => 0, 'new_content' => 'Authorized replacement.' ) ),
					'preview'      => true,
				)
			);
		} else {
			$preview = InsertContentAbility::execute(
				array(
					'post_id'  => $this->post_id,
					'content'  => 'Authorized insertion.',
					'position' => 'end',
					'preview'  => true,
				)
			);
		}
		$payload = PendingActionStore::claim_for_resolution( (string) $preview['action_id'], 'user:' . $this->admin_id );
		$this->assertIsArray( $payload );

		return array(
			$payload['apply_input'],
			$payload,
			PendingActionAuthorizationReceipt::issue( $payload, 'user:' . $this->admin_id ),
		);
	}

	/** @param array<string,mixed> $claims */
	private function sign_receipt_claims( array $claims ): array {
		$encoded = rtrim( strtr( base64_encode( wp_json_encode( $claims ) ), '+/', '-_' ), '=' );
		$secret  = (string) get_option( PendingActionAuthorizationReceipt::OPTION_SECRET, '' );
		$signature = rtrim( strtr( base64_encode( hash_hmac( 'sha256', $encoded, $secret, true ) ), '+/', '-_' ), '=' );

		return array( 'token' => $encoded . '.' . $signature, 'claims' => $claims );
	}

	public function test_can_resolve_denies_unauthorized_user(): void {
		$result = EditPostBlocksAbility::execute(
			array(
				'post_id' => $this->post_id,
				'edits'   => array(
					array(
						'block_index' => 0,
						'find'        => 'Hello world.',
						'replace'     => 'Nope.',
					),
				),
				'preview' => true,
			)
		);

		$this->assertTrue( $result['success'] );

		// Log in as a subscriber who cannot edit the post.
		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $subscriber );

		$resolution = ResolvePendingActionAbility::execute(
			array(
				'action_id' => $result['action_id'],
				'decision'  => 'accepted',
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $resolution );
		$this->assertStringContainsString( 'permission', strtolower( $resolution->get_error_message() ) );

		// Post untouched because the apply never ran.
		wp_set_current_user( $this->admin_id );
		$this->assertStringContainsString( 'Hello world.', get_post( $this->post_id )->post_content );

		// Transient still present — can_resolve failures don't delete.
		$this->assertIsArray( PendingActionStore::get( $result['action_id'] ) );
	}

	public function test_canonical_preview_exposes_actionId_not_diffId(): void {
		$result = EditPostBlocksAbility::execute(
			array(
				'post_id' => $this->post_id,
				'edits'   => array(
					array(
						'block_index' => 0,
						'find'        => 'Hello world.',
						'replace'     => 'Hi.',
					),
				),
				'preview' => true,
			)
		);

		$preview_data = $result['preview'] ?? array();
		$this->assertIsArray( $preview_data );
		$this->assertArrayHasKey( 'actionId', $preview_data );
		$this->assertArrayNotHasKey( 'diffId', $preview_data );
		$this->assertSame( $result['action_id'], $preview_data['actionId'] );
	}

	public function test_resolved_pending_action_fires_hook_once(): void {
		$fired = 0;
		add_action(
			'datamachine_pending_action_resolved',
			static function () use ( &$fired ) {
				$fired++;
			}
		);

		$result = EditPostBlocksAbility::execute(
			array(
				'post_id' => $this->post_id,
				'edits'   => array(
					array(
						'block_index' => 0,
						'find'        => 'Hello world.',
						'replace'     => 'Hi.',
					),
				),
				'preview' => true,
			)
		);

		ResolvePendingActionAbility::execute(
			array(
				'action_id' => $result['action_id'],
				'decision'  => 'accepted',
			)
		);

		$this->assertSame( 1, $fired );
	}
}

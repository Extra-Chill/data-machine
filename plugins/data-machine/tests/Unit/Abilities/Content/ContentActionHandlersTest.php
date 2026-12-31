<?php
/**
 * ContentActionHandlers Tests
 *
 * The three content abilities (edit_post_blocks, replace_post_blocks,
 * insert_content) stage previews in the Agents API store and write the post
 * only when the action is accepted.
 *
 * @package DataMachine\Tests\Unit\Abilities\Content
 * @since   0.79.0
 */

namespace DataMachine\Tests\Unit\Abilities\Content;

use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action;
use AgentsAPI\AI\Approvals\WP_Agent_Resolution_Actor;
use AgentsAPI\AI\WP_Agent_Execution_Principal;
use DataMachine\Abilities\Content\EditPostBlocksAbility;
use DataMachine\Abilities\Content\InsertContentAbility;
use DataMachine\Abilities\Content\ReplacePostBlocksAbility;
use WP_UnitTestCase;

use function AgentsAPI\AI\Approvals\agents_get_pending_action_store;
use function AgentsAPI\AI\Approvals\agents_resolve_pending_action;

class ContentActionHandlersTest extends WP_UnitTestCase {

	private int $admin_id;
	private int $post_id;

	// Before each test's transaction, where WordPress would create it as a temporary table.
	public static function wpSetUpBeforeClass(): void {
		\AgentsAPI\AI\Approvals\agents_get_pending_action_store()->maybe_install_schema();
	}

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

	private function stored( string $action_id ): ?WP_Agent_Pending_Action {
		return agents_get_pending_action_store()->get( $action_id, true );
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
		$action = $this->stored( $result['action_id'] );
		$this->assertInstanceOf( WP_Agent_Pending_Action::class, $action );
		$this->assertSame( 'edit_post_blocks', $action->get_kind() );
		$this->assertSame( 'user:' . $this->admin_id, $action->get_creator() );
		$this->assertArrayNotHasKey( 'preview', $action->get_apply_input(), 'apply_input must not carry preview flag' );
		$this->assertSame( $this->post_id, $action->get_apply_input()['post_id'] );

		// Post content unchanged until resolution.
		$this->assertStringContainsString( 'Hello world.', get_post( $this->post_id )->post_content );

		// Accept.
		$resolution = agents_resolve_pending_action(
			array(
				'action_id' => $result['action_id'],
				'decision'  => 'accepted',
			)
		);

		$this->assertNotWPError( $resolution );
		$this->assertSame( 'accepted', $resolution['decision'] );
		$this->assertStringContainsString( 'Hello cosmos.', get_post( $this->post_id )->post_content );
		$this->assertSame( 'accepted', $this->stored( $result['action_id'] )->get_status() );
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

		$resolution = agents_resolve_pending_action(
			array(
				'action_id' => $result['action_id'],
				'decision'  => 'rejected',
			)
		);

		$this->assertNotWPError( $resolution );
		$this->assertSame( 'rejected', $resolution['decision'] );
		$this->assertStringContainsString( 'Hello world.', get_post( $this->post_id )->post_content );
		$this->assertStringNotContainsString( 'Goodbye.', get_post( $this->post_id )->post_content );
		$this->assertSame( 'rejected', $this->stored( $result['action_id'] )->get_status() );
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

		$action = $this->stored( $result['action_id'] );
		$this->assertSame( 'replace_post_blocks', $action->get_kind() );
		$this->assertArrayNotHasKey( 'preview', $action->get_apply_input() );

		$resolution = agents_resolve_pending_action(
			array(
				'action_id' => $result['action_id'],
				'decision'  => 'accepted',
			)
		);

		$this->assertNotWPError( $resolution );
		$this->assertStringContainsString( 'Rewritten paragraph.', get_post( $this->post_id )->post_content );
	}

	/**
	 * Each operation also fits the block that ends up at its index, so only the
	 * saved original can tell the blocks apart.
	 *
	 * @return array<string,array{class-string,string,array}>
	 */
	public static function staged_block_changes(): array {
		$replace = static fn( int $index ): array => array(
			'block_index' => $index,
			'new_content' => '<p>Rewritten.</p>',
		);
		$edit    = static fn( int $index ): array => array(
			'block_index' => $index,
			'find'        => 'paragraph',
			'replace'     => 'rewrite',
		);

		return array(
			'replace'                 => array( ReplacePostBlocksAbility::class, 'replacements', array( $replace( 1 ) ) ),
			'replace, one unaffected' => array( ReplacePostBlocksAbility::class, 'replacements', array( $replace( 0 ), $replace( 1 ) ) ),
			'edit'                    => array( EditPostBlocksAbility::class, 'edits', array( $edit( 1 ) ) ),
			'edit, one unaffected'    => array( EditPostBlocksAbility::class, 'edits', array( $edit( 0 ), $edit( 1 ) ) ),
		);
	}

	/**
	 * @dataProvider staged_block_changes
	 */
	public function test_approval_is_refused_when_a_block_was_inserted_above( string $ability, string $key, array $operations ): void {
		$first    = '<!-- wp:paragraph --><p>First paragraph.</p><!-- /wp:paragraph -->';
		$second   = '<!-- wp:paragraph --><p>Second paragraph.</p><!-- /wp:paragraph -->';
		$inserted = '<!-- wp:paragraph --><p>Inserted paragraph.</p><!-- /wp:paragraph -->';
		wp_update_post( array(
			'ID'           => $this->post_id,
			'post_content' => $first . $second,
		) );

		$staged = $ability::execute( array(
			'post_id' => $this->post_id,
			$key      => $operations,
			'preview' => true,
		) );
		$this->assertNotWPError( $staged );

		wp_update_post( array(
			'ID'           => $this->post_id,
			'post_content' => $first . $inserted . $second,
		) );

		$resolution = agents_resolve_pending_action( array(
			'action_id' => $staged['action_id'],
			'decision'  => 'accepted',
		) );

		$this->assertSame( $first . $inserted . $second, get_post( $this->post_id )->post_content );
		$this->assertWPError( $resolution );
		$this->assertStringContainsString( 'Block 1 does not match the original', $resolution->get_error_message() );
		$this->assertSame( 'failed', $this->stored( $staged['action_id'] )->get_status() );
	}

	/**
	 * @dataProvider staged_block_changes
	 */
	public function test_approval_applies_every_operation_when_the_blocks_are_unchanged( string $ability, string $key, array $operations ): void {
		$content = '<!-- wp:paragraph --><p>First paragraph.</p><!-- /wp:paragraph --><!-- wp:paragraph --><p>Second paragraph.</p><!-- /wp:paragraph -->';
		wp_update_post( array(
			'ID'           => $this->post_id,
			'post_content' => $content,
		) );

		$staged = $ability::execute( array(
			'post_id' => $this->post_id,
			$key      => $operations,
			'preview' => true,
		) );
		$this->assertNotWPError( $staged );

		$resolution = agents_resolve_pending_action( array(
			'action_id' => $staged['action_id'],
			'decision'  => 'accepted',
		) );

		$this->assertNotWPError( $resolution );
		$this->assertSame( count( $operations ), preg_match_all( '/rewrit/i', get_post( $this->post_id )->post_content ) );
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

		$action = $this->stored( $result['action_id'] );
		$this->assertSame( 'insert_content', $action->get_kind() );
		$this->assertSame( 'end', $action->get_apply_input()['position'] );

		$resolution = agents_resolve_pending_action(
			array(
				'action_id' => $result['action_id'],
				'decision'  => 'accepted',
			)
		);

		$this->assertNotWPError( $resolution );
		$this->assertStringContainsString( 'Fresh insertion.', get_post( $this->post_id )->post_content );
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

		$resolution = agents_resolve_pending_action(
			array(
				'action_id' => $result['action_id'],
				'decision'  => 'accepted',
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $resolution );

		// Post untouched because the apply never ran.
		wp_set_current_user( $this->admin_id );
		$this->assertStringContainsString( 'Hello world.', get_post( $this->post_id )->post_content );

		$this->assertSame( 'pending', $this->stored( $result['action_id'] )->get_status() );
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
			'wp_agent_pending_action_resolved',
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

		agents_resolve_pending_action(
			array(
				'action_id' => $result['action_id'],
				'decision'  => 'accepted',
			)
		);

		$this->assertSame( 1, $fired );
	}
}

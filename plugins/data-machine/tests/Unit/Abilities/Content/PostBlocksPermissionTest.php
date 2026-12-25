<?php
/**
 * Per-post authorization for the block-content abilities.
 *
 * get-post-blocks, edit-post-blocks and replace-post-blocks are gated by
 * WordPress `edit_post` on the target post (evaluated on the owning blog),
 * not by Data Machine operator capabilities.
 *
 * @package DataMachine\Tests\Unit\Abilities\Content
 * @see https://github.com/Extra-Chill/data-machine/issues/4352
 */

namespace DataMachine\Tests\Unit\Abilities\Content;

use AgentsAPI\AI\Approvals\WP_Agent_Resolution_Actor;
use AgentsAPI\AI\WP_Agent_Execution_Principal;
use DataMachine\Abilities\Content\EditPostBlocksAbility;
use DataMachine\Abilities\Content\GetPostBlocksAbility;
use DataMachine\Abilities\Content\PostBlocksPermission;
use DataMachine\Abilities\Content\ReplacePostBlocksAbility;
use DataMachine\Abilities\PermissionHelper;
use WP_UnitTestCase;

use function AgentsAPI\AI\Approvals\agents_resolve_pending_action;

class PostBlocksPermissionTest extends WP_UnitTestCase {

	private const ABILITIES = array(
		'datamachine/get-post-blocks',
		'datamachine/edit-post-blocks',
		'datamachine/replace-post-blocks',
	);

	private const CONTENT = "<!-- wp:paragraph -->\n<p>Hello world.</p>\n<!-- /wp:paragraph -->";

	private int $owner_id;
	private int $post_id;

	// Before each test's transaction, where WordPress would create it as a temporary table.
	public static function wpSetUpBeforeClass(): void {
		\AgentsAPI\AI\Approvals\agents_get_pending_action_store()->maybe_install_schema();
	}

	public function set_up(): void {
		parent::set_up();

		new GetPostBlocksAbility();
		new EditPostBlocksAbility();
		new ReplacePostBlocksAbility();

		$this->owner_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->post_id  = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_author'  => $this->owner_id,
				'post_content' => self::CONTENT,
			)
		);
	}

	public function tear_down(): void {
		remove_filter( 'agents_api_execution_principal', array( $this, 'resolution_principal' ) );
		PermissionHelper::clear_agent_context();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	public function resolution_principal(): WP_Agent_Execution_Principal {
		return WP_Agent_Execution_Principal::user_session( get_current_user_id(), WP_Agent_Resolution_Actor::WORDPRESS_USER_AGENT_ID );
	}

	private function login_as( string $role ): int {
		$user_id = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $user_id );
		return $user_id;
	}

	private function input_for( string $slug, int $post_id, array $extra = array() ): array {
		$input = array( 'post_id' => $post_id );
		if ( 'datamachine/edit-post-blocks' === $slug ) {
			$input['edits'] = array(
				array(
					'block_index' => 0,
					'find'        => 'Hello',
					'replace'     => 'Howdy',
				),
			);
		} elseif ( 'datamachine/replace-post-blocks' === $slug ) {
			$input['replacements'] = array(
				array(
					'block_index' => 0,
					'new_content' => "<!-- wp:paragraph -->\n<p>Replaced.</p>\n<!-- /wp:paragraph -->",
				),
			);
		}

		return array_merge( $input, $extra );
	}

	private function check( string $slug, array $input ) {
		$ability = wp_get_ability( $slug );
		$this->assertNotNull( $ability, "{$slug} must be registered" );
		return $ability->check_permissions( $input );
	}

	public function test_abilities_use_post_blocks_permission_callback(): void {
		$this->login_as( 'editor' );
		foreach ( self::ABILITIES as $slug ) {
			$this->assertTrue( $this->check( $slug, $this->input_for( $slug, $this->post_id ) ), $slug );
		}
	}

	public function test_editor_can_get_edit_and_replace_post_they_can_edit(): void {
		$editor = $this->login_as( 'editor' );
		$this->assertFalse( PermissionHelper::can_manage() );
		$this->assertTrue( user_can( $editor, 'edit_post', $this->post_id ) );

		foreach ( self::ABILITIES as $slug ) {
			$this->assertTrue( PostBlocksPermission::check( $this->input_for( $slug, $this->post_id ) ), $slug );
		}

		$get = GetPostBlocksAbility::execute( array( 'post_id' => $this->post_id ) );
		$this->assertTrue( $get['success'] );

		$edit = EditPostBlocksAbility::execute( $this->input_for( 'datamachine/edit-post-blocks', $this->post_id ) );
		$this->assertTrue( $edit['success'] );
		$this->assertStringContainsString( 'Howdy world.', get_post( $this->post_id )->post_content );

		$replace = ReplacePostBlocksAbility::execute( $this->input_for( 'datamachine/replace-post-blocks', $this->post_id ) );
		$this->assertTrue( $replace['success'] );
		$this->assertStringContainsString( 'Replaced.', get_post( $this->post_id )->post_content );
	}

	public function test_author_denied_on_another_users_published_post(): void {
		$author = $this->login_as( 'author' );
		$this->assertFalse( user_can( $author, 'edit_post', $this->post_id ) );

		foreach ( self::ABILITIES as $slug ) {
			$this->assertFalse( PostBlocksPermission::check( $this->input_for( $slug, $this->post_id ) ), $slug );
			$this->assertNotTrue( $this->check( $slug, $this->input_for( $slug, $this->post_id ) ), $slug );
		}

		$own_post = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_author'  => $author,
				'post_content' => self::CONTENT,
			)
		);
		$this->assertTrue( PostBlocksPermission::check( array( 'post_id' => $own_post ) ) );
	}

	public function test_subscriber_denied(): void {
		$this->login_as( 'subscriber' );

		foreach ( self::ABILITIES as $slug ) {
			$this->assertFalse( PostBlocksPermission::check( $this->input_for( $slug, $this->post_id ) ), $slug );
		}
	}

	public function test_logged_out_denied(): void {
		wp_set_current_user( 0 );
		$this->assertFalse( PostBlocksPermission::check( array( 'post_id' => $this->post_id ) ) );
	}

	public function test_admin_unchanged(): void {
		$this->login_as( 'administrator' );
		$this->assertTrue( PermissionHelper::can_manage() );

		foreach ( self::ABILITIES as $slug ) {
			$this->assertTrue( PostBlocksPermission::check( $this->input_for( $slug, $this->post_id ) ), $slug );
			$this->assertTrue( PostBlocksPermission::check( array() ), $slug );
		}
	}

	public function test_missing_or_nonexistent_post_defers_to_input_validation(): void {
		$this->login_as( 'subscriber' );

		$this->assertTrue( PostBlocksPermission::check( null ) );
		$this->assertTrue( PostBlocksPermission::check( array() ) );
		$this->assertTrue( PostBlocksPermission::check( array( 'post_id' => 0 ) ) );
		$this->assertTrue( PostBlocksPermission::check( array( 'post_id' => 'abc' ) ) );
		$this->assertTrue( PostBlocksPermission::check( array( 'post_id' => 999999 ) ) );

		$result = GetPostBlocksAbility::execute( array( 'post_id' => 999999 ) );
		$this->assertWPError( $result );
	}

	public function test_apply_recheck_requires_edit_post_for_acting_user(): void {
		$this->login_as( 'author' );
		$denied = PostBlocksPermission::authorize_apply( array( 'post_id' => $this->post_id ) );
		$this->assertWPError( $denied );
		$this->assertSame( 'datamachine_forbidden', $denied->get_error_code() );

		$missing = PostBlocksPermission::authorize_apply( array() );
		$this->assertWPError( $missing );

		$this->login_as( 'editor' );
		$this->assertTrue( PostBlocksPermission::authorize_apply( array( 'post_id' => $this->post_id ) ) );
	}

	public function test_editor_can_stage_and_accept_edit_preview(): void {
		$this->login_as( 'editor' );
		add_filter( 'agents_api_execution_principal', array( $this, 'resolution_principal' ) );

		$input            = $this->input_for( 'datamachine/edit-post-blocks', $this->post_id );
		$input['preview'] = true;
		$staged           = EditPostBlocksAbility::execute( $input );
		$this->assertTrue( $staged['success'] );
		$this->assertNotEmpty( $staged['action_id'] );

		$resolution = agents_resolve_pending_action(
			array(
				'action_id' => $staged['action_id'],
				'decision'  => 'accepted',
			)
		);

		$this->assertNotWPError( $resolution );
		$this->assertStringContainsString( 'Howdy world.', get_post( $this->post_id )->post_content );
	}

	public function test_deferred_apply_denied_after_edit_capability_revoked(): void {
		$editor = $this->login_as( 'editor' );
		add_filter( 'agents_api_execution_principal', array( $this, 'resolution_principal' ) );

		$input            = $this->input_for( 'datamachine/replace-post-blocks', $this->post_id );
		$input['preview'] = true;
		$staged           = ReplacePostBlocksAbility::execute( $input );
		$this->assertTrue( $staged['success'] );

		// Demote before the accept: the author cannot edit another user's post.
		get_user_by( 'id', $editor )->set_role( 'author' );
		wp_set_current_user( 0 );
		wp_set_current_user( $editor );

		$resolution = agents_resolve_pending_action(
			array(
				'action_id' => $staged['action_id'],
				'decision'  => 'accepted',
			)
		);

		$this->assertWPError( $resolution, 'Accept must be refused.' );
		$this->assertStringNotContainsString( 'Replaced.', get_post( $this->post_id )->post_content );
	}

	public function test_user_without_role_on_target_blog_denied(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite test suite is not active.' );
		}

		$blog_id = self::factory()->blog->create();
		switch_to_blog( $blog_id );
		$remote_post = self::factory()->post->create(
			array(
				'post_status'  => 'publish',
				'post_author'  => $this->owner_id,
				'post_content' => self::CONTENT,
			)
		);
		restore_current_blog();

		// Editor on the main site only — no role on $blog_id.
		$this->login_as( 'editor' );
		foreach ( self::ABILITIES as $slug ) {
			$input = $this->input_for( $slug, $remote_post, array( 'blog_id' => $blog_id ) );
			$this->assertFalse( PostBlocksPermission::check( $input ), $slug );
		}
		$this->assertWPError(
			PostBlocksPermission::authorize_apply(
				array(
					'post_id' => $remote_post,
					'blog_id' => $blog_id,
				)
			)
		);

		// Same user granted editor on the target blog is allowed there.
		add_user_to_blog( $blog_id, get_current_user_id(), 'editor' );
		foreach ( self::ABILITIES as $slug ) {
			$input = $this->input_for( $slug, $remote_post, array( 'blog_id' => $blog_id ) );
			$this->assertTrue( PostBlocksPermission::check( $input ), $slug );
		}
	}
}

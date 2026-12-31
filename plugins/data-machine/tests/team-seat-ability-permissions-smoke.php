<?php
/**
 * Smoke test: team seats (editor + use_tools, no manage_*) can do editorial
 * taxonomy work and access their own user memory, but not operator surfaces.
 *
 * Run with: php tests/team-seat-ability-permissions-smoke.php
 *
 * @package DataMachine\Tests
 */

namespace DataMachine\Engine\AI {
	class MemoryFileRegistry {
		public const LAYER_SHARED    = 'shared';
		public const LAYER_AGENT     = 'agent';
		public const LAYER_USER      = 'user';
		public const LAYER_PRINCIPAL = 'principal';
		public const LAYER_NETWORK   = 'network';
	}
}

namespace DataMachine\Core\FilesRepository {
	class AgentMemory {
		public static function filename_error( string $filename ): ?string {
			return str_contains( $filename, '..' ) ? 'invalid' : null;
		}
		public static function is_valid_filename( string $filename ): bool {
			return null === self::filename_error( $filename );
		}
		public static function resolve_layer_for( string $filename ): string {
			$map = array(
				'USER_MEMORY.md' => 'principal',
				'USER.md'        => 'user',
				'SOUL.md'        => 'agent',
				'MEMORY.md'      => 'agent',
				'SITE.md'        => 'shared',
			);
			return $map[ $filename ] ?? 'agent';
		}
	}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	$GLOBALS['tsp_user'] = 0;
	$GLOBALS['tsp_caps'] = array();

	function is_user_logged_in(): bool {
		return $GLOBALS['tsp_user'] > 0;
	}
	function get_current_user_id(): int {
		return $GLOBALS['tsp_user'];
	}
	function user_can( $user_id, string $cap, ...$args ): bool {
		return in_array( $cap, $GLOBALS['tsp_caps'][ $user_id ] ?? array(), true );
	}
	function doing_action( $hook = null ): bool {
		return false;
	}
	function apply_filters( $hook, $value ) {
		return $value;
	}
	if ( ! class_exists( 'WP_Taxonomy' ) ) {
		// Minimal stand-in for core's WP_Taxonomy (name + cap object).
		class WP_Taxonomy {
			public $name;
			public $cap;
		}
	}
	function get_taxonomy( string $taxonomy ) {
		if ( 'category' !== $taxonomy ) {
			return false;
		}
		$tax       = new WP_Taxonomy();
		$tax->name = 'category';
		$tax->cap  = (object) array(
			'manage_terms' => 'manage_categories',
			'edit_terms'   => 'manage_categories',
			'delete_terms' => 'delete_categories_custom',
			'assign_terms' => 'edit_posts',
		);
		return $tax;
	}

	require_once dirname( __DIR__ ) . '/inc/Core/Network/Network.php';
	require dirname( __DIR__ ) . '/inc/Abilities/PermissionHelper.php';
	require dirname( __DIR__ ) . '/inc/Abilities/Taxonomy/AbstractTaxonomyAbility.php';
	require dirname( __DIR__ ) . '/inc/Abilities/Taxonomy/CreateTaxonomyTermAbility.php';
	require dirname( __DIR__ ) . '/inc/Abilities/Taxonomy/UpdateTaxonomyTermAbility.php';
	require dirname( __DIR__ ) . '/inc/Abilities/Taxonomy/DeleteTaxonomyTermAbility.php';
	require dirname( __DIR__ ) . '/inc/Abilities/AgentMemoryAbilities.php';
	require dirname( __DIR__ ) . '/inc/Abilities/Publish/PublishWordPressAbility.php';

	use DataMachine\Abilities\AgentMemoryAbilities;
	use DataMachine\Abilities\PermissionHelper;

	$failures = 0;
	$check    = static function ( bool $cond, string $msg ) use ( &$failures ): void {
		if ( ! $cond ) {
			++$failures;
			fwrite( STDERR, "FAIL: {$msg}\n" );
			return;
		}
		echo "PASS: {$msg}\n";
	};

	$make = static function ( string $class ) {
		return ( new \ReflectionClass( $class ) )->newInstanceWithoutConstructor();
	};

	$create  = $make( \DataMachine\Abilities\Taxonomy\CreateTaxonomyTermAbility::class );
	$update  = $make( \DataMachine\Abilities\Taxonomy\UpdateTaxonomyTermAbility::class );
	$delete  = $make( \DataMachine\Abilities\Taxonomy\DeleteTaxonomyTermAbility::class );
	$publish = $make( \DataMachine\Abilities\Publish\PublishWordPressAbility::class );

	$editor_caps = array( 'read', 'edit_posts', 'publish_posts', 'manage_categories', 'datamachine_use_tools', 'datamachine_create_own_agent' );

	$GLOBALS['tsp_caps'] = array(
		10 => $editor_caps,                                                  // Team seat editor.
		11 => array_merge( $editor_caps, array( 'delete_categories_custom' ) ), // Editor with delete_terms.
		20 => array( 'read' ),                                               // Subscriber.
		1  => array( 'read', 'manage_options' ),                             // Administrator.
		5  => array( 'read', 'datamachine_manage_flows' ),                   // Operator.
	);

	$cat = array(
		'taxonomy' => 'category',
		'name'     => 'Shoegaze',
	);

	// --- Taxonomy writes ------------------------------------------------------
	$GLOBALS['tsp_user'] = 10;
	$check( ! PermissionHelper::can_manage(), 'team seat editor is not an operator' );
	$check( $create->checkPermission( $cat ), 'editor with manage_categories can create a category term' );
	$check( $update->checkPermission( $cat ), 'editor with manage_categories can update a category term' );
	$check( ! $delete->checkPermission( $cat ), 'editor without delete_terms cap cannot delete a category term' );
	$check( ! $create->checkPermission( array( 'taxonomy' => 'nope' ) ), 'unknown taxonomy falls back to can_manage() (denied)' );
	$check( ! $create->checkPermission( null ), 'missing input falls back to can_manage() (denied)' );
	$check( ! $create->checkPermission( array() ), 'missing taxonomy falls back to can_manage() (denied)' );

	$GLOBALS['tsp_user'] = 11;
	$check( $delete->checkPermission( $cat ), 'editor holding delete_terms cap can delete a category term' );

	$GLOBALS['tsp_user'] = 20;
	$check( ! $create->checkPermission( $cat ), 'subscriber cannot create a category term' );
	$check( ! $update->checkPermission( $cat ), 'subscriber cannot update a category term' );
	$check( ! $delete->checkPermission( $cat ), 'subscriber cannot delete a category term' );

	$GLOBALS['tsp_user'] = 0;
	$check( ! $create->checkPermission( $cat ), 'logged-out request cannot create a term' );

	$GLOBALS['tsp_user'] = 5;
	$check( $create->checkPermission( array( 'taxonomy' => 'nope' ) ), 'operator keeps can_manage() allow path for unknown taxonomy' );
	$check( $delete->checkPermission( $cat ), 'operator can delete terms via can_manage()' );

	$GLOBALS['tsp_user'] = 1;
	$check( $create->checkPermission( $cat ), 'administrator can create terms' );

	// --- Own user memory ------------------------------------------------------
	$GLOBALS['tsp_user'] = 10;
	$check( AgentMemoryAbilities::checkMemoryPermission( array( 'file' => 'USER_MEMORY.md' ) ), 'use_tools user may access own USER_MEMORY.md (user_id omitted)' );
	$check( AgentMemoryAbilities::checkMemoryPermission( array( 'file' => 'USER_MEMORY.md', 'user_id' => 0 ) ), 'use_tools user may access own USER_MEMORY.md (user_id 0)' );
	$check(
		AgentMemoryAbilities::checkMemoryPermission(
			array(
				'file'    => 'USER_MEMORY.md',
				'user_id' => 10,
				'section' => 'Prefs',
				'content' => 'x',
				'mode'    => 'set',
			)
		),
		'use_tools user may write own USER_MEMORY.md (user_id = self)'
	);
	$check( AgentMemoryAbilities::checkMemoryPermission( array( 'file' => 'USER.md', 'user_id' => 10 ) ), 'use_tools user may access own USER.md (user layer)' );
	$check( ! AgentMemoryAbilities::checkMemoryPermission( array( 'file' => 'USER_MEMORY.md', 'user_id' => 11 ) ), 'use_tools user is refused for another user_id' );
	$check( ! AgentMemoryAbilities::checkMemoryPermission( array( 'file' => 'MEMORY.md' ) ), 'use_tools user is refused for MEMORY.md' );
	$check( ! AgentMemoryAbilities::checkMemoryPermission( array( 'file' => 'SOUL.md' ) ), 'use_tools user is refused for SOUL.md' );
	$check( ! AgentMemoryAbilities::checkMemoryPermission( array( 'file' => 'SITE.md' ) ), 'use_tools user is refused for shared-layer files' );
	$check( ! AgentMemoryAbilities::checkMemoryPermission( array() ), 'default file (MEMORY.md) is refused for a team seat' );
	$check( ! AgentMemoryAbilities::checkMemoryPermission( null ), 'null input is refused for a team seat' );

	$GLOBALS['tsp_user'] = 20;
	$check( ! AgentMemoryAbilities::checkMemoryPermission( array( 'file' => 'USER_MEMORY.md' ) ), 'subscriber without use_tools is refused own USER_MEMORY.md' );

	$GLOBALS['tsp_user'] = 0;
	$check( ! AgentMemoryAbilities::checkMemoryPermission( array( 'file' => 'USER_MEMORY.md' ) ), 'logged-out request is refused USER_MEMORY.md' );

	$GLOBALS['tsp_user'] = 5;
	$check( AgentMemoryAbilities::checkMemoryPermission( array( 'file' => 'SOUL.md' ) ), 'operator keeps access to SOUL.md' );
	$check( AgentMemoryAbilities::checkMemoryPermission( array( 'file' => 'USER_MEMORY.md', 'user_id' => 10 ) ), 'operator keeps access to other users memory' );

	$memory_source = (string) file_get_contents( dirname( __DIR__ ) . '/inc/Abilities/AgentMemoryAbilities.php' );
	$check( false !== strpos( $memory_source, "'permission_granted' => self::checkMemoryPermission( \$input )" ), 'updateMemory consent agrees with the self-scope permission rule' );
	$check( 4 === substr_count( $memory_source, "'permission_callback' => array( self::class, 'checkMemoryPermission' )" ), 'get/update/search/list memory abilities use checkMemoryPermission' );

	// --- publish-wordpress stays operator-only --------------------------------
	$GLOBALS['tsp_user'] = 10;
	$check( ! $publish->checkPermission(), 'publish-wordpress refuses a non-manager editor' );
	$GLOBALS['tsp_user'] = 5;
	$check( $publish->checkPermission(), 'publish-wordpress allows an operator' );

	$publish_source = (string) file_get_contents( dirname( __DIR__ ) . '/inc/Abilities/Publish/PublishWordPressAbility.php' );
	$check( false !== strpos( $publish_source, 'datamachine/upsert-post' ), 'publish-wordpress points non-pipeline callers at upsert-post' );

	if ( $failures ) {
		fwrite( STDERR, "{$failures} failure(s).\n" );
		exit( 1 );
	}
	echo "Team seat ability permissions smoke passed.\n";
}

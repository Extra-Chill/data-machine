<?php
/**
 * Preserve WordPress revision relationships in the MDI test backend.
 *
 * @package DataMachineEvents\Tests\Support
 */

namespace DataMachineEvents\Tests\Support;

trait RevisionStorage {

	/**
	 * MDI's per-type directory hierarchy cannot represent a revision's parent
	 * in a different post type. Use MDI's native frontmatter parent field and
	 * ID-keyed filenames for these tests instead. All writes and reads still
	 * go through WordPress and the real database adapter.
	 */
	protected function useRevisionStorage(): void {
		if ( ! function_exists( 'markdown_db_register_content_layout_profile' ) ) {
			return;
		}

		markdown_db_register_content_layout_profile(
			'dme-revision-tests',
			array(
				'enumerate'     => static function ( string $root ): iterable {
					$dirs = glob( $root . '/*', GLOB_ONLYDIR );
					foreach ( is_array( $dirs ) ? $dirs : array() as $dir ) {
						if ( str_starts_with( basename( $dir ), '_' ) ) {
							continue;
						}
						$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );
						foreach ( $files as $file ) {
							if ( $file->isFile() && 'md' === $file->getExtension() ) {
								yield substr( $file->getPathname(), strlen( $root ) + 1 );
							}
						}
					}
				},
				'map_source'    => static fn(): array => array(),
				'path_for_post' => static fn( object $post ): string => sprintf( 'dme-revision-tests/%d.md', $post->ID ),
			)
		);
		add_filter( 'markdown_db_content_layout_profile_id', static fn(): string => 'dme-revision-tests' );
	}
}

<?php
/**
 * WP-CLI Memory Command
 *
 * Provides CLI access to the agent Memory Library — core memory files
 * across layers (SOUL.md + MEMORY.md in agent layer, USER.md in user layer),
 * MEMORY.md section operations, and daily memory (YYYY/MM/DD.md).
 *
 * Canonical command: `wp datamachine memory`. The `daily` and `files` groups
 * are registered natively as nested commands (see Commands\Memory\*).
 * @package DataMachine\Cli\Commands
 * @since 0.30.0 Originally as AgentCommand.
 * @since 0.32.0 Renamed to MemoryCommand, registered as `wp datamachine memory`.
 * @since 0.33.0 Registered under the `wp datamachine memory` namespace.
 */

namespace DataMachine\Cli\Commands;

use WP_CLI;
use DataMachine\Cli\AbilityRunner;
use DataMachine\Cli\BaseCommand;
use DataMachine\Cli\AgentResolver;
use DataMachine\Abilities\AgentMemoryAbilities;
use DataMachine\Core\FilesRepository\DirectoryManager;
use DataMachine\Cli\UserResolver;
use DataMachine\Cli\CallerLivenessMonitor;
use DataMachine\Engine\AI\MemoryFileRegistry;
use DataMachine\Engine\AI\SectionRegistry;
use DataMachine\Engine\AI\ComposableFileGenerator;

defined( 'ABSPATH' ) || exit;

class MemoryCommand extends BaseCommand {

	/**
	 * Valid write modes.
	 *
	 * @var array
	 */
	private array $valid_modes = array( 'set', 'append' );

	/**
	 * Read an agent file — full file or a specific section.
	 *
	 * Supports any agent file (MEMORY.md, SOUL.md, USER.md, etc.).
	 * If the first argument ends in .md, it is treated as a filename.
	 * Otherwise it is treated as a section name within MEMORY.md.
	 *
	 * ## OPTIONS
	 *
	 * [<file_or_section>]
	 * : Filename (e.g. SOUL.md) or section name (without ##).
	 *   Arguments ending in .md are treated as filenames.
	 *   If omitted, reads full MEMORY.md.
	 *
	 * [<section>]
	 * : Section name when the first argument is a filename.
	 *
	 * [--agent=<slug>]
	 * : Agent slug or numeric ID. When provided, reads that agent's file
	 *   instead of the current user's agent.
	 *
	 * ## EXAMPLES
	 *
	 *     # Read full MEMORY.md (default)
	 *     wp datamachine memory read
	 *
	 *     # Read a specific section from MEMORY.md
	 *     wp datamachine memory read "Fleet"
	 *
	 *     # Read full SOUL.md
	 *     wp datamachine memory read SOUL.md
	 *
	 *     # Read a section from SOUL.md
	 *     wp datamachine memory read SOUL.md "Identity"
	 *
	 *     # Read USER.md for a specific agent
	 *     wp datamachine memory read USER.md --agent=studio
	 *
	 *     # Read USER.md for a specific user (WP-CLI global --user)
	 *     wp --user=2 datamachine memory read USER.md
	 *
	 * @subcommand read
	 */
	public function read( array $args, array $assoc_args ): void {
		$parsed = $this->parseFileAndSection( $args );
		$input  = $this->resolveMemoryScoping( $assoc_args );

		if ( null !== $parsed['file'] ) {
			$input['file'] = $parsed['file'];
		}

		if ( null !== $parsed['section'] ) {
			$input['section'] = $parsed['section'];
		}

		$result = AgentMemoryAbilities::getMemory( $input );

		if ( is_wp_error( $result ) ) {
			$message = $result->get_error_message();
			$data    = $result->get_error_data();
			if ( is_array( $data ) && ! empty( $data['available_sections'] ) ) {
				$message .= "\nAvailable sections: " . implode( ', ', $data['available_sections'] );
			}
			WP_CLI::error( $message );
			return;
		}

		if ( ! $result['success'] ) {
			$message = $result['message'] ?? 'Failed to read file.';
			if ( ! empty( $result['available_sections'] ) ) {
				$message .= "\nAvailable sections: " . implode( ', ', $result['available_sections'] );
			}
			WP_CLI::error( $message );
			return;
		}

		WP_CLI::log( $result['content'] ?? '' );
	}

	/**
	 * List all sections in an agent file.
	 *
	 * ## OPTIONS
	 *
	 * [--file=<file>]
	 * : Target file (e.g. SOUL.md, USER.md). Defaults to MEMORY.md.
	 *
	 * [--agent=<slug>]
	 * : Agent slug or numeric ID.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     # List MEMORY.md sections (default)
	 *     wp datamachine memory sections
	 *
	 *     # List SOUL.md sections
	 *     wp datamachine memory sections --file=SOUL.md
	 *
	 *     # List USER.md sections as JSON
	 *     wp datamachine memory sections --file=USER.md --format=json
	 *
	 *     # List sections for a specific agent
	 *     wp datamachine memory sections --agent=studio
	 *
	 * @subcommand sections
	 */
	public function sections( array $args, array $assoc_args ): void {
		$scoping = $this->resolveMemoryScoping( $assoc_args );
		$file    = $assoc_args['file'] ?? null;

		if ( null !== $file ) {
			$scoping['file'] = $file;
		}

		$result = AgentMemoryAbilities::listSections( $scoping );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return;
		}

		if ( ! $result['success'] ) {
			WP_CLI::error( $result['message'] ?? 'Failed to list sections.' );
			return;
		}

		$sections    = $result['sections'] ?? array();
		$target_file = $result['file'] ?? $file ?? 'MEMORY.md';

		if ( empty( $sections ) ) {
			WP_CLI::log( sprintf( 'No sections found in %s.', $target_file ) );
			return;
		}

		$items = array_map(
			function ( $section ) {
				return array( 'section' => $section );
			},
			$sections
		);

		$this->format_items( $items, array( 'section' ), $assoc_args );
	}

	/**
	 * Write to a section of an agent file.
	 *
	 * Supports any agent file (MEMORY.md, SOUL.md, USER.md, etc.).
	 * If the first argument ends in .md, it is treated as a filename
	 * and the next two arguments are section and content.
	 * Otherwise the first two arguments are section and content
	 * targeting MEMORY.md.
	 *
	 * Content can also be supplied via --from-file=<path> or via stdin
	 * by passing `-` as the content positional. These avoid shell-quoting
	 * issues when content contains backticks, `$`, or multi-line markdown.
	 *
	 * ## OPTIONS
	 *
	 * <file_or_section>
	 * : Filename (e.g. SOUL.md) or section name (without ##).
	 *   Arguments ending in .md are treated as filenames.
	 *
	 * [<section_or_content>]
	 * : Section name when first arg is a filename, or content
	 *   when first arg is a section name. Use `-` to read content
	 *   from stdin. Optional when --from-file is used.
	 *
	 * [<content>]
	 * : Content to write when first arg is a filename. Use `-` to
	 *   read content from stdin. Optional when --from-file is used.
	 *
	 * [--from-file=<path>]
	 * : Read content from a file on disk. When set, the content positional
	 *   becomes optional. Cannot be combined with a non-`-` positional content
	 *   or with stdin (`-`).
	 *
	 * [--agent=<slug>]
	 * : Agent slug or numeric ID.
	 *
	 * [--mode=<mode>]
	 * : Write mode.
	 * ---
	 * default: set
	 * options:
	 *   - set
	 *   - append
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     # Replace a section in MEMORY.md (default)
	 *     wp datamachine memory write "State" "- Data Machine v0.30.0 installed"
	 *
	 *     # Append to a section in MEMORY.md
	 *     wp datamachine memory write "Lessons Learned" "- Always check file permissions" --mode=append
	 *
	 *     # Write to a section in SOUL.md
	 *     wp datamachine memory write SOUL.md "Identity" "I am content-agent"
	 *
	 *     # Append to a section in USER.md
	 *     wp datamachine memory write USER.md "Goals" "- Ship the feature" --mode=append
	 *
	 *     # Write to a specific agent's file
	 *     wp datamachine memory write SOUL.md "Voice" "Concise and direct" --agent=studio
	 *
	 *     # Load content from a file on disk
	 *     wp datamachine memory write "Session Notes" --from-file=/tmp/notes.md --mode=append
	 *
	 *     # Pipe content via stdin
	 *     echo "- New lesson" | wp datamachine memory write "Lessons Learned" - --mode=append
	 *
	 *     # Heredoc via stdin
	 *     wp datamachine memory write SOUL.md "Identity" - <<'EOF'
	 *     Multi-line content with `backticks` and $vars
	 *     EOF
	 *
	 * @subcommand write
	 */
	public function write( array $args, array $assoc_args ): void {
		$mode = $assoc_args['mode'] ?? 'set';

		if ( ! in_array( $mode, $this->valid_modes, true ) ) {
			WP_CLI::error( sprintf( 'Invalid mode "%s". Must be one of: %s', $mode, implode( ', ', $this->valid_modes ) ) );
			return;
		}

		$from_file    = $assoc_args['from-file'] ?? null;
		$stdin_marker = ( ! empty( $args ) && '-' === end( $args ) );
		reset( $args );

		if ( null !== $from_file && $stdin_marker ) {
			WP_CLI::error( 'Cannot use both --from-file and stdin (`-`). Pick one.' );
			return;
		}

		if ( null !== $from_file ) {
			// --from-file path: content positional must NOT be present.
			$file_section = $this->parseFileAndSection( $args );

			if ( null === $file_section['section'] ) {
				WP_CLI::error( 'Usage: wp datamachine memory write [<file.md>] <section> --from-file=<path> [--mode=set|append]' );
				return;
			}

			$expected_count = ( null !== $file_section['file'] ) ? 2 : 1;
			if ( count( $args ) > $expected_count ) {
				WP_CLI::error( 'Cannot supply both --from-file and positional content. Pick one.' );
				return;
			}

			if ( ! file_exists( $from_file ) ) {
				WP_CLI::error( sprintf( '--from-file path does not exist: %s', $from_file ) );
				return;
			}

			if ( ! is_readable( $from_file ) ) {
				WP_CLI::error( sprintf( '--from-file path is not readable: %s', $from_file ) );
				return;
			}

			$content = file_get_contents( $from_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- CLI reads a local filesystem path supplied by --from-file.
			if ( false === $content ) {
				WP_CLI::error( sprintf( 'Failed to read --from-file path: %s', $from_file ) );
				return;
			}

			$file    = $file_section['file'];
			$section = $file_section['section'];
		} elseif ( $stdin_marker ) {
			// Stdin path: pop the `-` and parse remaining args as [file?] section.
			array_pop( $args );
			$file_section = $this->parseFileAndSection( $args );

			if ( null === $file_section['section'] ) {
				WP_CLI::error( 'Usage: wp datamachine memory write [<file.md>] <section> - [--mode=set|append]' );
				return;
			}

			$expected_count = ( null !== $file_section['file'] ) ? 2 : 1;
			if ( count( $args ) > $expected_count ) {
				WP_CLI::error( 'Unexpected extra positional arguments before stdin marker.' );
				return;
			}

			$content = $this->readStdin();
			$file    = $file_section['file'];
			$section = $file_section['section'];
		} else {
			// Positional content (existing behavior).
			$parsed = $this->parseFileSectionContent( $args );

			if ( null === $parsed ) {
				WP_CLI::error( 'Usage: wp datamachine memory write [<file.md>] <section> <content> [--mode=set|append]' );
				return;
			}

			$file    = $parsed['file'];
			$section = $parsed['section'];
			$content = $parsed['content'];
		}

		$scoping = $this->resolveMemoryScoping( $assoc_args );
		$input   = array_merge(
			$scoping,
			array(
				'section' => $section,
				'content' => $content,
				'mode'    => $mode,
			)
		);

		if ( null !== $file ) {
			$input['file'] = $file;
		}

		$result = AgentMemoryAbilities::updateMemory( $input );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return;
		}

		if ( ! $result['success'] ) {
			WP_CLI::error( $result['message'] ?? 'Failed to write.' );
			return;
		}

		WP_CLI::success( $result['message'] );
	}

	/**
	 * Delete a section from an agent file.
	 *
	 * ## OPTIONS
	 *
	 * <file_or_section>
	 * : Filename (e.g. SOUL.md) or section name (without ##).
	 *   Arguments ending in .md are treated as filenames.
	 *
	 * [<section>]
	 * : Section name when the first argument is a filename.
	 *
	 * [--agent=<slug>]
	 * : Agent slug or numeric ID.
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine memory delete "Old Notes"
	 *     wp datamachine memory delete SOUL.md "Old Voice" --agent=studio
	 *
	 * @subcommand delete
	 */
	public function delete( array $args, array $assoc_args ): void {
		$parsed = $this->parseFileAndSection( $args );
		if ( null === $parsed['section'] ) {
			WP_CLI::error( 'Usage: wp datamachine memory delete [<file.md>] <section>' );
			return;
		}

		$input = array_merge(
			$this->resolveMemoryScoping( $assoc_args ),
			array( 'section' => $parsed['section'] )
		);

		if ( null !== $parsed['file'] ) {
			$input['file'] = $parsed['file'];
		}

		$result = AgentMemoryAbilities::deleteMemorySection( $input );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return;
		}
		if ( ! $result['success'] ) {
			WP_CLI::error( $result['message'] ?? 'Failed to delete section.' );
			return;
		}

		WP_CLI::success( $result['message'] );
	}

	/**
	 * Read content from stdin (php://stdin) and return as string.
	 *
	 * Returns an empty string if stdin yields nothing.
	 *
	 * @since 0.71.0
	 * @return string Content read from stdin.
	 */
	private function readStdin(): string {
		$content = file_get_contents( 'php://stdin' );
		return ( false === $content ) ? '' : $content;
	}

	/**
	 * Search agent file content.
	 *
	 * ## OPTIONS
	 *
	 * <query>
	 * : Search term (case-insensitive).
	 *
	 * [--file=<file>]
	 * : Target file to search (e.g. SOUL.md, USER.md). Defaults to MEMORY.md.
	 *
	 * [--agent=<slug>]
	 * : Agent slug or numeric ID.
	 *
	 * [--section=<section>]
	 * : Limit search to a specific section.
	 *
	 * ## EXAMPLES
	 *
	 *     # Search MEMORY.md (default)
	 *     wp datamachine memory search "project"
	 *
	 *     # Search SOUL.md
	 *     wp datamachine memory search "identity" --file=SOUL.md
	 *
	 *     # Search within a section
	 *     wp datamachine memory search "docker" --section="Lessons Learned"
	 *
	 *     # Search a specific agent's file
	 *     wp datamachine memory search "socials" --file=USER.md --agent=studio
	 *
	 * @subcommand search
	 */
	public function search( array $args, array $assoc_args ): void {
		if ( empty( $args[0] ) ) {
			WP_CLI::error( 'Search query is required.' );
			return;
		}

		$query   = $args[0];
		$file    = $assoc_args['file'] ?? null;
		$section = $assoc_args['section'] ?? null;
		$scoping = $this->resolveMemoryScoping( $assoc_args );

		$input = array_merge(
			$scoping,
			array(
				'query'   => $query,
				'section' => $section,
			)
		);

		if ( null !== $file ) {
			$input['file'] = $file;
		}

		$result = AgentMemoryAbilities::searchMemory( $input );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return;
		}

		if ( ! $result['success'] ) {
			WP_CLI::error( $result['message'] ?? 'Search failed.' );
			return;
		}

		$target_file = $file ?? 'MEMORY.md';

		if ( empty( $result['matches'] ) ) {
			WP_CLI::log( sprintf( 'No matches for "%s" in %s.', $query, $target_file ) );
			return;
		}

		foreach ( $result['matches'] as $match ) {
			WP_CLI::log( sprintf( '--- [%s] line %d ---', $match['section'], $match['line'] ) );
			WP_CLI::log( $match['context'] );
			WP_CLI::log( '' );
		}

		WP_CLI::success( sprintf( '%d match(es) found in %s.', $result['match_count'], $target_file ) );
	}

	// =========================================================================
	// Argument parsing helpers
	// =========================================================================

	/**
	 * Check if a string looks like a filename (ends in .md).
	 *
	 * @since 0.45.0
	 * @param string $arg Argument to check.
	 * @return bool
	 */
	private function isFilename( string $arg ): bool {
		return (bool) preg_match( '/\.md$/i', $arg );
	}

	/**
	 * Parse positional args into file and section for read commands.
	 *
	 * Disambiguation rules:
	 * - No args: file=null, section=null (full MEMORY.md)
	 * - One arg ending in .md: file=arg, section=null (full file)
	 * - One arg not .md: file=null, section=arg (MEMORY.md section)
	 * - Two args: file=first, section=second
	 *
	 * @since 0.45.0
	 * @param array $args Positional arguments.
	 * @return array{file: ?string, section: ?string}
	 */
	private function parseFileAndSection( array $args ): array {
		if ( empty( $args ) ) {
			return array(
				'file'    => null,
				'section' => null,
			);
		}

		if ( count( $args ) >= 2 ) {
			return array(
				'file'    => $args[0],
				'section' => $args[1],
			);
		}

		// Single argument — disambiguate.
		if ( $this->isFilename( $args[0] ) ) {
			return array(
				'file'    => $args[0],
				'section' => null,
			);
		}

		return array(
			'file'    => null,
			'section' => $args[0],
		);
	}

	/**
	 * Parse positional args into file, section, and content for write commands.
	 *
	 * Disambiguation rules:
	 * - Two args, first not .md: section=first, content=second (MEMORY.md)
	 * - Three args, first is .md: file=first, section=second, content=third
	 * - Two args, first is .md: error (missing content)
	 *
	 * @since 0.45.0
	 * @param array $args Positional arguments.
	 * @return array{file: ?string, section: string, content: string}|null Null on invalid args.
	 */
	private function parseFileSectionContent( array $args ): ?array {
		if ( count( $args ) >= 3 && $this->isFilename( $args[0] ) ) {
			return array(
				'file'    => $args[0],
				'section' => $args[1],
				'content' => $args[2],
			);
		}

		if ( count( $args ) >= 2 && ! $this->isFilename( $args[0] ) ) {
			return array(
				'file'    => null,
				'section' => $args[0],
				'content' => $args[1],
			);
		}

		return null;
	}

	/**
	 * Resolve memory scoping from CLI flags.
	 *
	 * Returns an input array with the effective agent_id (when one resolves)
	 * and the user_id that owns the user/principal memory layers.
	 *
	 * The user honors WP-CLI's global `--user` (which never reaches
	 * `$assoc_args`) via the current user, including when `--agent` is
	 * passed. The agent owner is only the fallback when no user is set.
	 *
	 * @param array $assoc_args Command arguments.
	 * @return array Input parameters with user_id and/or agent_id.
	 */
	private function resolveMemoryScoping( array $assoc_args ): array {
		$requested_user_id = UserResolver::resolveActingUser( $assoc_args );
		$context_args      = $assoc_args;
		if ( $requested_user_id > 0 ) {
			$context_args['user'] = (string) $requested_user_id;
		}

		$context = AgentResolver::resolveEffectiveContext( $context_args );
		$scoping = array();

		if ( null !== $context['agent_id'] ) {
			$scoping['agent_id'] = (int) $context['agent_id'];
		}

		$user_id = $requested_user_id > 0 ? $requested_user_id : (int) ( $context['user_id'] ?? 0 );
		if ( $user_id > 0 ) {
			$scoping['user_id'] = $user_id;
		}

		if ( empty( $scoping ) ) {
			$scoping['user_id'] = 0;
		}

		return $scoping;
	}

	/**
	 * List the memory files registered for injection for an agent.
	 *
	 * Returns the files Data Machine marks for injection into an agent's
	 * context — resolved to absolute on-disk paths plus layer metadata. This
	 * is a generic read surface over Data Machine's own registry; it is
	 * agnostic to how the list is consumed.
	 *
	 * ## OPTIONS
	 *
	 * [--agent=<slug>]
	 * : Agent slug or numeric ID. Defaults to the effective context.
	 *
	 * [--with-content]
	 * : Include each file's content, as `memory read` returns it.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     # List injectable files with their content in one call
	 *     wp datamachine memory injectable-files --with-content --format=json
	 *
	 *     # List injectable files for an agent as JSON
	 *     wp datamachine memory injectable-files --agent=content-agent --format=json
	 *
	 *     # List for the effective context as a table
	 *     wp datamachine memory injectable-files
	 *
	 * @subcommand injectable-files
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function injectable_files( array $args, array $assoc_args ): void {
		$with_content = (bool) \WP_CLI\Utils\get_flag_value( $assoc_args, 'with-content', false );
		$input        = $this->resolveMemoryScoping( $assoc_args );
		if ( $with_content ) {
			$input['include_content'] = true;
		}
		$result = AbilityRunner::execute( 'datamachine/list-injectable-memory-files', $input );

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		$files  = $result['files'] ?? array();
		$format = $assoc_args['format'] ?? 'table';

		if ( empty( $files ) ) {
			if ( 'json' === $format ) {
				WP_CLI::line( '[]' );
				return;
			}
			WP_CLI::log( 'No injectable memory files found.' );
			return;
		}

		$fields = array( 'filename', 'layer', 'priority', 'path' );
		if ( $with_content ) {
			$fields[] = 'content';
		}
		WP_CLI\Utils\format_items( $format, $files, $fields );
	}

	// =========================================================================
	// Composable files
	// =========================================================================

	/**
	 * Regenerate composable memory files from registered sections.
	 *
	 * Composable files (like AGENTS.md) are auto-generated from sections
	 * registered by plugins via SectionRegistry. This command regenerates
	 * them on demand.
	 *
	 * ## OPTIONS
	 *
	 * [<filename>]
	 * : Specific composable file to regenerate (e.g. AGENTS.md).
	 *   If omitted, regenerates all composable files.
	 *
	 * [--agent=<slug>]
	 * : Agent slug for context resolution.
	 *
	 * [--list]
	 * : List registered sections instead of regenerating.
	 *
	 * [--all-sites]
	 * : Multisite only. Recompose on every public site via a fresh WP-CLI
	 *   process with that site's --url, so each site's plugins are actually
	 *   loaded. switch_to_blog() cannot do this. Use after retiring a
	 *   section, or when a site has never seeded its snapshot.
	 *
	 * [--format=<format>]
	 * : Output format for --list.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     # Regenerate all composable files
	 *     wp datamachine memory compose
	 *
	 *     # Regenerate a specific file
	 *     wp datamachine memory compose AGENTS.md
	 *
	 *     # Regenerate AGENTS.md on every site in the network
	 *     wp datamachine memory compose AGENTS.md --all-sites
	 *
	 *     # List registered sections for a file
	 *     wp datamachine memory compose --list AGENTS.md
	 *
	 *     # List all sections across all composable files
	 *     wp datamachine memory compose --list
	 *
	 * @subcommand compose
	 */
	public function compose( array $args, array $assoc_args ): void {
		$filename  = $args[0] ?? '';
		$list      = \WP_CLI\Utils\get_flag_value( $assoc_args, 'list', false );
		$all_sites = \WP_CLI\Utils\get_flag_value( $assoc_args, 'all-sites', false );

		if ( $list ) {
			if ( $all_sites ) {
				WP_CLI::error( '--all-sites cannot be combined with --list.' );
			}
			$this->compose_list( $filename, $assoc_args );
			return;
		}

		if ( $all_sites ) {
			$this->compose_all_sites( $filename, $assoc_args );
			return;
		}

		// Build context from CLI flags.
		$context = $this->build_compose_context( $assoc_args );

		$monitoring = CallerLivenessMonitor::start();
		try {
			if ( ! empty( $filename ) ) {
				// Regenerate a single file.
				$result = ComposableFileGenerator::regenerate( $filename, $context );

				if ( ! $result['success'] ) {
					$message = $result['message'];
					if ( isset( $result['blocker'] ) ) {
						$message .= ' Blocker: ' . wp_json_encode( $result['blocker'], JSON_UNESCAPED_SLASHES );
					}
					if ( $monitoring ) {
						WP_CLI::error( $message, false );
						CallerLivenessMonitor::terminate( SIGTERM );
					}
					WP_CLI::error( $message );
				}

				WP_CLI::success( $result['message'] );
			} else {
				// Regenerate all composable files.
				$result = ComposableFileGenerator::regenerate_all( $context );

				foreach ( $result['results'] as $file_result ) {
					$status  = ! empty( $file_result['success'] ) ? 'OK' : 'FAIL';
					$message = $file_result['message'];
					if ( isset( $file_result['blocker'] ) ) {
						$message .= ' Blocker: ' . wp_json_encode( $file_result['blocker'], JSON_UNESCAPED_SLASHES );
					}
					WP_CLI::log( sprintf( '  [%s] %s — %s', $status, $file_result['filename'], $message ) );
				}
				if ( ! $result['success'] ) {
					if ( $monitoring ) {
						WP_CLI::error( $result['message'], false );
						CallerLivenessMonitor::terminate( SIGTERM );
					}
					WP_CLI::error( $result['message'] );
				}
				WP_CLI::success( $result['message'] );
			}
		} finally {
			if ( $monitoring ) {
				CallerLivenessMonitor::stop();
			}
		}
	}

	/**
	 * Recompose on every public site through a fresh WP-CLI process.
	 *
	 * Each subprocess uses that site's home URL so its plugins load. A site
	 * whose home URL is domain-mapped onto a different blog is skipped and
	 * reported: composing it would refresh the mapped blog twice and never
	 * the unreachable one. Dropped-slug propagation in MultisiteSectionAggregator
	 * still converges retired sections from that unreachable snapshot.
	 *
	 * @param string $filename   Optional composable filename.
	 * @param array  $assoc_args Original assoc args (agent flags, etc).
	 */
	private function compose_all_sites( string $filename, array $assoc_args ): void {
		if ( ! is_multisite() ) {
			WP_CLI::error( '--all-sites requires WordPress multisite.' );
		}

		$sites = get_sites(
			array(
				'number'   => 0,
				'archived' => 0,
				'deleted'  => 0,
				'spam'     => 0,
			)
		);

		$failures   = 0;
		$skipped    = 0;
		$seen_hosts = array();

		foreach ( $sites as $site ) {
			$blog_id = (int) $site->blog_id;
			$url     = untrailingslashit( (string) get_home_url( $blog_id, '/' ) );
			$host    = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );

			if ( '' !== $host && isset( $seen_hosts[ $host ] ) ) {
				WP_CLI::warning(
					sprintf(
						'Skipping blog %d (%s): host already composed as blog %d. This site is unreachable via --url and cannot refresh its own snapshot.',
						$blog_id,
						$url,
						$seen_hosts[ $host ]
					)
				);
				++$skipped;
				continue;
			}
			if ( '' !== $host ) {
				$seen_hosts[ $host ] = $blog_id;
			}

			$command = 'datamachine memory compose';
			if ( '' !== $filename ) {
				$command .= ' ' . escapeshellarg( $filename );
			}
			if ( ! empty( $assoc_args['agent'] ) ) {
				$command .= ' --agent=' . escapeshellarg( (string) $assoc_args['agent'] );
			}
			$command .= ' --url=' . escapeshellarg( $url );

			WP_CLI::log( sprintf( 'Composing blog %d (%s)', $blog_id, $url ) );

			$result = WP_CLI::runcommand(
				$command,
				array(
					'return'     => 'all',
					'exit_error' => false,
					'launch'     => true,
				)
			);

			$return_code = is_object( $result ) ? (int) ( $result->return_code ?? 1 ) : 1;
			if ( 0 !== $return_code ) {
				++$failures;
				$stderr = is_object( $result ) ? trim( (string) ( $result->stderr ?? '' ) ) : '';
				WP_CLI::warning(
					sprintf(
						'Blog %d failed%s',
						$blog_id,
						'' !== $stderr ? ': ' . $stderr : '.'
					)
				);
			}
		}

		if ( $failures > 0 ) {
			WP_CLI::error( sprintf( 'Compose finished with %d failure(s), %d skipped.', $failures, $skipped ) );
		}

		WP_CLI::success(
			sprintf(
				'Composed on every reachable site (%d skipped as unreachable).',
				$skipped
			)
		);
	}

	/**
	 * Inspect bounded composable-file lock owner diagnostics.
	 *
	 * ## OPTIONS
	 *
	 * [<filename>]
	 * : Optional composable filename. Defaults to all composable files.
	 *
	 * [--format=<format>]
	 * : Output format (table or json).
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine memory compose-status
	 *     wp datamachine memory compose-status AGENTS.md --format=json
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 * @subcommand compose-status
	 */
	public function compose_status( array $args, array $assoc_args ): void {
		$filename = (string) ( $args[0] ?? '' );
		$context  = $this->build_compose_context( $assoc_args );
		$files    = '' === $filename ? array_keys( MemoryFileRegistry::get_composable() ) : array( $filename );
		$items    = array_map(
			static fn( string $file ): array => ComposableFileGenerator::lock_status( $file, $context ),
			$files
		);

		$this->format_items( $items, array( 'filename', 'lock_status', 'owner_operation', 'owner_pid', 'owner_run_id', 'lock_age_seconds', 'owner_alive', 'recovery_command' ), $assoc_args );
	}

	/**
	 * List registered sections for composable memory files.
	 *
	 * Sections are registered by plugins through SectionRegistry and assembled into
	 * generated memory files such as AGENTS.md and SITE.md. This command exposes
	 * section ownership and provenance without regenerating the files.
	 *
	 * ## OPTIONS
	 *
	 * [<filename>]
	 * : Optional composable filename filter, e.g. AGENTS.md.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine memory section-list AGENTS.md
	 *     wp datamachine memory section-list --format=json
	 *
	 * @subcommand section-list
	 */
	public function section_list( array $args, array $assoc_args ): void {
		$filename = $args[0] ?? '';
		$this->compose_list( $filename, $assoc_args );
	}

	/**
	 * Explain one registered composable memory section.
	 *
	 * ## OPTIONS
	 *
	 * <filename>
	 * : Composable filename, e.g. AGENTS.md.
	 *
	 * <slug>
	 * : Section slug, e.g. workspace-inventory.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine memory explain AGENTS.md workspace-inventory
	 *
	 * @subcommand explain
	 */
	public function explain( array $args, array $assoc_args ): void {
		$filename = $args[0] ?? '';
		$slug     = $args[1] ?? '';

		if ( '' === $filename || '' === $slug ) {
			WP_CLI::error( 'Usage: wp datamachine memory explain <filename> <slug>' );
			return;
		}

		$section = SectionRegistry::get_section( $filename, $slug );
		if ( null === $section ) {
			WP_CLI::error( sprintf( 'Section "%s" is not registered for "%s".', $slug, $filename ) );
			return;
		}

		$this->format_items( array( $this->section_to_cli_row( $filename, $slug, $section ) ), array( 'file', 'slug', 'priority', 'label', 'owner', 'freshness', 'conditions', 'source_plugin', 'source_file', 'source_callback', 'registered_at' ), $assoc_args );
	}

	/**
	 * List registered sections for composable files.
	 *
	 * @param string $filename Optional filename filter.
	 * @param array  $assoc_args Command arguments.
	 */
	private function compose_list( string $filename, array $assoc_args ): void {
		$items = array();

		if ( ! empty( $filename ) ) {
			// Sections for a single file.
			$sections = SectionRegistry::get_sections( $filename );

			if ( empty( $sections ) ) {
				WP_CLI::log( sprintf( 'No sections registered for "%s".', $filename ) );
				return;
			}

			foreach ( $sections as $slug => $section ) {
				$items[] = $this->section_to_cli_row( $filename, $slug, $section );
			}
		} else {
			// All sections across all composable files.
			$composable = MemoryFileRegistry::get_composable();

			if ( empty( $composable ) ) {
				WP_CLI::log( 'No composable files registered.' );
				return;
			}

			foreach ( $composable as $fname => $meta ) {
				$sections = SectionRegistry::get_sections( $fname );
				foreach ( $sections as $slug => $section ) {
					$items[] = $this->section_to_cli_row( $fname, $slug, $section );
				}

				if ( empty( $sections ) ) {
					$items[] = array(
						'file'            => $fname,
						'slug'            => '(none)',
						'priority'        => '-',
						'label'           => '-',
						'description'     => 'No sections registered.',
						'owner'           => '-',
						'freshness'       => '-',
						'conditions'      => '-',
						'source_plugin'   => '-',
						'source_file'     => '-',
						'source_callback' => '-',
						'registered_at'   => '-',
					);
				}
			}
		}

		if ( empty( $items ) ) {
			WP_CLI::log( 'No sections found.' );
			return;
		}

		$this->format_items( $items, array( 'file', 'slug', 'priority', 'label', 'owner', 'freshness', 'source_plugin', 'source_file', 'source_callback', 'registered_at' ), $assoc_args );
	}

	/**
	 * Convert a SectionRegistry row into stable CLI output.
	 *
	 * @param string $filename Composable filename.
	 * @param string $slug     Section slug.
	 * @param array  $section  Section metadata.
	 * @return array<string, string|int>
	 */
	private function section_to_cli_row( string $filename, string $slug, array $section ): array {
		$source_plugin = $section['source_plugin'] ?? '-';
		return array(
			'file'            => $filename,
			'slug'            => $slug,
			'priority'        => $section['priority'],
			'label'           => $section['label'],
			'description'     => $section['description'],
			'owner'           => $section['owner'] ?? $source_plugin,
			'freshness'       => $section['freshness'] ?? '-',
			'conditions'      => $section['conditions'] ?? '-',
			'source_plugin'   => $source_plugin,
			'source_file'     => $section['source_file'] ?? '-',
			'source_callback' => $section['source_callback'] ?? '-',
			'registered_at'   => $section['registered_at'] ?? '-',
		);
	}

	/**
	 * Build generation context from CLI flags.
	 *
	 * @param array $assoc_args Command arguments.
	 * @return array Context array.
	 */
	private function build_compose_context( array $assoc_args ): array {
		$context  = array();
		$agent_id = AgentResolver::resolve( $assoc_args );

		if ( null !== $agent_id ) {
			$context['agent_id'] = $agent_id;
		} else {
			$context['user_id'] = UserResolver::resolve( $assoc_args );
		}

		return $context;
	}

	// =========================================================================
	// Agent Paths — discovery for external consumers
	// =========================================================================

	/**
	 * Show resolved file paths for all agent memory layers.
	 *
	 * External consumers (chat bridges, coding agents, setup scripts) use this to
	 * discover the correct file paths instead of hardcoding them.
	 * Outputs absolute paths, relative paths (from site root), and layer directories.
	 *
	 * ## OPTIONS
	 *
	 * [--agent=<slug>]
	 * : Agent slug to resolve paths for. When provided, bypasses
	 *   user-to-agent lookup and resolves directly by slug.
	 *   Required for multi-agent setups where a user owns multiple agents.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: json
	 * options:
	 *   - json
	 *   - table
	 * ---
	 *
	 * [--relative]
	 * : Output paths relative to the WordPress root (for config file injection).
	 *
	 * ## EXAMPLES
	 *
	 *     # Get all resolved paths as JSON (for setup scripts)
	 *     wp datamachine memory paths --format=json
	 *
	 *     # Get paths for a specific agent (multi-agent)
	 *     wp datamachine memory paths --agent=content-agent
	 *
	 *     # Get relative paths for config file injection
	 *     wp datamachine memory paths --relative
	 *
	 *     # Table view for debugging
	 *     wp datamachine memory paths --format=table
	 *
	 * @subcommand paths
	 */
	public function paths( array $args, array $assoc_args ): void {
		$directory_manager = new DirectoryManager();
		$explicit_slug     = \WP_CLI\Utils\get_flag_value( $assoc_args, 'agent', null );
		$requested_user_id = UserResolver::resolveActingUser( $assoc_args );

		if ( null !== $explicit_slug ) {
			// Direct slug resolution — multi-agent safe.
			$agent_slug = $directory_manager->resolve_agent_slug( array( 'agent_slug' => $explicit_slug ) );
			$agent_dir  = $directory_manager->get_agent_identity_directory( $agent_slug );

			// Look up the agent's owner for the user layer.
			$effective_user_id = 0;
			if ( class_exists( '\\DataMachine\\Core\\Database\\Agents\\Agents' ) ) {
				$agents_repo = new \DataMachine\Core\Database\Agents\Agents();
				$agent_row   = $agents_repo->get_by_slug( $agent_slug );
				if ( $agent_row ) {
					$effective_user_id = (int) $agent_row['owner_id'];
				}
			}

			if ( 0 === $effective_user_id ) {
				$effective_user_id = DirectoryManager::get_default_agent_user_id();
			}
		} else {
			$context_args = $assoc_args;
			if ( $requested_user_id > 0 ) {
				$context_args['user'] = (string) $requested_user_id;
			}
			$context           = AgentResolver::resolveEffectiveContext( $context_args );
			$effective_user_id = (int) $context['user_id'];
			$agent_slug        = (string) $context['agent_slug'];
			if ( '' === $agent_slug ) {
				$agent_slug = $directory_manager->get_agent_slug_for_user( $effective_user_id );
			}
			$agent_dir = $directory_manager->get_agent_identity_directory( $agent_slug );
		}

		// WP-CLI's global --user (or an explicit user) owns the user layer;
		// the agent owner is only the fallback when no user is set.
		if ( $requested_user_id > 0 ) {
			$effective_user_id = $requested_user_id;
		}

		$shared_dir  = $directory_manager->get_shared_directory();
		$user_dir    = $directory_manager->get_user_directory( $effective_user_id );
		$network_dir = $directory_manager->get_network_directory();

		$site_root = untrailingslashit( ABSPATH );
		$relative  = \WP_CLI\Utils\get_flag_value( $assoc_args, 'relative', false );

		// Build file list from registry (sorted by priority, includes plugin-registered files).
		$layer_dirs = array(
			'shared'  => $shared_dir,
			'agent'   => $agent_dir,
			'user'    => $user_dir,
			'network' => $network_dir,
		);

		$registry   = MemoryFileRegistry::get_all();
		$core_files = array();

		foreach ( $registry as $filename => $meta ) {
			$layer     = $meta['layer'];
			$directory = $layer_dirs[ $layer ] ?? $agent_dir;

			// Use the registry's canonical resolver so files with `convention_path`
			// (e.g. AGENTS.md → ABSPATH) report the path that compose actually
			// writes to, not the layer dir that nothing touches anymore.
			$abs_path = MemoryFileRegistry::resolve_filepath( $filename, $directory );
			if ( null === $abs_path ) {
				$abs_path = trailingslashit( $directory ) . $filename;
			}

			$core_files[] = array(
				'file'            => $filename,
				'layer'           => $layer,
				'directory'       => $directory,
				'path'            => $abs_path,
				'convention_path' => $meta['convention_path'] ?? '',
			);
		}

		$format = \WP_CLI\Utils\get_flag_value( $assoc_args, 'format', 'json' );

		if ( 'json' === $format ) {
			$layers = array(
				'shared'  => $shared_dir,
				'agent'   => $agent_dir,
				'user'    => $user_dir,
				'network' => $network_dir,
			);

			$files          = array();
			$relative_files = array();

			foreach ( $core_files as $entry ) {
				$abs_path = $entry['path'];
				$rel_path = str_replace( $site_root . '/', '', $abs_path );
				$exists   = file_exists( $abs_path );

				$files[ $entry['file'] ] = array(
					'layer'           => $entry['layer'],
					'path'            => $abs_path,
					'relative'        => $rel_path,
					'exists'          => $exists,
					'convention_path' => $entry['convention_path'],
				);

				if ( $exists ) {
					$relative_files[] = $rel_path;
				}
			}

			$output = array(
				'agent_slug'     => $agent_slug,
				'user_id'        => $effective_user_id,
				'layers'         => $layers,
				'files'          => $files,
				'relative_files' => $relative_files,
			);

			WP_CLI::line( (string) wp_json_encode( $output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
		} else {
			$items = array();
			foreach ( $core_files as $entry ) {
				$abs_path = $entry['path'];
				$rel_path = str_replace( $site_root . '/', '', $abs_path );

				$items[] = array(
					'file'   => $entry['file'],
					'layer'  => $entry['layer'],
					'path'   => $relative ? $rel_path : $abs_path,
					'exists' => file_exists( $abs_path ) ? 'yes' : 'no',
				);
			}

			$this->format_items( $items, array( 'file', 'layer', 'path', 'exists' ), $assoc_args );
		}
	}
}

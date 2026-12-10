<?php
/**
 * AGENTS.md Section Generator
 *
 * @package DataMachineSocials\Cli
 */

namespace DataMachineSocials\Cli;

defined( 'ABSPATH' ) || exit;

class AgentsMdSection {

	/**
	 * Build concise intent routing for the Data Machine Socials CLI.
	 *
	 * @param string $wp The `wp --allow-root --path=...` invocation prefix.
	 * @return string
	 */
	public static function render( $wp ) {
		$lines = array(
			'### Data Machine Socials CLI',
			'',
			'Data Machine Socials owns cross-platform social media authentication, reading, publishing, engagement, and per-item share tracking.',
			'',
			'**Default routing**',
			"- Check authentication or account status: `{$wp} datamachine-socials instagram status`",
			"- Read recent platform content: `{$wp} datamachine-socials instagram posts`",
			"- Discover public content: `{$wp} datamachine-socials reddit search \"live music\"`",
			"- Publish through a platform command: `{$wp} datamachine-socials instagram publish --help`",
			"- Schedule a post for later: add `--publish-at=<iso8601>` to a publish command; list or cancel with `{$wp} datamachine-socials scheduled list` and `{$wp} datamachine-socials scheduled cancel <id>`",
			"- Read or reply to comments across supported platforms: `{$wp} datamachine-socials comments --help`",
			"- For Instagram direct messages, see `{$wp} datamachine-socials messages --help`; to reply privately to a comment, see `{$wp} datamachine-socials instagram private-reply --help`",
			"- Enable keyword-triggered Instagram DMs on a live post: `{$wp} datamachine-socials instagram keyword-dm enable --media-id=<id> --destination-url=<link> --keyword=GUIDE --template='Read it: {url}'`",
			"- Inspect share tracking for a WordPress post: `{$wp} datamachine-socials shares list <post-id>`",
			'',
			'**Safety**',
			'Publishing, replies, deletes, and other mutations write to live social accounts. Confirm the target account, content, and action, then run.',
			'',
			'**Discovery**',
			"Use `{$wp} datamachine-socials --help` for the current platform list and `{$wp} datamachine-socials <platform> --help` for that platform's live actions and options. Live `--help` output is authoritative.",
		);

		return implode( "\n", $lines );
	}
}

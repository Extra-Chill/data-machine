<?php
/**
 * WP-CLI Command Registry
 *
 * Single source of truth mapping `datamachine-socials ...` command strings to
 * their implementing command classes. The WP-CLI bootstrap registers every
 * entry in this map.
 *
 * @package DataMachineSocials\Cli
 */

namespace DataMachineSocials\Cli;

defined( 'ABSPATH' ) || exit;

class CommandRegistry {

	/**
	 * Map of command string => fully-qualified command class.
	 *
	 * Keys are the exact strings passed to WP_CLI::add_command (the command
	 * namespace, e.g. "datamachine-socials reddit"). Order here determines
	 * registration order.
	 *
	 * @return array<string, class-string>
	 */
	public static function map() {
		return array(
			'datamachine-socials comments'  => Commands\CommentsCommand::class,
			'datamachine-socials messages'  => Commands\MessagesCommand::class,
			'datamachine-socials linkedin'  => Commands\LinkedInCommand::class,
			'datamachine-socials pinterest' => Commands\PinterestCommand::class,
			'datamachine-socials tumblr'    => Commands\TumblrCommand::class,
			'datamachine-socials reddit'    => Commands\RedditCommand::class,
			'datamachine-socials instagram' => Commands\InstagramCommand::class,
			'datamachine-socials tiktok'    => Commands\TikTokCommand::class,
			'datamachine-socials threads'   => Commands\ThreadsCommand::class,
			'datamachine-socials facebook'  => Commands\FacebookCommand::class,
			'datamachine-socials twitter'   => Commands\TwitterCommand::class,
			'datamachine-socials bluesky'   => Commands\BlueskyCommand::class,
			'datamachine-socials youtube'   => Commands\YouTubeCommand::class,
			'datamachine-socials mastodon'  => Commands\MastodonCommand::class,
			'datamachine-socials shares'    => Commands\SharesCommand::class,
			'datamachine-socials scheduled' => Commands\ScheduledCommand::class,
		);
	}
}

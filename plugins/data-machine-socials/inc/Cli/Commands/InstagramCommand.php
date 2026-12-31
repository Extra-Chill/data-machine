<?php
/**
 * WP-CLI Instagram Command
 *
 * Provides CLI access to Instagram read operations and account management.
 * Wraps the InstagramReadAbility and InstagramAuth providers.
 *
 * @package    DataMachineSocials
 * @subpackage Cli\Commands
 * @since      0.3.0
 */

namespace DataMachineSocials\Cli\Commands;

use WP_CLI;
use DataMachineSocials\Abilities\Instagram\InstagramPublishAbility;
use DataMachineSocials\Handlers\Instagram\InstagramAuth;
use DataMachineSocials\Auth\CredentialResolver;

defined( 'ABSPATH' ) || exit;

/**
 * Manage Instagram integration for Data Machine Socials.
 *
 * ## EXAMPLES
 *
 *     # List recent posts
 *     wp datamachine-socials instagram posts
 *
 *     # Get details for a specific post
 *     wp datamachine-socials instagram post 17891234567890
 *
 *     # Get comments on a post
 *     wp datamachine-socials instagram comments 17891234567890
 *
 *     # Check auth status
 *     wp datamachine-socials instagram status
 */
class InstagramCommand {

	/**
	 * Preview recent public Business/Creator posts.
	 *
	 * ## OPTIONS
	 *
	 * <username>
	 * : Instagram username or profile URL.
	 *
	 * [--limit=<n>]
	 * : Maximum posts (default 10).
	 */
	public function account( $args, $assoc_args ) {
		$result = ( new \DataMachineSocials\Abilities\Instagram\FetchInstagramAccountAbility() )->execute( array(
			'username'  => $args[0] ?? '',
			'max_items' => (int) ( $assoc_args['limit'] ?? 10 ),
		) );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return;
		}
		$rows = array();
		foreach ( $result['items'] as $item ) {
			$rows[] = array(
				'timestamp' => $item['data']['metadata']['timestamp'],
				'type'      => $item['data']['metadata']['media_type'],
				'caption'   => mb_substr( preg_replace( '/\s+/', ' ', $item['data']['content'] ), 0, 80 ),
				'permalink' => $item['source_url'],
			);
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'timestamp', 'type', 'caption', 'permalink' ) );
	}

	/**
	 * List recent Instagram posts.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<limit>]
	 * : Number of posts to return.
	 * ---
	 * default: 25
	 * ---
	 *
	 * [--after=<cursor>]
	 * : Pagination cursor for next page.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine-socials instagram posts
	 *     wp datamachine-socials instagram posts --limit=10
	 *     wp datamachine-socials instagram posts --format=json
	 */
	public function posts( $args, $assoc_args ) {
		$ability = $this->get_ability();

		$result = $ability->execute( array(
			'action' => 'list',
			'limit'  => absint( $assoc_args['limit'] ?? 25 ),
			'after'  => $assoc_args['after'] ?? '',
		) );

		$result = $this->require_success( $result );

		$data   = $result['data'];
		$media  = $data['media'] ?? array();
		$format = $assoc_args['format'] ?? 'table';

		if ( empty( $media ) ) {
			WP_CLI::warning( 'No posts found.' );
			return;
		}

		if ( ! empty( $data['stale'] ) && ! empty( $data['note'] ) ) {
			WP_CLI::warning( $data['note'] );
		}

		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}

		// Table format.
		WP_CLI::success( "Found {$data['count']} posts" );
		WP_CLI::log( '' );

		foreach ( $media as $item ) {
			$caption = $item['caption'] ?? '(no caption)';
			$caption = mb_substr( $caption, 0, 60 );
			if ( mb_strlen( $item['caption'] ?? '' ) > 60 ) {
				$caption .= '...';
			}

			$likes    = $item['like_count'] ?? 0;
			$comments = $item['comments_count'] ?? 0;
			$type     = $item['media_type'] ?? 'UNKNOWN';
			$date     = isset( $item['timestamp'] ) ? wp_date( 'Y-m-d', strtotime( $item['timestamp'] ) ) : '';

			WP_CLI::log( sprintf(
				'  %s  %-12s  %s  %d likes  %d comments  %s',
				$item['id'],
				$type,
				$date,
				$likes,
				$comments,
				$caption
			) );
		}

		if ( $data['has_next'] && ! empty( $data['cursors']['after'] ) ) {
			WP_CLI::log( '' );
			WP_CLI::log( "Next page: --after={$data['cursors']['after']}" );
		}
	}

	/**
	 * Get details for a specific Instagram post.
	 *
	 * ## OPTIONS
	 *
	 * <media_id>
	 * : The Instagram media ID.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine-socials instagram post 17891234567890
	 *     wp datamachine-socials instagram post 17891234567890 --format=json
	 */
	public function post( $args, $assoc_args ) {
		$media_id = $args[0];
		$ability  = $this->get_ability();

		$result = $ability->execute( array(
			'action'   => 'get',
			'media_id' => $media_id,
		) );

		$result = $this->require_success( $result );

		$data   = $result['data'];
		$format = $assoc_args['format'] ?? 'table';

		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}

		WP_CLI::success( "Post {$media_id}" );
		WP_CLI::log( '' );
		WP_CLI::log( 'ID:        ' . ( $data['id'] ?? '' ) );
		WP_CLI::log( 'Type:      ' . ( $data['media_type'] ?? '' ) );
		WP_CLI::log( 'Date:      ' . ( $data['timestamp'] ?? '' ) );
		WP_CLI::log( 'Likes:     ' . ( $data['like_count'] ?? 0 ) );
		WP_CLI::log( 'Comments:  ' . ( $data['comments_count'] ?? 0 ) );
		WP_CLI::log( 'Permalink: ' . ( $data['permalink'] ?? '' ) );

		$caption = $data['caption'] ?? '(no caption)';
		WP_CLI::log( '' );
		WP_CLI::log( 'Caption:' );
		WP_CLI::log( $caption );
	}

	/**
	 * Read insights for a media item.
	 *
	 * ## OPTIONS
	 * <media_id> : The Instagram media ID.
	 * [--format=<format>] : Output format (table or json).
	 *
	 * ## EXAMPLES
	 *     wp datamachine-socials instagram insights 17891234567890
	 */
	public function insights( $args, $assoc_args ) {
		$media_id = $args[0] ?? '';
		if ( '' === $media_id ) {
			WP_CLI::error( 'Media ID is required.' );
		}
		$ability = wp_get_ability( 'datamachine/instagram-insights' );
		if ( ! $ability ) {
			WP_CLI::error( 'datamachine/instagram-insights ability not registered.' );
		}
		$result = $ability->execute( array( 'media_id' => $media_id ) );
		$result = $this->require_success( $result );
		$data   = $result['data'];
		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			WP_CLI::log( (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		WP_CLI::success( 'Insights for ' . $media_id );
		foreach ( $data['metrics'] as $metric ) {
			$value = $metric['values'][0]['value'] ?? $metric['total_value']['value'] ?? '';
			WP_CLI::log( sprintf( '%s: %s', $metric['name'] ?? '', is_scalar( $value ) ? (string) $value : wp_json_encode( $value ) ) );
		}
	}

	/**
	 * Read account-level insights: followers plus reach, views, and engagement totals.
	 *
	 * ## OPTIONS
	 * [--days=<days>] : Window length in days, ending now (1-30). Default 28.
	 * [--format=<format>] : Output format (table or json).
	 *
	 * ## EXAMPLES
	 *     wp datamachine-socials instagram account-insights
	 *     wp datamachine-socials instagram account-insights --days=7 --format=json
	 *
	 * @subcommand account-insights
	 * @alias account_insights
	 */
	public function account_insights( $args, $assoc_args ) {
		$ability = wp_get_ability( 'datamachine/instagram-account-insights' );
		if ( ! $ability ) {
			WP_CLI::error( 'datamachine/instagram-account-insights ability not registered.' );
		}
		$result = $ability->execute( array( 'days' => (int) ( $assoc_args['days'] ?? 28 ) ) );
		$result = $this->require_success( $result );
		$data   = $result['data'];
		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			WP_CLI::log( (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		WP_CLI::success( sprintf( '@%s, last %d days', $data['username'], $data['window']['days'] ) );
		WP_CLI::log( sprintf( 'followers: %s', null === $data['followers_count'] ? 'n/a' : (string) $data['followers_count'] ) );
		foreach ( $data['totals'] as $name => $value ) {
			WP_CLI::log( sprintf( '%s: %s', $name, null === $value ? 'n/a' : (string) $value ) );
		}
	}

	/**
	 * Get comments on an Instagram post.
	 *
	 * ## OPTIONS
	 *
	 * <media_id>
	 * : The Instagram media ID.
	 *
	 * [--limit=<limit>]
	 * : Number of comments to return.
	 * ---
	 * default: 25
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine-socials instagram comments 17891234567890
	 *     wp datamachine-socials instagram comments 17891234567890 --limit=10
	 */
	public function comments( $args, $assoc_args ) {
		$media_id = $args[0];
		$ability  = $this->get_ability();

		$result = $ability->execute( array(
			'action'   => 'comments',
			'media_id' => $media_id,
			'limit'    => absint( $assoc_args['limit'] ?? 25 ),
		) );

		$result = $this->require_success( $result );

		$data     = $result['data'];
		$comments = $data['comments'] ?? array();
		$format   = $assoc_args['format'] ?? 'table';

		if ( empty( $comments ) ) {
			WP_CLI::warning( 'No comments found.' );
			return;
		}

		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}

		WP_CLI::success( "Found {$data['count']} comments" );
		WP_CLI::log( '' );

		foreach ( $comments as $comment ) {
			$username = $comment['username'] ?? 'unknown';
			$text     = $comment['text'] ?? '';
			$likes    = $comment['like_count'] ?? 0;
			$date     = isset( $comment['timestamp'] ) ? wp_date( 'Y-m-d H:i', strtotime( $comment['timestamp'] ) ) : '';

			WP_CLI::log( sprintf( '  @%-20s %s  (%d likes)  %s', $username, $date, $likes, $text ) );
		}
	}

	/**
	 * Reply to an Instagram comment.
	 *
	 * ## OPTIONS
	 *
	 * <comment_id>
	 * : The Instagram comment ID to reply to.
	 *
	 * <message>
	 * : The reply text.
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine-socials instagram reply-comment 1789000000000 "Thanks for listening!"
	 *
	 * @subcommand reply-comment
	 * @alias reply_comment
	 */
	public function reply_comment( $args) {
		$comment_id = $args[0] ?? '';
		$message    = $args[1] ?? '';
		$ability    = $this->get_comment_reply_ability();

		if ( empty( $comment_id ) ) {
			WP_CLI::error( 'Comment ID is required.' );
		}

		if ( empty( $message ) ) {
			WP_CLI::error( 'Reply message is required.' );
		}

		$result = $ability->execute(
			array(
				'comment_id' => $comment_id,
				'message'    => $message,
			)
		);

		$result = $this->require_success( $result );

		WP_CLI::success( 'Instagram comment reply posted successfully!' );
		WP_CLI::log( 'Comment ID: ' . ( $result['data']['comment_id'] ?? $comment_id ) );
		WP_CLI::log( 'Reply ID:   ' . ( $result['data']['reply_id'] ?? '' ) );
	}

	/**
	 * Send a private reply (DM) to the author of an Instagram comment.
	 *
	 * Meta allows one private reply per comment, within 7 days of the comment.
	 *
	 * ## OPTIONS
	 *
	 * <comment_id>
	 * : The Instagram comment ID.
	 *
	 * <message>
	 * : The direct message text.
	 *
	 * [--comment-timestamp=<timestamp>]
	 * : Comment time (ISO 8601 or Unix seconds). Looked up from Graph when omitted.
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine-socials instagram private-reply 1789000000000 "Here is the link: https://example.com/post"
	 *
	 * @subcommand private-reply
	 * @alias private_reply
	 */
	public function private_reply( $args, $assoc_args ) {
		$input = array(
			'comment_id' => $args[0] ?? '',
			'message'    => $args[1] ?? '',
		);
		if ( ! empty( $assoc_args['comment-timestamp'] ) ) {
			$input['comment_timestamp'] = (string) $assoc_args['comment-timestamp'];
		}

		$result = $this->require_success( $this->get_named_ability( 'datamachine/instagram-private-reply' )->execute( $input ) );

		WP_CLI::success( 'Instagram private reply sent.' );
		WP_CLI::log( 'Comment ID: ' . ( $result['data']['comment_id'] ?? '' ) );
		WP_CLI::log( 'Message ID: ' . ( $result['data']['message_id'] ?? '' ) );
	}

	/**
	 * Comment-keyword DMs: enable/disable per media, list, process one comment, poll, or manage settings.
	 *
	 * Keyword DMs are opt-in per media item. `enable` works for any media on the
	 * connected account, including posts not published through Data Machine and
	 * not tied to a WordPress post.
	 *
	 * There is no built-in keyword or DM template. `enable` needs --keyword and
	 * --template unless the matching site default was set with `settings`.
	 * Keywords can be words or emoji.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : What to do.
	 * ---
	 * options:
	 *   - enable
	 *   - disable
	 *   - list
	 *   - process
	 *   - poll
	 *   - settings
	 * ---
	 *
	 * [--comment-id=<id>]
	 * : (process) Comment ID.
	 *
	 * [--media-id=<id>]
	 * : (enable, disable) Media to configure. (process) Media ID the comment is on. (poll) Scan only this media item.
	 *
	 * [--permalink=<url>]
	 * : (enable, disable) Instagram post permalink or live story URL.
	 *
	 * [--story]
	 * : (enable) Treat --media-id as a story ID and verify it against the account's live stories. Not needed with a story URL.
	 *
	 * [--rules=<json>]
	 * : (enable) Ordered JSON rule list, replacing all existing rules. Do not combine with flat rule flags.
	 *
	 * [--url=<destination>]
	 * : (enable) Link sent in the DM. Required unless --post-id is given or the media already has one.
	 *
	 * [--keyword=<keyword>]
	 * : (enable, settings) Keyword(s), comma-separated; words or emoji. Required on enable unless site default keywords are set.
	 *
	 * [--template=<template>]
	 * : (enable, settings) DM template with {url} and optional {title}. Required on enable unless a site default template is set.
	 *
	 * [--title=<title>]
	 * : (enable) Optional {title} value.
	 *
	 * [--public-reply=<bool>]
	 * : (enable, settings) Also post a public reply to the comment (true/false). Site default (off) when omitted.
	 *
	 * [--public-reply-text=<text>]
	 * : (enable, settings) Public reply text.
	 *
	 * [--enabled-only]
	 * : (list) Only list enabled media.
	 *
	 * [--text=<text>]
	 * : (process) Comment text.
	 *
	 * [--from-id=<id>]
	 * : (process) Commenter Instagram-scoped ID.
	 *
	 * [--from-username=<username>]
	 * : (process) Commenter username.
	 *
	 * [--timestamp=<timestamp>]
	 * : (process) Comment time (ISO 8601 or Unix seconds).
	 *
	 * [--limit=<n>]
	 * : (poll) Number of recent media items to scan.
	 *
	 * [--dry-run]
	 * : (process, poll) Report what would be sent without sending.
	 *
	 * [--post-id=<id>]
	 * : (settings) Read/update per-post overrides instead of site defaults. (enable) Link the media to a WordPress post (permalink is the destination fallback).
	 *
	 * [--set=<json>]
	 * : (settings) JSON settings patch, e.g. '{"keywords":["GUIDE","🥶"],"template":"Here is the guide: {url}","public_reply":false}'. Merged with --keyword/--template/--public-reply flags.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: json
	 * options:
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine-socials instagram keyword-dm enable --media-id=18125124394961514 --url=https://example.com/story --keyword=GUIDE --template="Here is the guide: {url}"
	 *     wp datamachine-socials instagram keyword-dm settings --keyword="🥶,COLD" --template="Stay warm: {title} {url}"
	 *     wp datamachine-socials instagram keyword-dm enable --permalink=https://www.instagram.com/p/DgrF9tYjEjf/ --url=https://example.com/story --title="Great Show"
	 *     wp datamachine-socials instagram keyword-dm disable --media-id=18125124394961514
	 *     wp datamachine-socials instagram keyword-dm list
	 *     wp datamachine-socials instagram keyword-dm process --comment-id=178 --media-id=179 --text="GUIDE please" --from-username=someone --dry-run
	 *     wp datamachine-socials instagram keyword-dm poll --limit=5
	 *     wp datamachine-socials instagram keyword-dm settings
	 *     wp datamachine-socials instagram keyword-dm settings --set='{"poll_enabled":true,"poll_interval":15}'
	 *     wp datamachine-socials instagram keyword-dm settings --post-id=42 --set='{"destination_url":"https://example.com/gallery"}'
	 *
	 * @subcommand keyword-dm
	 * @alias keyword_dm
	 */
	public function keyword_dm( $args, $assoc_args ) {
		$action  = $args[0] ?? '';
		$dry_run = ! empty( $assoc_args['dry-run'] );

		switch ( $action ) {
			case 'enable':
			case 'disable':
				$input   = array();
				$targets = array(
					'media-id'  => 'media_id',
					'permalink' => 'permalink',
				);
				foreach ( $targets as $flag => $key ) {
					if ( ! empty( $assoc_args[ $flag ] ) ) {
						$input[ $key ] = (string) $assoc_args[ $flag ];
					}
				}
				if ( empty( $input ) ) {
					WP_CLI::error( 'Pass --media-id=<id> or --permalink=<url>.' );
					return;
				}
				if ( 'enable' === $action ) {
					if ( ! empty( $assoc_args['story'] ) ) {
						$input['is_story'] = true;
					}
					if ( isset( $assoc_args['rules'] ) ) {
						$input['rules'] = self::decode_keyword_dm_rules( (string) $assoc_args['rules'] );
					}
					$map = array(
						'url'               => 'destination_url',
						'keyword'           => 'keywords',
						'template'          => 'template',
						'title'             => 'title',
						'public-reply-text' => 'public_reply_text',
					);
					foreach ( $map as $flag => $key ) {
						if ( isset( $assoc_args[ $flag ] ) ) {
							$input[ $key ] = (string) $assoc_args[ $flag ];
						}
					}
					if ( isset( $assoc_args['public-reply'] ) ) {
						$input['public_reply'] = filter_var( $assoc_args['public-reply'], FILTER_VALIDATE_BOOLEAN );
					}
					if ( ! empty( $assoc_args['post-id'] ) ) {
						$input['post_id'] = absint( $assoc_args['post-id'] );
					}
				}
				$result = $this->get_named_ability( 'datamachine/instagram-keyword-dm-' . $action )->execute( $input );
				break;
			case 'list':
				$result = $this->get_named_ability( 'datamachine/instagram-keyword-dm-list' )->execute(
					array( 'enabled_only' => ! empty( $assoc_args['enabled-only'] ) )
				);
				break;
			case 'process':
				$result = $this->get_named_ability( 'datamachine/instagram-keyword-dm-process' )->execute(
					array(
						'comment_id'    => (string) ( $assoc_args['comment-id'] ?? '' ),
						'media_id'      => (string) ( $assoc_args['media-id'] ?? '' ),
						'text'          => (string) ( $assoc_args['text'] ?? '' ),
						'from_id'       => (string) ( $assoc_args['from-id'] ?? '' ),
						'from_username' => (string) ( $assoc_args['from-username'] ?? '' ),
						'timestamp'     => (string) ( $assoc_args['timestamp'] ?? '' ),
						'dry_run'       => $dry_run,
					)
				);
				break;
			case 'poll':
				$input = array( 'dry_run' => $dry_run );
				if ( ! empty( $assoc_args['limit'] ) ) {
					$input['media_limit'] = absint( $assoc_args['limit'] );
				}
				if ( ! empty( $assoc_args['media-id'] ) ) {
					$input['media_id'] = (string) $assoc_args['media-id'];
				}
				$result = $this->get_named_ability( 'datamachine/instagram-keyword-dm-poll' )->execute( $input );
				break;
			case 'settings':
				$input = array( 'action' => 'get' );
				if ( ! empty( $assoc_args['post-id'] ) ) {
					$input['post_id'] = absint( $assoc_args['post-id'] );
				}
				$patch = array();
				if ( isset( $assoc_args['set'] ) ) {
					$patch = json_decode( (string) $assoc_args['set'], true );
					if ( ! is_array( $patch ) ) {
						WP_CLI::error( '--set must be a JSON object.' );
						return;
					}
				}
				$patch = array_merge( $patch, self::keyword_dm_settings_flags( $assoc_args ) );
				if ( ! empty( $patch ) ) {
					$input['action']   = 'update';
					$input['settings'] = $patch;
				}
				$result = $this->get_named_ability( 'datamachine/instagram-keyword-dm-settings' )->execute( $input );
				break;
			default:
				WP_CLI::error( 'Action must be one of: enable, disable, list, process, poll, settings.' );
				return;
		}

		$result = $this->require_success( $result );
		WP_CLI::log( (string) wp_json_encode( $result['data'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}

	/**
	 * Settings patch from the --keyword/--template/--public-reply* flags.
	 *
	 * @param array $assoc_args CLI flags.
	 * @return array
	 */
	private static function keyword_dm_settings_flags( array $assoc_args ): array {
		$patch = array();
		$map   = array(
			'keyword'           => 'keywords',
			'template'          => 'template',
			'public-reply-text' => 'public_reply_text',
		);
		foreach ( $map as $flag => $key ) {
			if ( isset( $assoc_args[ $flag ] ) ) {
				$patch[ $key ] = (string) $assoc_args[ $flag ];
			}
		}
		if ( isset( $assoc_args['public-reply'] ) ) {
			$patch['public_reply'] = filter_var( $assoc_args['public-reply'], FILTER_VALIDATE_BOOLEAN );
		}

		return $patch;
	}

	/**
	 * Build `keyword_dm` publish options from --keyword-dm* flags.
	 *
	 * @param array $assoc_args CLI flags.
	 * @return array|null Null when neither opt-in flag was passed.
	 */
	private static function keyword_dm_publish_options( array $assoc_args ): ?array {
		if ( isset( $assoc_args['keyword-dm-rules'] ) ) {
			if ( array_intersect_key( $assoc_args, array_flip( array( 'keyword-dm', 'keyword-dm-url', 'keyword-dm-template' ) ) ) ) {
				WP_CLI::error( '--keyword-dm-rules cannot be combined with the flat --keyword-dm flags.' );
			}
			return array( 'rules' => self::decode_keyword_dm_rules( (string) $assoc_args['keyword-dm-rules'] ) );
		}
		if ( ! isset( $assoc_args['keyword-dm'] ) ) {
			return null;
		}

		$options = array( 'enabled' => true );
		if ( is_string( $assoc_args['keyword-dm'] ) && '' !== $assoc_args['keyword-dm'] ) {
			$options['keywords'] = $assoc_args['keyword-dm'];
		}
		if ( ! empty( $assoc_args['keyword-dm-url'] ) ) {
			$options['destination_url'] = (string) $assoc_args['keyword-dm-url'];
		}
		if ( ! empty( $assoc_args['keyword-dm-template'] ) ) {
			$options['template'] = (string) $assoc_args['keyword-dm-template'];
		}

		return $options;
	}

	/** Decode the list container without treating a JSON object as an array. */
	private static function decode_keyword_dm_rules( string $json ): array {
		$rules = json_decode( $json );
		if ( ! is_array( $rules ) || ! $rules ) {
			WP_CLI::error( 'Keyword DM rules must be a non-empty JSON array.' );
		}
		return json_decode( $json, true );
	}

	/**
	 * Configure or inspect Instagram webhook subscriptions.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : subscribe or status.
	 *
	 * [--flow=<id>]
	 * : Flow with an enabled Meta webhook trigger (required for subscribe).
	 *
	 * [--fields=<fields>]
	 * : Comma-separated Instagram fields to add (default: comments).
	 *
	 * [--replace-callback]
	 * : Move all existing Instagram fields to this flow if the callback differs.
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine-socials instagram webhook subscribe --flow=42 --fields=comments,messages
	 *     wp datamachine-socials instagram webhook status
	 */
	public function webhook( $args, $assoc_args ): void {
		$action = $args[0] ?? '';
		$input  = array();
		if ( 'subscribe' === $action ) {
			$flow_id = filter_var( $assoc_args['flow'] ?? '', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
			if ( false === $flow_id ) {
				WP_CLI::error( 'Provide a positive integer with --flow=<id>.' );
				return;
			}
			$input = array(
				'flow_id'          => $flow_id,
				'fields'           => array_map( 'trim', explode( ',', $assoc_args['fields'] ?? 'comments' ) ),
				'replace_callback' => ! empty( $assoc_args['replace-callback'] ),
			);
		} elseif ( 'status' !== $action || $assoc_args ) {
			WP_CLI::error( 'Use webhook subscribe --flow=<id> or webhook status (no options).' );
			return;
		}

		$result = $this->get_named_ability( 'datamachine/instagram-webhook-' . $action )->execute( empty( $input ) ? null : $input );
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return;
		}
		WP_CLI::line( wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
	}

	/**
	 * Show Instagram authentication status.
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine-socials instagram status
	 */
	public function status( $args, $assoc_args ) {
		unset( $args );
		unset( $assoc_args );
		$provider = CredentialResolver::provider( 'instagram', 'Instagram', false, InstagramAuth::class );

		WP_CLI::log( 'Instagram Integration Status' );
		WP_CLI::log( '---' );

		if ( is_wp_error( $provider ) ) {
			WP_CLI::log( 'Provider:      Not found' );
			return;
		}

		$authenticated = $provider->is_authenticated();
		WP_CLI::log( 'Authenticated: ' . ( $authenticated ? 'Yes' : 'No' ) );

		WP_CLI::log( 'Configured:    ' . ( $provider->is_configured() ? 'Yes' : 'No' ) );

		$username = $provider->get_username();
		if ( $username ) {
			WP_CLI::log( 'Username:      @' . $username );
		}

		$user_id = $provider->get_user_id();
		if ( $user_id ) {
			WP_CLI::log( 'User ID:       ' . $user_id );
		}

		$details = $provider->get_account_details();
		if ( $details && ! empty( $details['page_access_token'] ) ) {
			WP_CLI::log( 'Token type:   Page token (no expiry)' );
			if ( ! empty( $details['page_id'] ) ) {
				WP_CLI::log( 'Page ID:      ' . $details['page_id'] );

				$live = $provider->get_live_page_subscription_status();

				if ( null !== $live ) {
					$subscribed = $live['subscribed'];
					$fields     = $live['fields'];
				} else {
					$subscribed = ! empty( $details['page_subscribed'] );
					$fields     = $details['page_subscribed_fields'] ?? array();
				}

				$fields_suffix = ( $subscribed && ! empty( $fields ) ) ? ' (' . implode( ', ', $fields ) . ')' : '';
				WP_CLI::log( 'Subscribed:   ' . ( $subscribed ? 'Yes' : 'No' ) . $fields_suffix . ( null === $live ? ' [stored value; live check failed]' : '' ) );
			}
		} elseif ( $details && ! empty( $details['token_expires_at'] ) ) {
			WP_CLI::log( 'Token type:   User token (legacy)' );
			$expires_at = intval( $details['token_expires_at'] );
			$remaining  = $expires_at - time();

			if ( $remaining > 0 ) {
				$days = round( $remaining / DAY_IN_SECONDS );
				WP_CLI::log( "Token expires: in {$days} days" );
			} else {
				WP_CLI::log( 'Token expires: EXPIRED (will auto-refresh)' );
			}
		}

		$next_cron = wp_next_scheduled( 'datamachine_refresh_token_instagram' );
		if ( $next_cron ) {
			WP_CLI::log( 'Next cron:     ' . wp_date( 'Y-m-d H:i:s', $next_cron ) );
		}
	}

	/**
	 * Edit caption of an Instagram post.
	 *
	 * ## OPTIONS
	 *
	 * <media_id>
	 * : The Instagram media ID.
	 *
	 * <caption>
	 * : New caption text.
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine-socials instagram edit-caption 17891234567890 "New caption here"
	 *
	 * @subcommand edit-caption
	 * @alias edit_caption
	 */
	public function edit_caption( $args) {
		$media_id = $args[0];
		$caption  = $args[1] ?? '';
		$ability  = $this->get_update_ability();

		if ( empty( $caption ) ) {
			WP_CLI::error( 'Caption is required.' );
		}

		$result = $ability->execute( array(
			'action'   => 'edit',
			'media_id' => $media_id,
			'caption'  => $caption,
		) );

		$result = $this->require_success( $result );

		WP_CLI::success( 'Caption updated successfully!' );
		WP_CLI::log( 'Media ID: ' . $result['data']['media_id'] );
	}

	/**
	 * Delete an Instagram post.
	 *
	 * ## OPTIONS
	 *
	 * <media_id>
	 * : The Instagram media ID to delete.
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine-socials instagram delete 17891234567890
	 */
	public function delete( $args, $assoc_args ) {
		unset( $assoc_args );
		$media_id = $args[0];
		$ability  = $this->get_delete_ability();

		$result = $ability->execute( array(
			'media_id' => $media_id,
		) );

		$result = $this->require_success( $result );

		WP_CLI::success( 'Post deleted successfully!' );
		WP_CLI::log( 'Media ID: ' . $result['data']['media_id'] );
	}

	/**
	 * Archive an Instagram post (hide from profile).
	 *
	 * ## OPTIONS
	 *
	 * <media_id>
	 * : The Instagram media ID to archive.
	 *
	 * ## EXAMPLES
	 *
	 *     wp datamachine-socials instagram archive 17891234567890
	 */
	public function archive( $args, $assoc_args ) {
		unset( $assoc_args );
		$media_id = $args[0];
		$ability  = $this->get_update_ability();

		$result = $ability->execute( array(
			'action'   => 'archive',
			'media_id' => $media_id,
		) );

		$result = $this->require_success( $result );

		WP_CLI::success( 'Post archived successfully!' );
		WP_CLI::log( 'Media ID: ' . $result['data']['media_id'] );
	}

	/**
	 * Publish to Instagram.
	 *
	 * Posts content to Instagram with optional images. Wraps the
	 * datamachine/instagram-publish ability.
	 *
	 * ## OPTIONS
	 *
	 * <caption>
	 * : The caption text for the post.
	 *
	 * [--image=<url>...]
	 * : JPEG image URL (.jpg or .jpeg). Can be specified multiple times for carousel (up to 20).
	 *
	 * [--aspect-ratio=<ratio>]
	 * : Aspect ratio for images.
	 * ---
	 * default: 4:5
	 * options:
	 *   - 1:1
	 *   - 4:5
	 *   - 3:4
	 *   - 1.91:1
	 * ---
	 *
	 * [--source-url=<url>]
	 * : Source URL to attribute.
	 *
	 * [--collaborators=<usernames>]
	 * : Comma-separated Instagram usernames to invite as collaborators (up to 3).
	 *
	 * [--location-id=<page_id>]
	 * : Facebook Page ID of a place to tag as the post location.
	 *
	 * [--keyword-dm=<keyword>]
	 * : Opt this post into comment-keyword DMs with this keyword (comma-separated for several; words or emoji), e.g. GUIDE. Pass it bare (--keyword-dm) to use the site default keywords; fails when none are set.
	 *
	 * [--keyword-dm-url=<url>]
	 * : Link sent in the keyword DM. Defaults to --source-url.
	 *
	 * [--keyword-dm-template=<template>]
	 * : Keyword DM template with {url} and optional {title}. Required unless a site default template is set.
	 *
	 * [--publish-at=<datetime>]
	 * : Schedule instead of publishing now. ISO 8601 with timezone (e.g. 2026-10-19T12:00:00-04:00) or a Unix timestamp. Manage with `wp datamachine-socials scheduled`.
	 *
	 * [--keyword-dm-rules=<json>]
	 * : Opt in using an ordered JSON rule list. Do not combine with flat keyword DM flags.
	 *
	 * ## EXAMPLES
	 *
	 *     # Post with caption only
	 *     wp datamachine-socials instagram publish "Check out our new show!"
	 *
	 *     # Post with image
	 *     wp datamachine-socials instagram publish "Tonight's lineup 🎶" --image=https://example.com/flyer.jpg
	 *
	 *     # Carousel post with multiple images
	 *     wp datamachine-socials instagram publish "Best moments" --image=https://example.com/1.jpg --image=https://example.com/2.jpg
	 *
	 *     # Post with custom aspect ratio
	 *     wp datamachine-socials instagram publish "Wide shot" --image=https://example.com/wide.jpg --aspect-ratio=1.91:1
	 */
	public function publish( $args, $assoc_args ) {
		$caption = $args[0] ?? '';

		if ( empty( $caption ) ) {
			WP_CLI::error( 'Caption is required.' );
		}

		$publish_ability = $this->get_publish_ability();

		$input = array(
			'content' => $caption,
		);

		$verb = empty( $assoc_args['publish-at'] ) ? 'Publishing to' : 'Scheduling for';

		// Collect image URLs (--image can be repeated)
		if ( ! empty( $assoc_args['image'] ) ) {
			$images              = is_array( $assoc_args['image'] ) ? $assoc_args['image'] : array( $assoc_args['image'] );
			$input['image_urls'] = $images;

			if ( count( $images ) > InstagramPublishAbility::MAX_CAROUSEL_IMAGES ) {
				WP_CLI::error( sprintf( 'Instagram supports a maximum of %d images per carousel.', InstagramPublishAbility::MAX_CAROUSEL_IMAGES ) );
			}

			$count_label = count( $images ) > 1 ? count( $images ) . ' images (carousel)' : '1 image';
			WP_CLI::log( "{$verb} Instagram with {$count_label}..." );
		} else {
			WP_CLI::log( "{$verb} Instagram (text only)..." );
		}

		if ( ! empty( $assoc_args['aspect-ratio'] ) ) {
			$input['aspect_ratio'] = $assoc_args['aspect-ratio'];
		}

		if ( ! empty( $assoc_args['source-url'] ) ) {
			$input['source_url'] = $assoc_args['source-url'];
		}
		if ( ! empty( $assoc_args['collaborators'] ) ) {
			$input['collaborators'] = array_values( array_filter( array_map( 'trim', explode( ',', (string) $assoc_args['collaborators'] ) ) ) );
		}
		if ( ! empty( $assoc_args['location-id'] ) ) {
			$input['location_id'] = (string) $assoc_args['location-id'];
		}
		$keyword_dm = self::keyword_dm_publish_options( $assoc_args );
		if ( null !== $keyword_dm ) {
			$input['keyword_dm'] = $keyword_dm;
		}
		if ( ! empty( $assoc_args['publish-at'] ) ) {
			$this->schedule_publish( $input, (string) $assoc_args['publish-at'] );
			return;
		}

		$result = $publish_ability->execute( $input );

		$result = $this->require_success( $result );

		WP_CLI::success( 'Published to Instagram!' );
		WP_CLI::log( 'Media ID:  ' . ( $result['media_id'] ?? '' ) );
		WP_CLI::log( 'Permalink: ' . ( $result['permalink'] ?? '' ) );
		if ( isset( $result['keyword_dm'] ) ) {
			WP_CLI::log( 'Keyword DM: ' . ( ! empty( $result['keyword_dm']['enabled'] ) ? 'enabled' : 'not enabled (' . ( $result['keyword_dm']['error'] ?? 'unknown' ) . ')' ) );
		}
	}

	/**
	 * Publish a Reel (video) to Instagram.
	 *
	 * Posts a video as an Instagram Reel. The video must be hosted at
	 * a publicly accessible URL.
	 *
	 * ## OPTIONS
	 *
	 * <caption>
	 * : The caption text for the Reel.
	 *
	 * --video=<url>
	 * : Public URL of the video file (required).
	 *
	 * [--cover=<url>]
	 * : Optional cover image URL for the Reel.
	 *
	 * [--no-feed]
	 * : Don't share the Reel to the main profile feed.
	 *
	 * [--source-url=<url>]
	 * : Source URL to attribute.
	 *
	 * [--collaborators=<usernames>]
	 * : Comma-separated Instagram usernames to invite as collaborators (up to 3).
	 *
	 * [--location-id=<page_id>]
	 * : Facebook Page ID of a place to tag as the post location.
	 *
	 * [--keyword-dm=<keyword>]
	 * : Opt this post into comment-keyword DMs with this keyword (comma-separated for several; words or emoji), e.g. GUIDE. Pass it bare (--keyword-dm) to use the site default keywords; fails when none are set.
	 *
	 * [--keyword-dm-url=<url>]
	 * : Link sent in the keyword DM. Defaults to --source-url.
	 *
	 * [--keyword-dm-template=<template>]
	 * : Keyword DM template with {url} and optional {title}. Required unless a site default template is set.
	 *
	 * [--publish-at=<datetime>]
	 * : Schedule instead of publishing now. ISO 8601 with timezone (e.g. 2026-10-19T12:00:00-04:00) or a Unix timestamp. Manage with `wp datamachine-socials scheduled`.
	 *
	 * [--keyword-dm-rules=<json>]
	 * : Opt in using an ordered JSON rule list. Do not combine with flat keyword DM flags.
	 *
	 * ## EXAMPLES
	 *
	 *     # Publish a Reel
	 *     wp datamachine-socials instagram publish-reel "Check this out!" --video=https://example.com/clip.mp4
	 *
	 *     # Reel with cover image
	 *     wp datamachine-socials instagram publish-reel "New track" --video=https://example.com/clip.mp4 --cover=https://example.com/thumb.jpg
	 *
	 *     # Reel without sharing to feed
	 *     wp datamachine-socials instagram publish-reel "Behind the scenes" --video=https://example.com/bts.mp4 --no-feed
	 *
	 * @subcommand publish-reel
	 * @alias publish_reel
	 */
	public function publish_reel( $args, $assoc_args ) {
		$caption = $args[0] ?? '';

		if ( empty( $caption ) ) {
			WP_CLI::error( 'Caption is required.' );
		}

		if ( empty( $assoc_args['video'] ) ) {
			WP_CLI::error( 'Video URL is required. Use --video=<url>.' );
		}

		$publish_ability = $this->get_publish_ability();

		$input = array(
			'content'    => $caption,
			'media_kind' => 'reel',
			'video_url'  => $assoc_args['video'],
		);

		if ( ! empty( $assoc_args['cover'] ) ) {
			$input['cover_url'] = $assoc_args['cover'];
		}

		if ( isset( $assoc_args['no-feed'] ) ) {
			$input['share_to_feed'] = false;
		}

		if ( ! empty( $assoc_args['source-url'] ) ) {
			$input['source_url'] = $assoc_args['source-url'];
		}
		if ( ! empty( $assoc_args['collaborators'] ) ) {
			$input['collaborators'] = array_values( array_filter( array_map( 'trim', explode( ',', (string) $assoc_args['collaborators'] ) ) ) );
		}
		if ( ! empty( $assoc_args['location-id'] ) ) {
			$input['location_id'] = (string) $assoc_args['location-id'];
		}
		$keyword_dm = self::keyword_dm_publish_options( $assoc_args );
		if ( null !== $keyword_dm ) {
			$input['keyword_dm'] = $keyword_dm;
		}
		if ( ! empty( $assoc_args['publish-at'] ) ) {
			$this->schedule_publish( $input, (string) $assoc_args['publish-at'] );
			return;
		}

		WP_CLI::log( 'Publishing Reel to Instagram...' );
		WP_CLI::log( 'Video processing may take up to 60 seconds.' );

		$result = $publish_ability->execute( $input );

		$result = $this->require_success( $result );

		WP_CLI::success( 'Reel published to Instagram!' );
		WP_CLI::log( 'Media ID:  ' . ( $result['media_id'] ?? '' ) );
		WP_CLI::log( 'Permalink: ' . ( $result['permalink'] ?? '' ) );
		if ( isset( $result['keyword_dm'] ) ) {
			WP_CLI::log( 'Keyword DM: ' . ( ! empty( $result['keyword_dm']['enabled'] ) ? 'enabled' : 'not enabled (' . ( $result['keyword_dm']['error'] ?? 'unknown' ) . ')' ) );
		}
	}

	/**
	 * List the connected Instagram account's live stories as JSON.
	 *
	 * ## OPTIONS
	 *
	 * [--after=<cursor>]
	 * : Pagination cursor from the preceding page.
	 */
	public function stories( $args, $assoc_args ): void {
		$result = $this->get_ability()->execute( array(
			'action' => 'stories',
			'after'  => (string) ( $assoc_args['after'] ?? '' ),
		) );
		$result = $this->require_success( $result );
		WP_CLI::print_value( $result['data'], array( 'format' => 'json' ) );
	}

	/**
	 * Publish a Story to Instagram.
	 *
	 * Publishes an ephemeral Instagram Story from an image or video URL.
	 * Stories are visible for 24 hours and do not support captions via the API.
	 *
	 * ## OPTIONS
	 *
	 * [--image=<url>]
	 * : Public URL of an image for the Story. Use either --image or --video.
	 *
	 * [--video=<url>]
	 * : Public URL of a video for the Story. Use either --image or --video.
	 *
	 * [--keyword-dm=<keyword>]
	 * : Opt into story-reply keyword DMs with these comma-separated keywords. Pass it bare to use site defaults.
	 *
	 * [--keyword-dm-url=<url>]
	 * : Destination link to send.
	 *
	 * [--keyword-dm-template=<template>]
	 * : DM template with {url} and optional {title}.
	 *
	 * [--keyword-dm-rules=<json>]
	 * : Ordered JSON rules list, instead of the flat --keyword-dm flags.
	 *
	 * ## EXAMPLES
	 *
	 *     # Publish an image Story
	 *     wp datamachine-socials instagram publish-story --image=https://example.com/photo.jpg
	 *
	 *     # Publish a video Story
	 *     wp datamachine-socials instagram publish-story --video=https://example.com/clip.mp4
	 *
	 * @subcommand publish-story
	 * @alias publish_story
	 */
	public function publish_story( $args, $assoc_args ) {
		unset( $args ); // unused positional args.
		$image_url = $assoc_args['image'] ?? '';
		$video_url = $assoc_args['video'] ?? '';

		if ( empty( $image_url ) && empty( $video_url ) ) {
			WP_CLI::error( 'An image or video URL is required. Use --image=<url> or --video=<url>.' );
		}

		if ( ! empty( $image_url ) && ! empty( $video_url ) ) {
			WP_CLI::error( 'Provide either --image or --video, not both.' );
		}

		$publish_ability = $this->get_publish_ability();

		$input      = array(
			'content'    => 'Story', // Content is required by the ability but not used for Stories.
			'media_kind' => 'story',
		);
		$keyword_dm = self::keyword_dm_publish_options( $assoc_args );
		if ( null !== $keyword_dm ) {
			$input['keyword_dm'] = $keyword_dm;
		}

		if ( ! empty( $video_url ) ) {
			$input['video_url'] = $video_url;
			WP_CLI::log( 'Publishing video Story to Instagram...' );
			WP_CLI::log( 'Video processing may take up to 60 seconds.' );
		} else {
			$input['story_image_url'] = $image_url;
			WP_CLI::log( 'Publishing image Story to Instagram...' );
		}

		$result = $publish_ability->execute( $input );

		$result = $this->require_success( $result );

		WP_CLI::success( 'Story published to Instagram!' );
		WP_CLI::log( 'Media ID:  ' . ( $result['media_id'] ?? '' ) );
		WP_CLI::log( 'Permalink: ' . ( $result['permalink'] ?? '(Stories may not have permalinks)' ) );
		if ( isset( $result['keyword_dm'] ) ) {
			WP_CLI::log( 'Keyword DM: ' . ( ! empty( $result['keyword_dm']['enabled'] ) ? 'enabled' : 'not enabled (' . ( $result['keyword_dm']['error'] ?? 'unknown' ) . ')' ) );
		}
	}

	/**
	 * Queue a publish for later through datamachine/social-publish-scheduled.
	 *
	 * @param array  $input      Instagram publish ability input.
	 * @param string $publish_at ISO 8601 datetime or Unix timestamp.
	 */
	private function schedule_publish( array $input, string $publish_at ): void {
		$ability = wp_get_ability( 'datamachine/social-publish-scheduled' );
		if ( ! $ability ) {
			WP_CLI::error( 'datamachine/social-publish-scheduled ability not registered.' );
		}

		$result = $ability->execute(
			array(
				'platform'   => 'instagram',
				'payload'    => $input,
				'publish_at' => $publish_at,
			)
		);

		if ( is_wp_error( $result ) || empty( $result['success'] ) ) {
			WP_CLI::error( is_wp_error( $result ) ? $result->get_error_message() : ( $result['error'] ?? 'Scheduling failed' ) );
		}

		WP_CLI::success( 'Instagram post scheduled.' );
		WP_CLI::log( 'Schedule ID: ' . $result['schedule_id'] );
		WP_CLI::log( 'Publishes:   ' . $result['publish_at'] );
	}

	/**
	 * Halt on a failed ability result; return the successful result array.
	 *
	 * @param mixed $result Ability result.
	 * @return array
	 */
	private function require_success( $result ): array {
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
			return array();
		}
		if ( ! is_array( $result ) || empty( $result['success'] ) ) {
			WP_CLI::error( is_array( $result ) && isset( $result['error'] ) ? (string) $result['error'] : 'Request failed.' );
			return array();
		}
		return $result;
	}

	/**
	 * Get the Instagram publish ability.
	 *
	 * @return \WP_Ability
	 */
	private function get_publish_ability() {
		$ability = wp_get_ability( 'datamachine/instagram-publish' );
		if ( ! $ability instanceof \WP_Ability ) {
			WP_CLI::error( 'datamachine/instagram-publish ability not registered.' );
			exit( 1 ); // WP_CLI::error() already exited; this narrows the return type.
		}

		return $ability;
	}

	/**
	 * Get the Instagram read ability.
	 *
	 * @return \WP_Ability
	 */
	private function get_ability() {
		$ability = wp_get_ability( 'datamachine/instagram-read' );
		if ( ! $ability instanceof \WP_Ability ) {
			WP_CLI::error( 'datamachine/instagram-read ability not registered.' );
			exit( 1 ); // WP_CLI::error() already exited; this narrows the return type.
		}

		return $ability;
	}

	/**
	 * Get the Instagram update ability.
	 *
	 * @return \WP_Ability
	 */
	private function get_update_ability() {
		$ability = wp_get_ability( 'datamachine/instagram-update' );
		if ( ! $ability instanceof \WP_Ability ) {
			WP_CLI::error( 'datamachine/instagram-update ability not registered.' );
			exit( 1 ); // WP_CLI::error() already exited; this narrows the return type.
		}

		return $ability;
	}

	/**
	 * Get the Instagram delete ability.
	 *
	 * @return \WP_Ability
	 */
	private function get_delete_ability() {
		$ability = wp_get_ability( 'datamachine/instagram-delete' );
		if ( ! $ability instanceof \WP_Ability ) {
			WP_CLI::error( 'datamachine/instagram-delete ability not registered.' );
			exit( 1 ); // WP_CLI::error() already exited; this narrows the return type.
		}

		return $ability;
	}

	/**
	 * Get a registered ability by name or halt.
	 *
	 * @param string $name Ability name.
	 * @return \WP_Ability
	 */
	private function get_named_ability( string $name ) {
		$ability = wp_get_ability( $name );
		if ( ! $ability instanceof \WP_Ability ) {
			WP_CLI::error( $name . ' ability not registered.' );
			exit( 1 ); // WP_CLI::error() already exited; this narrows the return type.
		}

		return $ability;
	}

	/**
	 * Get the Instagram comment reply ability.
	 *
	 * @return \WP_Ability
	 */
	private function get_comment_reply_ability() {
		$ability = wp_get_ability( 'datamachine/instagram-comment-reply' );
		if ( ! $ability instanceof \WP_Ability ) {
			WP_CLI::error( 'datamachine/instagram-comment-reply ability not registered.' );
			exit( 1 ); // WP_CLI::error() already exited; this narrows the return type.
		}

		return $ability;
	}
}

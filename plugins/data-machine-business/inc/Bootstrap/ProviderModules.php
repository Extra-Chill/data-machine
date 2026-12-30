<?php
/**
 * Data Machine Business provider module declarations.
 *
 * @package DataMachineBusiness
 */

namespace DataMachineBusiness\Bootstrap;

defined( 'ABSPATH' ) || exit;

final class ProviderModules {

	/** @return ProviderModule[] */
	public static function all(): array {
		$abilities        = array(
			'DataMachine\\Abilities\\AbilityRegistration' => static fn(): bool => class_exists( 'DataMachine\\Abilities\\AbilityRegistration' ),
		);
		$system_tasks     = array(
			'DataMachine\\Engine\\AI\\System\\Tasks\\SystemTask' => static fn(): bool => class_exists( 'DataMachine\\Engine\\AI\\System\\Tasks\\SystemTask' ),
			'DataMachine\\Engine\\Tasks\\TaskScheduler' => static fn(): bool => class_exists( 'DataMachine\\Engine\\Tasks\\TaskScheduler' ),
		);
		$tools            = array(
			'DataMachine\\Engine\\AI\\Tools\\BaseTool' => static fn(): bool => class_exists( 'DataMachine\\Engine\\AI\\Tools\\BaseTool' ),
		);
		$fetch_handlers   = array(
			'DataMachine\\Core\\Steps\\Fetch\\Handlers\\FetchHandler' => static fn(): bool => class_exists( 'DataMachine\\Core\\Steps\\Fetch\\Handlers\\FetchHandler' ),
		);
		$publish_handlers = array(
			'DataMachine\\Core\\Steps\\Publish\\Handlers\\PublishHandler' => static fn(): bool => class_exists( 'DataMachine\\Core\\Steps\\Publish\\Handlers\\PublishHandler' ),
		);

		return array(
			new ProviderModule(
				'indexnow',
				$abilities,
				array( 'datamachine/indexnow-submit', 'datamachine/indexnow-status', 'datamachine/indexnow-generate-key', 'datamachine/indexnow-verify-key' ),
				static fn() => new \DataMachineBusiness\Abilities\SEO\IndexNowAbilities()
			),
			new ProviderModule(
				'google-analytics',
				array_merge( $abilities, $tools ),
				array( 'datamachine/google-analytics', 'tool:google_analytics' ),
				static function (): void {
					new \DataMachineBusiness\Abilities\Analytics\GoogleAnalyticsAbilities();
					new \DataMachineBusiness\Engine\AI\Tools\Global\GoogleAnalytics();
				}
			),
			new ProviderModule(
				'mediavine',
				$abilities,
				array( 'datamachine/mediavine-reports' ),
				static fn() => new \DataMachineBusiness\Abilities\Analytics\MediavineReportsAbilities()
			),
			new ProviderModule(
				'mediavine-revenue-refresh',
				array_merge( $abilities, $system_tasks ),
				array( 'task:mediavine_revenue_refresh' ),
				static fn() => \DataMachineBusiness\Engine\AI\System\Tasks\MediavineRevenueRefreshTask::register()
			),
			new ProviderModule(
				'quickbooks',
				array_merge( $abilities, array(
					// Older core releases may have the provider class without named-account refresh support.
					'DataMachine\\Core\\OAuth\\BaseOAuth2Provider' => static fn(): bool => class_exists( \DataMachine\Core\OAuth\BaseOAuth2Provider::class )
						&& ( new \ReflectionClass( \DataMachine\Core\OAuth\BaseOAuth2Provider::class ) )->hasMethod( 'get_valid_named_access_token' ),
				) ),
				array( 'auth:quickbooks', 'datamachine/quickbooks-read', 'datamachine/quickbooks-companies', 'datamachine/quickbooks-grant', 'datamachine/quickbooks-propose-entries' ),
				static function (): void {
					$auth = new \DataMachineBusiness\OAuth\Providers\QuickBooksAuth();
					add_filter( 'datamachine_auth_providers', static function ( array $providers ) use ( $auth ): array {
						$providers[ $auth::SLUG ] = $auth;
						return $providers;
					} );
					if ( class_exists( \DataMachine\Abilities\AuthAbilities::class ) ) {
						\DataMachine\Abilities\AuthAbilities::clearCache();
					}
					new \DataMachineBusiness\Abilities\QuickBooks\QuickBooksAbilities( $auth );
				}
			),
			new ProviderModule(
				'calendar',
				$abilities,
				array( 'datamachine/calendar-events', 'datamachine/calendar-availability', 'datamachine/calendar-grant' ),
				static fn() => new \DataMachineBusiness\Abilities\Calendar\CalendarAbilities()
			),
			new ProviderModule(
				'microsoft',
				array_merge( $abilities, array(
					'DataMachine\\Core\\Email\\MailboxProvider' => static fn(): bool => interface_exists( \DataMachine\Core\Email\MailboxProvider::class ),
					'DataMachine\\Core\\OAuth\\BaseOAuth2Provider' => static fn(): bool => class_exists( \DataMachine\Core\OAuth\BaseOAuth2Provider::class )
						&& ( new \ReflectionClass( \DataMachine\Core\OAuth\BaseOAuth2Provider::class ) )->hasMethod( 'supports_user_scoped_oauth_callback' ),
				) ),
				array( 'auth:microsoft', 'mailbox:microsoft', 'datamachine/microsoft-connect' ),
				static function (): void {
					$auth = new \DataMachineBusiness\OAuth\Providers\MicrosoftAuth();
					add_filter( 'datamachine_auth_providers', static function ( array $providers ) use ( $auth ): array {
						$providers[ $auth::SLUG ] = $auth;
						return $providers;
					} );
					add_filter( 'datamachine_email_mailbox_providers', static function ( array $factories ) use ( $auth ): array {
						$factories[ $auth::SLUG ] = static fn( array $mailbox ) => new \DataMachineBusiness\Microsoft\OutlookMailbox( $auth->mailbox_client( $mailbox ), $mailbox );
						return $factories;
					} );
					add_filter( 'datamachine_calendar_providers', static function ( array $providers ) use ( $auth ): array {
						$providers[ $auth::SLUG ] = array(
							'connection' => $auth->calendar_connection( ... ),
							'reader'     => $auth->calendar_reader( ... ),
							'grant'      => $auth->set_calendar_grant( ... ),
						);
						return $providers;
					} );
					\DataMachine\Abilities\AuthAbilities::clearCache();
					\DataMachine\Abilities\AbilityRegistration::on_abilities_api_init( static fn() => \DataMachineBusiness\Abilities\Calendar\ConnectAbility::register( $auth::SLUG, 'Microsoft', 'Mailbox address, required for mail.', $auth->begin_connection( ... ) ) );
				}
			),
			new ProviderModule(
				'google-mail-calendar',
				array_merge( $abilities, array(
					'DataMachine\\Core\\Email\\MailboxProvider' => static fn(): bool => interface_exists( \DataMachine\Core\Email\MailboxProvider::class ),
					'User-scoped OAuth callback routing' => static fn(): bool => class_exists( \DataMachine\Core\OAuth\BaseOAuth2Provider::class )
						&& ( new \ReflectionClass( \DataMachine\Core\OAuth\BaseOAuth2Provider::class ) )->hasMethod( 'can_handle_user_scoped_oauth_callback' ),
				) ),
				array( 'auth:google', 'mailbox:google', 'datamachine/google-connect' ),
				static function (): void {
					$auth = new \DataMachineBusiness\OAuth\Providers\GoogleAuth();
					add_filter( 'datamachine_auth_providers', static function ( array $providers ) use ( $auth ): array {
						$providers[ $auth::SLUG ] = $auth;
						return $providers;
					} );
					add_filter( 'datamachine_email_mailbox_providers', static function ( array $factories ) use ( $auth ): array {
						$factories[ $auth::SLUG ] = static fn( array $mailbox ) => new \DataMachineBusiness\Google\GmailMailbox( $auth->mailbox_client( $mailbox ), $mailbox );
						return $factories;
					} );
					add_filter( 'datamachine_calendar_providers', static function ( array $providers ) use ( $auth ): array {
						$providers[ $auth::SLUG ] = array(
							'connection' => $auth->calendar_connection( ... ),
							'reader'     => $auth->calendar_reader( ... ),
							'grant'      => $auth->set_calendar_grant( ... ),
						);
						return $providers;
					} );
					\DataMachine\Abilities\AuthAbilities::clearCache();
					\DataMachine\Abilities\AbilityRegistration::on_abilities_api_init( static fn() => \DataMachineBusiness\Abilities\Calendar\ConnectAbility::register( $auth::SLUG, 'Google', 'Optional email hint for the Google sign-in screen.', $auth->begin_connection( ... ) ) );
				}
			),
			new ProviderModule(
				'stripe',
				$abilities,
				array( 'datamachine/stripe-reports' ),
				static fn() => new \DataMachineBusiness\Abilities\Analytics\StripeReportsAbilities()
			),
			new ProviderModule(
				'impact',
				array_merge( $abilities, $system_tasks ),
				array( 'datamachine/impact-reports', 'task:impact_revenue_refresh' ),
				static function (): void {
					new \DataMachineBusiness\Abilities\Analytics\ImpactReportsAbilities();
					\DataMachineBusiness\Engine\AI\System\Tasks\ImpactRevenueRefreshTask::register();
				}
			),
			new ProviderModule(
				'revenue-ledger',
				array_merge(
					$abilities,
					array(
						'DataMachine\\Core\\Database\\BaseRepository' => static fn(): bool => class_exists( 'DataMachine\\Core\\Database\\BaseRepository' ),
					)
				),
				array( 'datamachine/revenue-ingest', 'datamachine/revenue-query' ),
				static fn() => new \DataMachineBusiness\Abilities\Revenue\RevenueLedgerAbilities()
			),
			new ProviderModule(
				'stripe-payment-links',
				$abilities,
				array( 'datamachine/stripe-stage-payment-link' ),
				static fn() => new \DataMachineBusiness\Abilities\Stripe\StripePaymentLinkAbility()
			),
			new ProviderModule(
				'content-insights',
				$abilities,
				array( 'datamachine/content-performance', 'datamachine/content-flags' ),
				static function (): void {
					new \DataMachineBusiness\Abilities\Analytics\ContentPerformanceAbility();
					new \DataMachineBusiness\Abilities\Analytics\ContentFlagsAbility();
				}
			),
			new ProviderModule(
				'google-sheets',
				array_merge( $abilities, $fetch_handlers, $publish_handlers ),
				array( 'datamachine/fetch-googlesheets', 'datamachine/publish-googlesheets', 'handler:googlesheets_fetch', 'handler:googlesheets_publish' ),
				static function (): void {
					new \DataMachineBusiness\Abilities\GoogleSheets\FetchGoogleSheetsAbility();
					new \DataMachineBusiness\Abilities\GoogleSheets\PublishGoogleSheetsAbility();
					new \DataMachineBusiness\Handlers\GoogleSheets\GoogleSheetsFetch();
					new \DataMachineBusiness\Handlers\GoogleSheets\GoogleSheetsPublish();
				}
			),
			new ProviderModule(
				'google-drive',
				array_merge( $abilities, $fetch_handlers ),
				array( 'datamachine/fetch-googledrive', 'datamachine/list-googledrive-files', 'datamachine/read-googledrive-doc', 'datamachine/download-googledrive', 'handler:googledrive_fetch' ),
				static function (): void {
					new \DataMachineBusiness\Abilities\GoogleDrive\FetchGoogleDriveAbility();
					new \DataMachineBusiness\Abilities\GoogleDrive\ListGoogleDriveFilesAbility();
					new \DataMachineBusiness\Abilities\GoogleDrive\ReadGoogleDriveDocAbility();
					new \DataMachineBusiness\Abilities\GoogleDrive\DownloadGoogleDriveAbility();
					new \DataMachineBusiness\Handlers\GoogleDrive\GoogleDriveFetch();
				}
			),
			new ProviderModule(
				'pagespeed',
				array_merge( $abilities, $tools ),
				array( 'datamachine/pagespeed', 'tool:pagespeed' ),
				static function (): void {
					new \DataMachineBusiness\Abilities\PageSpeed\PageSpeedAbility();
					new \DataMachineBusiness\Tools\PageSpeedTool();
				}
			),
			new ProviderModule(
				'google-search',
				array_merge( $abilities, $tools ),
				array( 'datamachine/google-search', 'tool:google_search' ),
				static function (): void {
					new \DataMachineBusiness\Abilities\Search\GoogleSearchAbility();
					new \DataMachineBusiness\Tools\GoogleSearch();
				}
			),
			new ProviderModule(
				'exa-search',
				array_merge( $abilities, $tools ),
				array( 'datamachine/exa-search', 'tool:exa_search' ),
				static function (): void {
					new \DataMachineBusiness\Abilities\Search\ExaSearchAbility();
					new \DataMachineBusiness\Tools\ExaSearch();
				}
			),
			new ProviderModule(
				'google-search-console',
				array_merge( $abilities, $tools ),
				array( 'datamachine/google-search-console', 'datamachine/gsc-opportunity', 'tool:google_search_console' ),
				static function (): void {
					new \DataMachineBusiness\Abilities\Analytics\GoogleSearchConsoleAbilities();
					new \DataMachineBusiness\Abilities\Analytics\GscOpportunityAbility();
					new \DataMachineBusiness\Tools\GoogleSearchConsole();
				}
			),
			new ProviderModule(
				'slack',
				array_merge( $abilities, $fetch_handlers, $publish_handlers ),
				array( 'datamachine/post-message-slack', 'datamachine/fetch-messages-slack', 'handler:slack_publish', 'handler:slack_fetch' ),
				static function (): void {
					new \DataMachineBusiness\Abilities\Slack\PostMessageSlackAbility();
					new \DataMachineBusiness\Abilities\Slack\FetchMessagesSlackAbility();
					new \DataMachineBusiness\Handlers\Slack\SlackPublish();
					new \DataMachineBusiness\Handlers\Slack\SlackFetch();
				}
			),
			new ProviderModule(
				'discord',
				array_merge( $abilities, $fetch_handlers, $publish_handlers ),
				array( 'datamachine/post-message-discord', 'datamachine/fetch-messages-discord', 'handler:discord_publish', 'handler:discord_fetch' ),
				static function (): void {
					new \DataMachineBusiness\Abilities\Discord\PostMessageDiscordAbility();
					new \DataMachineBusiness\Abilities\Discord\FetchMessagesDiscordAbility();
					new \DataMachineBusiness\Handlers\Discord\DiscordPublish();
					new \DataMachineBusiness\Handlers\Discord\DiscordFetch();
				}
			),
			new ProviderModule(
				'github',
				$fetch_handlers,
				array( 'handler:github' ),
				static fn() => new \DataMachineBusiness\Handlers\GitHub\GitHubFetch()
			),
			new ProviderModule(
				'bing-webmaster',
				array_merge( $abilities, $tools ),
				array( 'datamachine/bing-webmaster', 'tool:bing_webmaster' ),
				static function (): void {
					new \DataMachineBusiness\Abilities\Analytics\BingWebmasterAbilities();
					new \DataMachineBusiness\Tools\BingWebmaster();
				}
			),
			new ProviderModule(
				'amazon-affiliate',
				$tools,
				array( 'tool:amazon_affiliate_link' ),
				static fn() => new \DataMachineBusiness\Tools\AmazonAffiliateLink()
			),
			new ProviderModule(
				'media-hygiene',
				$abilities,
				array( 'datamachine/media-hygiene' ),
				static fn() => new \DataMachineBusiness\Abilities\MediaHygiene\MediaHygieneAbility()
			),
			new ProviderModule(
				'image-diagnostics',
				array_merge( $abilities, $system_tasks ),
				array(
					'datamachine/diagnose-images',
					'datamachine/optimize-images',
					'datamachine/diagnose-broken-image-references',
					'task:image_optimization',
				),
				static function (): void {
					new \DataMachineBusiness\Abilities\Media\ImageOptimizationAbilities();
					new \DataMachineBusiness\Abilities\Media\BrokenImageReferenceAbilities();
					\DataMachineBusiness\Engine\AI\System\Tasks\ImageOptimizationTask::register();
				}
			),
			new ProviderModule(
				'invoice',
				$abilities,
				array( 'datamachine/create-invoice' ),
				static fn() => new \DataMachineBusiness\Abilities\Invoice\CreateInvoiceAbility()
			),
			new ProviderModule(
				'documents',
				$abilities,
				array( 'datamachine/fill-document' ),
				static fn() => new \DataMachineBusiness\Abilities\Documents\FillDocumentAbility()
			),
			new ProviderModule(
				'sendy',
				$abilities,
				array( 'datamachine/sendy-subscribe', 'datamachine/sendy-push-campaign', 'datamachine/sendy-send-campaign', 'datamachine/sendy-list-campaigns', 'datamachine/sendy-get-campaign', 'datamachine/sendy-delete-campaign', 'datamachine/sendy-metrics' ),
				static fn() => new \DataMachineBusiness\Abilities\Sendy\SendyAbilities()
			),
			new ProviderModule(
				'cloudflare',
				$abilities,
				array( 'datamachine/cloudflare-turnstile-list-widgets', 'datamachine/cloudflare-turnstile-get-widget', 'datamachine/cloudflare-turnstile-update-widget-domains' ),
				static fn() => new \DataMachineBusiness\Abilities\Cloudflare\CloudflareTurnstileAbilities()
			),
			new ProviderModule(
				'hetzner',
				$abilities,
				array( 'datamachine/hetzner-list-servers', 'datamachine/hetzner-backup-status', 'datamachine/hetzner-list-volumes', 'datamachine/hetzner-server-metrics', 'health:hetzner_backups', 'wake-signal:hetzner_backups' ),
				static function (): void {
					new \DataMachineBusiness\Abilities\Hetzner\HetznerAbilities();
					\DataMachineBusiness\Abilities\Hetzner\HetznerHealth::register();
				}
			),
		);
	}
}

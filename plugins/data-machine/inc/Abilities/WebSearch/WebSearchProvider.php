<?php
/**
 * Web search provider contract.
 *
 * Providers plug into datamachine/web-search through the
 * `datamachine_web_search_providers` filter. Each provider turns the
 * provider-neutral search input into its own API call and returns
 * normalized results; core owns validation, selection, permissions and
 * site configuration storage.
 *
 * @package DataMachine\Abilities\WebSearch
 */

namespace DataMachine\Abilities\WebSearch;

defined( 'ABSPATH' ) || exit;

interface WebSearchProvider {

	/**
	 * Stable provider id (lowercase, e.g. "exa"). Used for `provider` input,
	 * the site's selected provider and config storage keys.
	 */
	public function get_id(): string;

	/**
	 * Human-readable provider name.
	 */
	public function get_label(): string;

	/**
	 * Site configuration fields, keyed by field name. Same shape as tool
	 * config fields (type, label, description, placeholder). Core stores the
	 * values under this provider's id and exposes them in the web_search tool
	 * config as "{provider_id}_{field}".
	 *
	 * @return array<string, array>
	 */
	public function get_config_fields(): array;

	/**
	 * Whether the stored configuration is enough to search.
	 *
	 * @param array $config This provider's stored configuration.
	 */
	public function is_configured( array $config ): bool;

	/**
	 * One-sentence setup instruction for administrators, shown in the
	 * web_search_not_configured error.
	 */
	public function get_setup_instructions(): string;

	/**
	 * Run a search.
	 *
	 * Input is already validated and normalized by core:
	 * query (string), num_results (int 1-25), include_domains (string[]),
	 * exclude_domains (string[]), start_published_date (string), include_text
	 * (bool) and provider_options (array of provider-specific options).
	 *
	 * Each result row must contain title, url, published_date, author and
	 * snippet (strings), plus text when include_text is true and available.
	 *
	 * Return a WP_Error with a provider-neutral code for upstream failures:
	 * - web_search_quota_exceeded: HTTP 402 or a provider-specific exhausted
	 *   credit, billing budget, or quota response. Not retryable.
	 * - web_search_rate_limited: HTTP 429 or a provider-specific temporary
	 *   rate limit. Retryable after a delay.
	 * - web_search_failed: other upstream failures. Retryable only when
	 *   likely transient (e.g., an upstream timeout or server error).
	 *
	 * Include error data with status (502, the ability's HTTP status),
	 * upstream_status (int, or null if no HTTP status was received), provider
	 * (the id from get_id()), and retryable (bool, a hint for callers).
	 *
	 * @param array $input  Normalized search input.
	 * @param array $config This provider's stored configuration.
	 * @return array|\WP_Error List of result rows, or an error.
	 */
	public function search( array $input, array $config );
}

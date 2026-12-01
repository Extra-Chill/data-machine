# Tiered Fetch

`DataMachineEvents\Core\Fetch\TieredFetcher` is the shared page fetcher used by the Universal Web Scraper (listing pages, pagination, API discovery) and the detail-page enricher. Other callers, such as the venue qualifier, can use it directly:

```php
$result = ( new \DataMachineEvents\Core\Fetch\TieredFetcher() )->fetch( $url, array( 'timeout' => 30 ) );
// $result: success, data, status_code, tier, attempts[], blocked, challenge, error
```

## Tiers

The fetcher stops at the first tier that returns real content. A bot-challenge interstitial does not count as success, even with HTTP 200.

1. `plain`: HttpClient with the DataMachine user agent.
2. `browser_headers`: HttpClient with browser-style headers.
3. `proxy`: browser headers sent through `proxy_url`. This tier runs only when a proxy is configured.
4. `headless`: a headless Chromium render (`--dump-dom`) that lets page JS, including JS challenges, run. It uses `proxy_url` when the proxy has no credentials, because Chromium can't take credentials on the command line. It runs only when `headless_enabled` is set.

The proxy and headless tiers run only after a bot-block signal: a challenge page, HTTP 401/403/429/503, or a dropped connection. An ordinary 404 never starts a browser. Hosts on the web-fetch-guard ticketing blocklist never escalate past browser headers.

Challenge detection lives in `ChallengeDetector`. It currently detects Cloudflare managed challenges, SiteGround `sgcaptcha`, DataDome, Incapsula, and generic "Checking your browser" pages.

## Politeness

- **Per-host rate limit:** waits at least `host_min_interval` seconds between requests to the same host.
- **Tier memory:** remembers the tier that last succeeded for a host for `tier_memory_ttl`. Later scheduled runs start at that tier.
- **Persistent browser profile:** each host gets its own Chromium profile directory (`profile_dir`, which defaults to the WP temp dir), so clearance cookies carry over between runs.
- **Backoff:** after `backoff_threshold` consecutive fully-blocked fetches, the host goes into exponential backoff (`backoff_base`, doubling, capped at `backoff_max`). Fetches during backoff fail immediately without making a request.

## Settings

All settings live in the `data_machine_events_fetch_tiers` option, and the `data_machine_events_fetch_tier_settings` filter can override them. Proxy endpoints and credentials belong only in this option, never in code.

```bash
wp option update data_machine_events_fetch_tiers \
  '{"headless_enabled":true,"proxy_url":"http://user:pass@proxy.example:8000"}' --format=json
```

| Key | Default | Meaning |
| --- | --- | --- |
| `headless_enabled` | `false` | Enables the headless Chromium tier. |
| `chromium_path` | `''` | Path to the Chromium binary. When empty, the fetcher looks in `~/.cache/ms-playwright/chromium-*`, then system Chromium/Chrome. |
| `profile_dir` | `''` | Base directory for per-host browser profiles. It must not be web-accessible. |
| `render_timeout` | `60` | Wall-clock limit for one render, in seconds. |
| `render_budget_ms` | `15000` | JS virtual-time budget for one render. |
| `proxy_url` | `''` | HTTP/HTTPS/SOCKS proxy URL. |
| `host_min_interval` | `1` | Minimum seconds between requests to the same host. |
| `backoff_threshold` | `3` | Number of consecutive blocked fetches before backoff starts. |
| `backoff_base` / `backoff_max` | `900` / `86400` | Backoff window, in seconds. |
| `tier_memory_ttl` | `604800` | How long the fetcher remembers a host's winning tier. |

The `data_machine_events_headless_renderer` filter can swap in a different `HeadlessRenderer` implementation. Unit tests use it to inject a fake.

## Metrics

- Each Universal Web Scraper run records the winning tier per URL in its job engine data under `fetch_tiers`. Exhausted fetches are recorded as `bot_blocked` or `failed`.
- Totals per tier, plus `blocked`, `failed`, and `backoff`, are stored in the `data_machine_events_fetch_tier_metrics` option.
- Every fetch fires `do_action( 'data_machine_events_fetch_tier_result', $result, $url )`.

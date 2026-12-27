# Tiered Fetch

`DataMachineEvents\Core\Fetch\TieredFetcher` is the shared page fetcher used by the Universal Web Scraper (listing pages, pagination, API discovery) and the detail-page enricher. Other callers, such as the venue qualifier, can use it directly:

```php
$result = ( new \DataMachineEvents\Core\Fetch\TieredFetcher() )->fetch( $url, array( 'timeout' => 30 ) );
// $result: success, data, status_code, tier, via_proxy, attempts[], blocked, challenge, error
```

## Tiers

The fetcher stops at the first tier that returns real content. A bot-challenge interstitial does not count as success, even with HTTP 200.

1. `plain`: HttpClient with the DataMachine user agent.
2. `browser_headers`: HttpClient with browser-style headers.
3. `proxy`: browser headers sent through `proxy_url`. This tier runs only when a proxy is configured.
4. `headless`: a headless Chromium render (`--dump-dom`) that lets page JS, including JS challenges, run. It uses `proxy_url` when one is configured (see [Residential proxy egress](#residential-proxy-egress) for authenticated proxies). It runs only when `headless_enabled` is set.

Hosts on `proxy_hosts` use the proxy on every tier, so the fetcher skips the separate `proxy` tier for them.

The proxy and headless tiers run only after a bot-block signal: a challenge page, HTTP 401/403/429/503, or a dropped connection. An ordinary 404 never starts a browser. Hosts on the web-fetch-guard ticketing blocklist never escalate past browser headers.

Detail enrichment and linked-event discovery skip URLs on that blocklist without spending their follow budget. The AI `web_fetch` tool description lists the same blocked domains so the model can use imported data instead. If a browser-mode GET is still refused by the guard, HttpClient logs one `info` entry (`HTTP Request: Blocked by policy before dispatch`); connection failures still log at `error`.

Challenge detection lives in `ChallengeDetector`. It currently detects Cloudflare managed challenges, SiteGround `sgcaptcha`, DataDome, Incapsula, and generic "Checking your browser" pages.

## Politeness

- **Per-host rate limit:** waits at least `host_min_interval` seconds between requests to the same host.
- **Tier memory:** remembers the tier that last succeeded for a host for `tier_memory_ttl`. Later scheduled runs start at that tier.
- **Persistent browser profile:** each host gets its own Chromium profile directory (`profile_dir`, which defaults to the WP temp dir), so clearance cookies carry over between runs.
- **Proxy-routed hosts:** the rate limit, tier memory, and backoff work the same way for hosts on `proxy_hosts`. Dedicated handlers keep their own pacing and backoff.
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
| `proxy_url` | `''` | HTTP/HTTPS/SOCKS proxy URL, optionally with credentials (`http://user:pass@host:port`, `socks5://user:pass@host:port`). |
| `proxy_hosts` | `[]` | Hosts whose requests always go through `proxy_url`. Subdomains match too. Accepts an array or a comma-separated string. |
| `host_min_interval` | `1` | Minimum seconds between requests to the same host. |
| `backoff_threshold` | `3` | Number of consecutive blocked fetches before backoff starts. |
| `backoff_base` / `backoff_max` | `900` / `86400` | Backoff window, in seconds. |
| `tier_memory_ttl` | `604800` | How long the fetcher remembers a host's winning tier. |

The `data_machine_events_headless_renderer` filter can swap in a different `HeadlessRenderer` implementation. Unit tests use it to inject a fake.

## Residential proxy egress

Some sources block datacenter IPs whatever the request looks like. Examples are the AXS API, See Tickets, and Cloudflare- or SiteGround-protected venue sites. Requests to these sources can go out through a residential or ISP proxy instead.

### Configure a provider

1. Get the provider's gateway endpoint and credentials. Most residential providers (Bright Data, Oxylabs, Smartproxy/Decodo, IPRoyal, and others) give you an HTTP gateway such as `http://USER:PASS@gate.provider.example:7000`. Many also offer SOCKS5. Session or country options usually go in the username, for example `USER-country-us-session-abc123`, as the provider documents.
2. Percent-encode any reserved characters in the username or password (`:` becomes `%3A`, `@` becomes `%40`).
3. Store the proxy and the hosts that should use it in the option. Keep credentials there only, never in code or flow config:

   ```bash
   wp option update data_machine_events_fetch_tiers \
     '{"headless_enabled":true,"proxy_url":"http://USER:PASS@gate.provider.example:7000","proxy_hosts":["api.axs.com","www.seetickets.com"]}' \
     --format=json
   ```

   This replaces the whole option, so include any other keys you have set. To change one key in an existing option, use `wp option patch update data_machine_events_fetch_tiers proxy_hosts '["api.axs.com"]' --format=json`.
4. Check the result with a flow run or with `wp option get data_machine_events_fetch_tier_metrics --format=json`. Look for counts under `via_proxy_hosts`.

Supported schemes: `http`, `https`, `socks5`, and `socks5h`. `socks4` works only on the HTTP path and only without credentials.

### How requests are routed

- **`proxy_hosts` (all HTTP):** `ProxyRouter` hooks the WordPress HTTP API (`http_request_args` + `http_api_curl`). That is the path shared by `HttpClient`, the handler `httpGet()`/`httpPost()` helpers, and `wp_remote_*()`. A request whose host is on the list gets the proxy on its cURL handle. The credentials go in `CURLOPT_PROXYUSERNAME`/`CURLOPT_PROXYPASSWORD`, not in the proxy URL. Handlers (`axs`, `see_tickets`, `songkick`, `resident_advisor`, and any other handler) need no proxy code. Hosts not on the list keep direct egress. This applies to the cURL transport, which WordPress uses whenever the PHP cURL extension is installed.
- **`proxy` tier:** for scraped hosts that are not on `proxy_hosts`, the tiered fetcher still escalates to the proxy only after a bot-block signal.
- **`headless` tier:** Chromium's `--proxy-server` can't take credentials. When the proxy has credentials, or uses `socks5h`, `ChromiumRenderer` starts an in-process `LocalProxyForwarder` on `127.0.0.1` with a random port and points Chromium at it with a credential-free `--proxy-server=http://127.0.0.1:PORT`. The forwarder relays every connection to the upstream proxy. For an HTTP/HTTPS upstream it adds `Proxy-Authorization: Basic …`. For a SOCKS5 upstream it performs the SOCKS5 username/password handshake. The credentials stay in PHP memory, never on a command line, in the environment, or in `ps`. If the configured proxy can't be forwarded, the render fails instead of falling back to direct egress.

## Metrics

- Each Universal Web Scraper run records the winning tier per URL in its job engine data under `fetch_tiers`. Exhausted fetches are recorded as `bot_blocked` or `failed`.
- Each run also records `fetch_via_proxy` (URL → bool) in its job engine data. The tier-fetch log line includes `via_proxy`.
- Totals per tier, plus `blocked`, `failed`, and `backoff`, are stored in the `data_machine_events_fetch_tier_metrics` option under `counts`. The same buckets for fetches that went through the proxy are under `via_proxy`.
- Requests routed by `proxy_hosts`, including the ones dedicated handlers make, are counted per host under `via_proxy_hosts`. Each one also fires `do_action( 'data_machine_events_proxy_routed', $host, $url )` and a debug `datamachine_log` entry with `via_proxy: true`.
- Every fetch fires `do_action( 'data_machine_events_fetch_tier_result', $result, $url )`. The result includes `via_proxy`.

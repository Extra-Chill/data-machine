# Web Search

**Ability**: `datamachine/web-search` (`inc/Abilities/WebSearchAbilities.php`)

**Tool**: `web_search` (`inc/Engine/AI/Tools/Global/WebSearch.php`, pipeline mode)

**Permission**: `PermissionHelper::can( 'web_search' )`, mapped to core `edit_posts` (same as `web_fetch`).

Search the web when you do not have a URL yet, then read a result with `datamachine/web-fetch`. Search runs through a pluggable provider. Core ships Exa as the default provider.

## Configuration

Configure under **Data Machine > Agent > Tools > Web Search**, or via the `datamachine/save-tool-config` ability:

```bash
echo "$EXA_KEY" | wp datamachine tools config web_search --exa_api_key=-
```

| Field | Description |
|-------|-------------|
| `provider` | Provider id to use. Leave empty (or `auto`) to use the first configured provider. |
| `{provider}_{field}` | Provider settings, e.g. `exa_api_key`. |

Values are stored in the `datamachine_search_config` site option under `web_search`. On first read, a legacy data-machine-business `exa_search` key is copied into `providers.exa`.

With no provider configured, the ability returns `web_search_not_configured` (HTTP 503), with setup instructions for each registered provider in the message and in `data.setup`.

## Parameters

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `query` | string | Yes | Search query. |
| `num_results` | integer | No | 1-25, default 5. |
| `include_domains` | string[] | No | Only return results from these domains. |
| `exclude_domains` | string[] | No | Never return results from these domains. |
| `start_published_date` | string | No | Earliest publication date (ISO). |
| `include_text` | boolean | No | Include extracted page text (default true). |
| `provider` | string | No | Force a provider id, e.g. `exa`. |
| `provider_options` | object | No | Provider-specific options, e.g. `{"type":"neural"}` for Exa (`auto`, `neural`, `keyword`, `fast`). |

## Output

```php
array(
    'success'  => true,
    'query'    => 'wordpress agents',
    'provider' => 'exa',
    'results'  => array(
        array(
            'title'          => '...',
            'url'            => 'https://...',
            'published_date' => '2026-01-01',
            'author'         => '...',
            'snippet'        => 'First 300 characters of text…',
            'text'           => '...', // When include_text is true.
        ),
    ),
)
```

## Provider selection

1. An explicit `provider` input. It must be registered and configured.
2. The site's selected `provider`, if that provider is registered.
3. The first configured provider, in registration order.

## Adding a provider

Implement `DataMachine\Abilities\WebSearch\WebSearchProvider` and register it:

```php
add_filter( 'datamachine_web_search_providers', function ( array $providers ) {
    $providers['brave'] = new My_Brave_Provider();
    return $providers;
} );
```

The provider declares its config fields (exposed as `brave_api_key` and so on in the `web_search` tool config), reports whether it is configured, gives a one-line setup instruction, and maps the normalized input to its API. It returns rows with `title`, `url`, `published_date`, `author`, `snippet` and optional `text`.

## Migration from `datamachine/exa-search`

data-machine-business keeps `datamachine/exa-search` and the `exa_search` tool as deprecated aliases for one release. They call `datamachine/web-search` with `provider: exa`.

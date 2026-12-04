# Core Filters & Actions

## Actions

### `wp_agents_api_init`

Fires once per request when the Agents API registry is first consumed. Plugins declare agent roles inside this callback; Data Machine reconciles declarations against the `datamachine_agents` table on `init` priority 15.

Data Machine uses the same API to register the default site administrator agent. Registrations are collected statically; the first definition remains registered when a later callback attempts the same slug.

**Since:** 0.99.0

```php
add_action( 'wp_agents_api_init', function () {
    wp_register_agent( 'wiki-generator', array(
        'label'        => 'Wiki Generator',
        'description'  => 'Fetches sources, distills into wiki articles.',
        'memory_seeds' => array(
            'SOUL.md'   => MY_PLUGIN_DIR . 'agents/wiki-generator/SOUL.md',
            'MEMORY.md' => MY_PLUGIN_DIR . 'agents/wiki-generator/MEMORY.md',
        ),
    ) );
} );
```

See `docs/core-system/agent-registration.md` for the full registration contract.

---

### `datamachine_agent_modes`

Fires once per request when the AgentModeRegistry is first consumed. Extensions register their execution modes inside this callback.

**Since:** 0.68.0

```php
add_action( 'datamachine_agent_modes', function ( $modes ) {
    \DataMachine\Engine\AI\AgentModeRegistry::register( 'editor', 40, array(
        'label'       => 'Editor Agent',
        'description' => 'Content editing in the Gutenberg block editor.',
    ) );
} );
```

| Parameter | Type | Description |
|-----------|------|-------------|
| `$modes` | `array` | Read-only snapshot of currently registered modes. |

---

## Filters

### `datamachine_agent_mode_{slug}`

Filters the guidance text injected for a specific execution mode. Fired by `AgentModeDirective` at priority 22 in the directive chain.

Built-in modes with defaults: `pipeline`, `system`. Unknown modes receive an empty string as the default — extension filters are the sole content source for custom modes.

**Since:** 0.68.0

```php
// Append editor-specific guidance to the editor mode.
add_filter( 'datamachine_agent_mode_editor', function ( string $content, array $payload ): string {
    return $content . "\n\n## Editor Tools\n\nYou have diff visualization tools...";
}, 10, 2 );
```

| Parameter | Type | Description |
|-----------|------|-------------|
| `$content` | `string` | Current guidance text (built-in default or empty). |
| `$payload` | `array` | Full request payload (agent_id, user_id, step_id, etc.). |

**Return:** `string` — The final guidance text to inject as a system message.

---

### `datamachine_memory_file_content`

Filters memory file content at read time before injection into AI context. Fires for every file read by CoreMemoryFilesDirective.

**Since:** 0.66.0

```php
add_filter( 'datamachine_memory_file_content', function ( string $content, string $filename, ?array $meta ): string {
    if ( 'RULES.md' === $filename ) {
        $content .= "\n\n## Dynamic Rule\nAlways greet users by name.";
    }
    return $content;
}, 10, 3 );
```

---

## Classes

### `AgentModeRegistry`

**Namespace:** `DataMachine\Engine\AI`  
**Since:** 0.68.0

Central registry for execution modes. Extensions register modes; the settings UI and AI system consume them.

| Method | Description |
|--------|-------------|
| `register( string $id, int $priority, array $args )` | Register a mode. |
| `is_registered( string $id ): bool` | Check if a mode exists. |
| `get_for_settings(): array` | Get modes formatted for the admin UI. |
| `reset(): void` | Clear all registrations (testing only). |

**Deprecated:** `ContextRegistry` is a class alias for `AgentModeRegistry`.

---

### `AgentModeDirective`

**Class:** `DataMachine\Engine\AI\Directives\AgentModeDirective`
**Since:** 0.68.0  
**Priority:** 22

Injects execution-mode guidance as a runtime directive. Reads `$payload['agent_modes']` and emits one `system_text` output with composed content for every active mode.

Built-in defaults for `pipeline` and `system` are shipped as class constants. Custom modes (e.g. `editor`, `bridge`) provide their content via the `datamachine_agent_mode_{slug}` filter and can be additive with other active modes.

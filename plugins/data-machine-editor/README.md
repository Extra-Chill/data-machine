# Data Machine Editor

Editor integration extension for [Data Machine](https://github.com/Extra-Chill/data-machine). Inline diff visualization, accept/reject review workflow, and Gutenberg editor tools for AI-powered content editing.

## What it does

When an AI agent edits post content through Data Machine, changes are presented as inline diffs inside the Gutenberg block editor. Each change shows word-level additions (`<ins>`) and removals (`<del>`) that the user can accept or reject individually.

### Diff modes

| Mode | Description |
|------|-------------|
| **edit** | Surgical text replacement within an existing block. Shows word-level changes. |
| **write** | Full block replacement. Shows before/after with word-level diff. |
| **insert** | New content added between existing blocks. |

### Review workflow

1. AI makes edits via Data Machine content abilities (`edit-post-blocks`, `replace-post-blocks`, `insert-content`)
2. Each content ability stages a pending action in `PendingActionStore` and returns a preview envelope
3. Changes appear as `datamachine/diff` blocks with inline `<ins>`/`<del>` tags
4. User reviews each change and clicks Accept or Reject
5. On resolution, `/datamachine/v1/editor/actions/resolve` delegates to core's `ResolvePendingActionAbility`, the diff wrapper is removed, and clean content remains
6. When all diffs are resolved, chat continuation fires automatically

## Architecture

```
src/
  types.ts                  # Shared TypeScript types
  globals.d.ts              # WordPress global declarations
  diff/
    index.ts                # Block registration entry point
    edit.tsx                 # Block editor component
    save.tsx                 # Returns null (server-managed content)
    DiffRenderer.ts          # Applies <ins>/<del> tags to block content
    ActionResolver.ts        # Accept/reject through agents/resolve-pending-action
    ContentUpdater.ts        # Surgical cleanup of diff tags on resolution
    FindDiffBlocks.ts        # Query utility for diff blocks in the editor
    HandleAcceptAll.ts       # Bulk accept/reject operations
    style.css                # Diff block styles
  editor/
    ActionTracker.ts         # Singleton state manager, wires to /chat/continue
    InlineDiffManager.tsx    # Applies backend diff wrappers to editor blocks

assets/
  agents-manager-provider.js # datamachine/show-diff tool for the Agents Manager editor chat

inc/
  Blocks/
    Diff/
      block.json             # Block metadata
```

## Backend

### Resolving a change

Accept and reject call the Agents API ability `agents/resolve-pending-action` with the action ID and decision, on the editor's own login. Accepting applies the staged change to the post. The decision is then announced on the document as a `datamachine-editor:resolved` event (`detail`: `actionId`, `decision`, `success`, `error`).

### Editor chat tool

Through `agents_manager_agent_providers`, the plugin gives the Agents Manager editor chat a browser tool, `datamachine/show-diff`. The agent stages a single-block edit with `datamachine/edit-post-blocks` in preview mode, then calls `show-diff` with the returned `action_id`. The tool swaps the edited block for a diff block and returns the user's decision once they accept or reject it.

### Context memory

Registers editor mode guidance via the `datamachine_agent_mode_editor` filter.

## Requirements

- WordPress 6.5+
- PHP 8.2+
- [Data Machine](https://github.com/Extra-Chill/data-machine) plugin (core) — version that ships the unified `PendingActionStore` / `ResolvePendingActionAbility` lane.

## Development

```bash
npm install
npm run build       # Production build
npm run start       # Watch mode
npm run typecheck   # TypeScript type checking
```

Uses `@wordpress/scripts` with TypeScript support.

## License

GPL v2 or later

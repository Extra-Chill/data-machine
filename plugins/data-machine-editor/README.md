# Data Machine Editor

Review [Data Machine](../data-machine) content changes in the block editor. A staged edit shows as an inline diff that the user accepts or rejects in place.

## How it works

1. Stage a change with a Data Machine content ability in preview mode, e.g. `datamachine/edit-post-blocks` with `preview: true`. It returns an `action_id` and leaves the post untouched.
2. In the block editor, run the client-side ability `datamachine/show-diff` with that `action_id`. It swaps the edited block for a `datamachine/diff` block showing removals (`<del>`) and additions (`<ins>`), and holds post saves while the change is pending.
3. The user clicks **Accept** or **Reject**. The diff block resolves the action through the Agents API ability `agents/resolve-pending-action` (accepting applies the change to the post), then leaves the accepted or original content in place.
4. `show-diff` resolves to `{ decision, action_id }`, so whoever called it learns the decision.

`show-diff` is registered with the WordPress client-side Abilities API (`@wordpress/abilities`), so any editor assistant that reads that store can offer it. It handles one block edit per change, and refuses when the block in the editor no longer contains the text being replaced (unsaved edits can shift block positions).

Each resolution is also announced on the document as a `datamachine-editor:resolved` event (`detail`: `actionId`, `decision`, `success`, `error`).

## Layout

```
assets/show-diff-ability.js   # datamachine/show-diff (script module)
inc/Blocks/Diff/block.json    # datamachine/diff block metadata
src/diff/                     # Diff block: edit UI, diff rendering, resolution
data-machine-editor.php       # Registers the block and loads show-diff in the editor
```

## Development

```bash
npm install
npm run build
npm run typecheck
npm run lint:js
```

Requires WordPress 6.9+ (client-side Abilities API), PHP 8.2+, and Data Machine.

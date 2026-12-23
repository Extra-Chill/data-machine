# Changelog

## [0.4.0] - 2026-12-23

### Changed
- use the Agents API approval store and resolver

## [0.3.12] - 2026-12-09

### Changed
- cut the plugin down to the diff block and show-diff

## [0.3.11] - 2026-12-09

### Changed
- Bring data-machine-editor into the monorepo, with a client-side show-diff ability

## [0.3.10] - 2026-09-22

### Fixed
- grant id-token so the shared release workflow can start

## [0.3.9] - 2026-09-21

### Changed
- adopt the shared Homeboy release train

### Fixed
- exclude webpack.config.js from release package coverage

## [0.3.8] - 2026-06-16

### Changed
- Internal improvements

## [0.3.7] - 2026-06-13

### Fixed
- register diff block assets for declared contexts (closes #12)
- use datamachine tokens for diff block colors, drop !important (closes #11)

## [0.3.6] - 2026-05-30

### Fixed
- add .npmrc legacy-peer-deps for React 19 build compatibility

## [0.3.5] - 2026-05-30

### Changed
- align @wordpress/scripts toolchain with React 19 runtime

## [0.3.4] - 2026-05-03

### Changed
- Use @extrachill/chat canonical diff parser, delete local fork

## [0.3.3] - 2026-04-24

### Changed
- migrate Gutenberg editor to unified PendingActionStore lane

## [0.3.2] - 2026-04-21

### Changed
- **AgentMode migration**: migrate to `AgentModeRegistry` and the `datamachine_agent_mode_editor` filter. Replaces the previous `ContextRegistry` registration for the editor mode, aligning with data-machine core #1129. (#4)
- migrate to AgentModeRegistry and datamachine_agent_mode_editor filter

## [0.3.1] - 2026-04-02

### Fixed
- Fix PHPCS: remove blank line before closing brace
- Fix editor sidebar CSS path: style-editor-sidebar.css → editor-sidebar.css

## [0.3.0] - 2026-04-02

### Added
- register editor execution context via ContextRegistry

### Changed
- adapt editor diffs to canonical previews

### Fixed
- restore green editor typecheck

## [0.2.2] - 2026-03-25

### Changed
- reuse shared diff action primitives

## [0.2.1] - 2026-03-25

### Changed
- delegate resolve-diff to core, remove ability registration

## [0.2.0] - 2026-03-24

### Added
- InsertContentAbility — positional content insertion with diff preview
- add Gutenberg editor chat sidebar powered by @extrachill/chat
- register editor.md context file via datamachine_default_context_files

### Changed
- make diff block headless: abstract core/editor into EditorContext
- remove InsertContentAbility — moved to data-machine core
- migrate all JS source to TypeScript + add README
- Initial plugin scaffold with datamachine/diff block ported from Wordsurf

## 0.1.0 — 2026-03-24

### Added
- Initial plugin scaffold following Data Machine extension pattern
- `datamachine/diff` Gutenberg block ported from Wordsurf
  - Inline diff visualization with `<ins>`/`<del>` tags
  - Accept/reject per-block review workflow
  - Three diff modes: edit (surgical text replace), write (full block replace), insert (new content)
- DiffTracker singleton for centralized diff state management
- InlineDiffManager component for applying diffs to editor blocks
- HandleAcceptAll for bulk accept/reject operations
- Backend communication via Data Machine REST API (`/datamachine/v1/editor/diff/resolve`)
- Chat continuation wired to DM `/chat/continue` endpoint
- DiffAbilities PHP class with `datamachine/resolve-diff` ability

# Changelog

All notable changes to Data Machine Quiz will be documented in this file.

## [1.0.2] - 2026-12-27

### Fixed
- resolve lint findings in socials, quiz, and recipes

## [1.0.1] - 2026-12-20

### Changed
- Bring datamachine-recipes and data-machine-quiz into the monorepo

## [1.0.0] - 2026-03-03

### Added
- WordPress Quiz Publish handler for Data Machine pipelines
- Quiz Schema block with Schema.org structured data and an Interactivity API view
- Default the published post type to `quiz`

### Fixed
- Tool parameters for OpenAI compatibility
- Defer the Data Machine class check to `plugins_loaded` so load order does not matter
- Remove the stale `storePostTrackingMeta` call

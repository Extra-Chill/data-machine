# FilesRepository Components

## Overview

The FilesRepository is a modular component system for file operations in the Data Machine pipeline system. Introduced in version 0.2.1, it centralizes file handling functionality and reduces code duplication across handlers.

## Architecture

**Location**: `/inc/Core/FilesRepository/`
**Since**: 0.2.1

The repository covers two responsibility groups:

- **Flow file primitives** — `DirectoryManager`, `FileStorage`, `FileRetrieval`, `FileCleanup`, `RemoteFileDownloader`, `FilesystemHelper`
- **Validation primitives** — `ImageValidator`, `MediaValidator`, `VideoValidator`, `VideoMetadata`
- **Agent memory primitives** — `AgentMemory`, `WP_Agent_Memory_Store`, `WP_Agent_Memory_Stores`, `DiskAgentMemoryStore`, `WP_Agent_Memory_Scope`, `WP_Agent_Memory_Read_Result`, `WP_Agent_Memory_Write_Result`, `WP_Agent_Memory_List_Entry`, `DailyMemory`, `DailyMemoryStorage`

## Components

### DirectoryManager

**File**: `DirectoryManager.php`
**Purpose**: Directory creation and path management

```php
use DataMachine\Core\FilesRepository\DirectoryManager;

$dir_manager = new DirectoryManager();
$pipeline_dir = $dir_manager->get_pipeline_directory($pipeline_id);
$flow_dir = $dir_manager->get_flow_directory($pipeline_id, $flow_id);
$job_dir = $dir_manager->get_job_directory($pipeline_id, $flow_id, $job_id);
```

**Key Methods**:
- `get_pipeline_directory($pipeline_id)`: Get pipeline directory
- `get_flow_directory($pipeline_id, $flow_id)`: Get flow directory
- `get_job_directory($pipeline_id, $flow_id, $job_id)`: Get job directory
- `get_flow_files_directory($pipeline_id, $flow_id)`: Get flow file storage directory
- `ensure_directory_exists($directory)`: Create directory if it does not exist

### FileStorage

**File**: `FileStorage.php`
**Purpose**: File operations and flow-isolated storage

```php
use DataMachine\Core\FilesRepository\FileStorage;

$storage = new FileStorage();
$context = [
    'pipeline_id' => $pipeline_id,
    'flow_id' => $flow_id,
];
$stored_path = $storage->store_file($source_path, $filename, $context);
```

**Key Methods**:
- `store_file($source_path, $filename, $context)`: Copy a local file into flow file storage
- `get_all_files($context)`: List files for a flow
- `delete_file($filename, $context)`: Delete a stored file
- `store_data_packet($data, $job_id, $context)`: Persist step data for a job

### FileCleanup

**File**: `FileCleanup.php`
**Purpose**: Retention policy enforcement and cleanup

```php
use DataMachine\Core\FilesRepository\FileCleanup;

$cleanup = new FileCleanup();
// Automatic cleanup via scheduled action
```

**Key Features**:
- Scheduled cleanup of old files
- Retention policy enforcement
- Job data cleanup on failure
- Configurable retention periods

### ImageValidator

**File**: `ImageValidator.php`
**Purpose**: Image validation and metadata extraction

```php
use DataMachine\Core\FilesRepository\ImageValidator;

$validator = new ImageValidator();
$validation = $validator->validate_image_file($file_path);

if ($validation['valid']) {
    $metadata = $validation['metadata'];
    // width, height, mime_type, file_size, etc.
}
```

**Key Methods**:
- `validate_image_file($file_path)`: Validate image and extract metadata
- `is_valid_image_type($mime_type)`: Check if MIME type is supported
- `get_image_dimensions($file_path)`: Get image width/height

### RemoteFileDownloader

**File**: `RemoteFileDownloader.php`
**Purpose**: Remote file downloading with validation

```php
use DataMachine\Core\FilesRepository\RemoteFileDownloader;

$downloader = new RemoteFileDownloader();
$context = [
    'pipeline_id' => $pipeline_id,
    'flow_id' => $flow_id,
];
$result = $downloader->download_remote_file($url, $filename, $context);

if ($result) {
    $local_path = $result['path'];
    $stored_filename = $result['filename'];
    $file_url = $result['url'];
}
```

**Key Methods**:
- `download_remote_file($url, $filename, $context, $options)`: Download remote file and store in flow files directory

### FileRetrieval

**File**: `FileRetrieval.php`
**Purpose**: Data retrieval operations from flow-isolated file storage

Separated from FileStorage per Single Responsibility Principle - FileStorage handles write operations while FileRetrieval handles read operations.

```php
use DataMachine\Core\FilesRepository\FileRetrieval;

$file_retrieval = new FileRetrieval();
$file_data = $file_retrieval->retrieve_data_by_job_id($job_id, [
    'pipeline_id' => $pipeline_id,
    'pipeline_name' => $pipeline_name,
    'flow_id' => $flow_id,
    'flow_name' => $flow_name
]);
```

**Key Methods**:
- `retrieve_data_by_job_id($job_id, $context)`: Retrieves all file data for a specific job

**Context Requirements**:
- `pipeline_id` - Pipeline identifier
- `pipeline_name` - Pipeline name for directory path
- `flow_id` - Flow identifier
- `flow_name` - Flow name for directory path

## Integration Pattern

Components work together for complete file handling:

> Note: The flow-file abilities resolve `flow_step_id` to its flow and pipeline through `Flows::get_flow_step_config()`.

```php
use DataMachine\Core\FilesRepository\RemoteFileDownloader;
use DataMachine\Core\FilesRepository\ImageValidator;
use DataMachine\Core\FilesRepository\DirectoryManager;

// Download and validate image
$downloader = new RemoteFileDownloader();
$context = [
    'pipeline_id' => $pipeline_id,
    'flow_id' => $flow_id,
];
$result = $downloader->download_remote_file($image_url, $filename, $context);

if ($result) {
    $validator = new ImageValidator();
    $validation = $validator->validate_image_file($result['path']);

    if ($validation['valid']) {
        // Image is valid and stored
        $image_path = $result['path'];
    }
}
```

## Directory Structure

Public pipeline job storage is organized under the `datamachine-files` uploads directory, grouped by pipeline then flow. Private layers (memory, packets, attachments, artifacts) live in the [private files root](#private-files-root).

```
wp-content/uploads/datamachine-files/
└── pipeline-5/
    ├── context/
    │   └── example.pdf
    └── flow-42/
        ├── flow-42-files/
        │   ├── image1.jpg
        │   └── document.pdf
        └── jobs/
            └── job-123/
                └── data.json
```

## Private Files Root

Everything that is not meant to be fetched over HTTP lives under a separate
private root. `DirectoryManager::get_private_base_directory()` is the only
resolver for it. Each of these layers resolves through it:

| Layer | Path under the private root |
|-------|-----------------------------|
| Shared site memory | `shared/` |
| Agent memory and identity | `agents/{agent_slug}/` |
| Per-user memory (network-global) | `users/{user_id}/` |
| Network memory (network-global) | `network/` |
| Content-addressed data packets | `data-packets/v1/{xx}/{hash}.json` |
| Fetched email attachments | `email-attachments/` |
| Job artifacts (tool traces, debug captures) | `datamachine-artifacts/jobs/{job_id}/` |

Only pipeline job storage (`pipeline-*`, `pipeline-direct`, `standalone`) stays
under the public `datamachine-files/` root. `FileStorage::get_public_url()`
URLs therefore don't change.

### Where the private root lives

Private files must not be reachable over HTTP on any host, with no host
configuration. `.htaccess` is not enough: nginx, Caddy, LiteSpeed and PHP's
built-in server ignore it. `PrivateFilesBackend` therefore never puts the
private root under a web-served directory. It resolves the root in this order:

1. **`DATAMACHINE_PRIVATE_FILES_DIR`** (type `configured`). An absolute path
   set in `wp-config.php`:

   ```php
   define( 'DATAMACHINE_PRIVATE_FILES_DIR', '/srv/private/datamachine' );
   ```

2. **A writable directory outside every web root** (type `directory`).
   Candidates are siblings of the WordPress install:
   `dirname( ABSPATH )/datamachine-private-<hash>`, then one level higher.
   A candidate is only accepted when it is not under
   `$_SERVER['DOCUMENT_ROOT']`, `ABSPATH`, `WP_CONTENT_DIR`, the uploads
   directory, or (for WordPress in its own subdirectory) the install's parent.
   It must also be writable or creatable, and allowed by `open_basedir`. The
   choice is stored in the `datamachine_private_files_backend` network option.
3. **The database** (type `database`). When no directory qualifies, private
   files live in the network table `{base_prefix}datamachine_private_files`.
   The private root becomes `dmprivate://<blog_id>`, a stream wrapper
   (`PrivateFilesStreamWrapper`), so file APIs keep working: `file_get_contents`,
   `file_put_contents`, `WP_Filesystem` direct, `mkdir`, `rename`, `unlink`,
   `scandir`, `RecursiveDirectoryIterator`, `flock` (MySQL named locks).
   `glob()` ignores stream wrappers, so callers that touch private paths use
   `FilesystemHelper::glob_in()`.

Public uploads are never used as a fallback.

#### Database or directory?

The database backend is a valid home for small, low-churn private files:
agent memory, user and network memory, shared context, the occasional email
attachment. It is also the only safe choice on hosts with no writable
directory outside the web root.

Data packets (`data-packets/`) and job artifacts (`datamachine-artifacts/`)
grow with every job. On sites with high job volume, set
`DATAMACHINE_PRIVATE_FILES_DIR` to a directory outside the web root so those
layers live on disk instead of in table rows. The private-files health result
carries `database_warning` (admin notice and Site Health) when the database
backend holds more than 256 MB of packet and artifact bytes; the
`datamachine_private_files_database_volume_threshold` filter changes the
threshold.

Switching from the database to a directory is safe at any time: the
`files.private-backend-drain` migration (see [Migration](#migration)) moves the
rows that already reached the table into the new directory.

On multisite, `users/` and `network/` are network-global and always resolve
under the main site's private root. For directory backends, the main site uses
the directory itself and every other site uses `<dir>/sites/<blog_id>/`. The
database backend keys rows by `blog_id`.

As defense in depth, directory roots still get an `index.php` and a deny-all
`.htaccess`.

Filters:

- `datamachine_private_files_dir_candidates` — candidate directories (still
  checked against the web roots).
- `datamachine_private_files_web_roots` — directories treated as web-served.
- `datamachine_private_files_backend` — final say over `{type, path}`.

### Canary self-check

`PrivateFilesHealth` checks what is actually served instead of assuming. It
writes a canary file into the private root, maps the root to every URL that
could serve it (site, `wp-content`, uploads, `DOCUMENT_ROOT`), and requests the
canary over loopback HTTP. It reports one of:

| Status | Meaning |
|---|---|
| `database` | Private files are in the database; nothing to serve. |
| `unmapped` | The root is outside every known web root; no URL maps to it. |
| `protected` | The canary was requested and not served. |
| `exposed` | The canary was served. |
| `unverified` | The root maps to a URL but loopback requests failed. |

When the root is `exposed`, the check records it in the
`datamachine_private_files_exposed` network option, falls back to the next
safe directory or the database, and runs the migration to move the files out.
It then re-checks and reports the state now in force. If the state is still
`exposed` or `unverified`, an admin notice and Site Health warn.

The check runs once after activation and after each upgrade or backend change
(single cron event `datamachine_private_files_self_check`), from Site Health
("Data Machine private files are not web-served"), and on demand:

```bash
wp datamachine system private-files                 # check and fall back if exposed
wp datamachine system private-files --no-fallback   # report only
```

### Migration

`PrivateFilesMigration` moves private files from every old location into the
active private root:

- the pre-0.229 public layout: `agents/`, `users/`, `shared/`, `network/`,
  `data-packets/` and `email-attachments/` directly under
  `wp-content/uploads/datamachine-files/`, plus
  `wp-content/uploads/datamachine-artifacts/`;
- the 0.229.x keyed root `wp-content/uploads/datamachine-files/private-<key>/`
  (key from the `datamachine_private_files_key` option). Apache honoured its
  `.htaccess`, but other servers serve it;
- any directory root the canary self-check found `exposed`.

It runs on the migrations API as `files.private-root`, never in a web request:

- `MigrationRunner` drives it from `wp datamachine migrate run` or from the
  Action Scheduler action `datamachine_migrations_run_next`. Each invocation
  moves at most one bounded batch (250 entries, 20 seconds) under the
  `datamachine_migration_lease` lease, then the action reschedules itself
  while work remains. Web requests only read the completion record
  (`datamachine_migrations_completed`) and enqueue the action when it is
  missing or stale. Sites without WP-CLI converge through Action Scheduler.
- `apply()` walks the remaining source paths lazily in sorted order and keeps
  a durable cursor in `datamachine_private_files_migration_state`, so a batch
  resumes where the previous one stopped. A pass that leaves failed entries
  behind is retried on the next pass.
- `isComplete()` holds once every legacy source root is gone. The completion
  record holds `<version>:<backend fingerprint>`, so the migration is checked
  again whenever the backend changes.
- Network-global `users/` and `network/` move from the main site's uploads
  when the migration runs on the main site. Every site schedules its own
  migration.
- Moves are idempotent. Directories are renamed when the destination is free.
  Otherwise (across filesystems, or into the database) files are copied to a
  temporary name, verified, renamed into place, and the source is deleted.
  When the destination already holds identical content (size plus hash) the
  source is just deleted. Genuinely different content is kept beside it with
  a `.pre-private-migration` suffix (or a content-hash suffix when that name
  is taken), found in constant time. Emptied old roots are removed together
  with their `index.php`/`.htaccess`.
- `inspect()` (`wp datamachine migrate status`) reports the remaining file
  count and bytes. The last measurement is stored in
  `datamachine_private_files_migration_sizing`; when a large tree still has to
  move into the database backend, the migration logs a warning and the
  private-files health result carries `migration_warning` (admin notice and
  Site Health). Define `DATAMACHINE_PRIVATE_FILES_DIR` first to keep it on disk.
- Packet refs resolve by content hash through the private root, so refs that
  still hold an old absolute `file_path` keep hydrating.

There are no fallback readers for the old paths.

A second migration, `files.private-conflict-dedupe`, repairs what the
unlocked 0.229.2 migration wrote: it walks the site's `*.pre-private-migration*`
rows in the private files table and deletes those that are byte-identical to
their canonical row, zero-byte, or a truncated prefix of it. Different content
is kept.

A third migration, `files.private-backend-drain`, moves database-backed
private files to disk once a directory backend is in force (configured with
`DATAMACHINE_PRIVATE_FILES_DIR` or detected). It walks the current site's file
rows in `{base_prefix}datamachine_private_files` by id (on the main site that
includes the network-global `users/` and `network/` rows) and, per row, writes
the file to a temporary name in the active root, verifies size and hash,
renames it into place and only then deletes the row. Identical content already
at the destination just deletes the row; genuinely different content is kept
once beside it with the `.pre-private-migration` suffix. Directory rows are
deleted once no file rows remain. It holds while the database backend is
active (those rows are live data), and its completion record includes the
backend fingerprint, so switching backends re-checks it. `inspect()` reports
the remaining rows and bytes; the cursor lives in
`datamachine_private_files_drain_state`.

Both moves leave every file they write group-writable
(`FilesystemHelper::make_group_writable()`), so the CLI agent user in the web
user's group can update it. Releases up to 0.230.3 left moved files `0644`;
`files.private-group-writable` repairs those once. It walks the current site's
directory private root in sorted order, in bounded batches with a cursor in
`datamachine_private_files_group_writable_state`, and adds group read/write to
files this process owns (the background driver runs as the owning web user).
It does nothing on the database backend, and on a multisite main site it
leaves `sites/` to each site's own run.

`DiskAgentMemoryStore::write()` writes in place. When the target exists but
this process cannot write it and its directory is writable, it writes a
verified temporary file beside the target and renames it over the target
instead (real filesystem paths only; the `dmprivate://` wrapper has no file
modes).

Migrations run in registration order: `files.private-conflict-dedupe`, then
`files.private-backend-drain`, then `files.private-root`, then
`files.private-group-writable`. Redundant conflict copies are therefore
deleted before the drain could copy them out to disk.

To re-check the migration, for example after restoring an old backup into
uploads:

```bash
wp datamachine migrate status
wp datamachine migrate run --id=files.private-root
wp datamachine migrate run --id=files.private-backend-drain
```

## Scheduled Cleanup

Automatic cleanup is handled via WordPress Action Scheduler:

```php
// Scheduled daily cleanup
if (!as_next_scheduled_action('datamachine_cleanup_old_files')) {
    as_schedule_recurring_action(
        time(),
        DAY_IN_SECONDS,
        'datamachine_cleanup_old_files'
    );
}
```

## Benefits

- **Modularity**: Specialized components for different file operations
- **Isolation**: Flow-specific directories prevent conflicts
- **Validation**: Built-in image and file validation
- **Cleanup**: Automatic retention policy enforcement
- **Consistency**: Standardized file handling across all handlers

## Used By

The FilesRepository modular components are used by:
- Files Handler - Primary consumer of all components
- PublishHandler Base Class - Uses ImageValidator for validation
- Engine Actions - Use FileCleanup for retention policy enforcement

The modular architecture allows individual components to be used independently throughout the system.

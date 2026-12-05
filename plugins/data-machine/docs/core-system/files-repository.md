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

### Default location

By default the private root is a directory with a random, unguessable name
inside the files root:

```
wp-content/uploads/datamachine-files/private-<key>/
```

`<key>` is 40 hex characters from `random_bytes()`. It is generated once and
stored in the `datamachine_private_files_key` option. On multisite this is a
network option shared by every site, and each site keeps its own uploads base:

- Main site: `wp-content/uploads/datamachine-files/private-<key>/`
- Site 2: `wp-content/uploads/sites/2/datamachine-files/private-<key>/`

`users/` and `network/` are network-global. They always resolve under the main
site's private root.

Data Machine writes an `index.php` and a deny-all `.htaccess` (Apache 2.2 and
2.4 syntax) into the private root. The public `datamachine-files/` root also
gets an `index.php`, so the `private-<key>` name can't be found through a
directory listing.

### Moving the root outside the web root (recommended)

For the strongest isolation, define an absolute path outside the document root
in `wp-config.php`:

```php
define( 'DATAMACHINE_PRIVATE_FILES_DIR', '/srv/private/datamachine' );
```

When the constant is set it replaces the default location completely. On
multisite, the main site uses the directory itself and every other site uses
`<dir>/sites/<blog_id>/`. The directory must be writable by the PHP user.

### nginx

nginx ignores `.htaccess`. Add a deny rule to the server block:

```nginx
location ~* /datamachine-files/private-[^/]+/ {
    deny all;
    return 404;
}
```

### Migration from the public layout

Before this change, private layers were written directly under
`wp-content/uploads/datamachine-files/` (`agents/`, `users/`, `shared/`,
`network/`, `data-packets/`, `email-attachments/`) and
`wp-content/uploads/datamachine-artifacts/`. `PrivateFilesMigration` moves
them into the private root. It is a one-time, idempotent move:

- It runs on `plugins_loaded` (via `datamachine_maybe_migrate_private_files()`)
  and during activation.
- Per-site layers are tracked in the `datamachine_private_files_migrated`
  option for each site.
- The network-global `users/` and `network/` layers are tracked in the
  `datamachine_private_files_network_migrated` network option.
- On multisite, the first request that completes the network pass also
  sweeps every other site, except on large networks. Any site that is missed
  migrates on its own next request.
- Directories are renamed when possible and merged file by file otherwise.
  If a destination file already exists, the old copy is kept beside it with a
  `.pre-private-migration` suffix inside the private root, so nothing is left
  behind at the old public paths.
- Packet refs resolve by content hash through the private root, so refs that
  still hold an old absolute `file_path` keep hydrating.

There are no fallback readers for the old paths.

To re-run the migration, for example after restoring an old backup into
uploads, delete the option(s) and load any page or run `wp eval`.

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

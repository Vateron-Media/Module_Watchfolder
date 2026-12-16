# Watchfolder module

Automatic folder watcher for media files.

## Overview

The `watchfolder` module scans configured folders (local paths or remote locations via `rclone`) for new movie and TV episode files, attempts to identify them using release parsers and TMDb, and imports matching items into the system as `streams` (movies) or `streams_series`/`streams_episodes` (TV). It can also update existing streams (upgrade source), add items to bouquets, enqueue auto-encoding, and download artwork.

## Key features

- Periodic scanning via CLI cron command `cron:watch`.
- Per-file processing (TMDb match and insert) performed by core's `vod_import_item` command; core records each outcome in VOD Import Logs (`vod_import_logs`).
- TMDb matching and metadata import (posters, backdrop, cast, genres, runtime, trailers).
- Support for local directories and `rclone` remote folders.
- Automatic addition to bouquets and categories based on genres (core's genre mapping, Settings → VOD Import).
- Options: auto-upgrade, auto-encode (queue), extract metadata via ffprobe, subtitle handling.

## Entry points

- CLI: `php console.php cron:watch` — run scheduled scan. Optional folder ID: `php console.php cron:watch <folder_id>` to force a single folder.
- CLI (core): `php console.php vod_import_item "<base64(json)>"` — process a single payload (used by cron to dispatch jobs).
- HTTP API actions: `enable_watch`, `disable_watch`, `kill_watch`, `folder` (delete/force) exposed by the module router.

## Configuration and settings

- Requires a valid TMDb API key in settings (`tmdb_api_key`).
- Watch Settings (this module): `scan_seconds`, `max_items`.
- Core settings the import uses: `thread_count` (parallel imports), `percentage_match`, `max_genres`, `alternative_titles`, `fallback_parser` and the genre mapping (Settings → VOD Import); `parse_type`, `tmdb_language`, `download_images` (Settings).
- Per folder: `auto_encode`, `auto_upgrade`, categories, bouquets and the other folder options.

## Folders on a load balancer

A load balancer in XC_VM's cluster API (mode 1 or 2) cannot scan its own folders: its settings come from MAIN's replica, which never carries the TMDb key, and in mode 2 it cannot reach MAIN's database. MAIN scans them instead:

- `cron:watch` on MAIN takes its own folders and those of every enrolled node in mode 1 or 2. It lists each node folder through the node's system API (`scandir_recursive`), so the folder must lie under that node's Scan Roots (Settings → Cluster → Scan Roots).
- New files are imported on MAIN for the node, as Movies → Import does: the movie or episode points at `s:<server>:<path>` and runs on that node (auto-encode queues there).
- A file is taken once it has not been written to for 30 seconds: by its modification time from a node that lists times (XC_VM with the `stat` listing option), otherwise once two scans have seen it 30 seconds apart.
- On such a node, `cron:watch` says MAIN scans its folders and stops. A folder's *Run now* on the panel starts the scan on MAIN.
- Not available for node folders: *Extract metadata* and *Probe input* (ffprobe would run on MAIN, where the file is not), and *Auto upgrade*. Legacy load balancers (mode 0) still scan their own folders.

## Temporary files and caches

- Uses `WATCH_TMP_PATH` for caches and coordination files: `movie_<tmdb>.cache`, `series_<tmdb>.cache`, `*.bouquet`, `*.wpid`, `lock_<id>`, and `seen_<folder>.json` (when a node folder was first seen, for nodes that list no times).

## Logs

- Processing results and errors are recorded by core in `vod_import_logs` and shown on **VOD Import Logs**. The old `watch_output` URL redirects there. Access requires `import_movies` or `import_episodes`.
- Updating to 1.2.0 copies old `watch_logs` rows into the core log, decoding stored filenames and keeping existing core results. The old table remains as an archive until module uninstall; fresh installs do not create it.
- Archived rows have no original import payload, so retry remains unavailable for them. New failed imports use core's title correction and retry action.

## Notes

- The module integrates with other services: `StreamProcess`, `ImageUtils`, and `TMDB` client libraries.
- Be cautious when enabling `auto_upgrade` and `auto_encode`; they may modify existing streams or enqueue heavy encoding jobs.

For details, inspect the module source files in this folder: `WatchCron.php`, `WatchCronJob.php`, `WatchService.php`, and `WatchController.php`; per-file import lives in core (`Domain/Vod/Import/VodItemImporter.php`).

## Shared VOD services (1.4.0)

Pause folder scans and any Plex sync jobs. Update XC_VM to 2.8.0 or later and run its database migrations, including `112_vod_import_enrichment.sql`. Update Watchfolder, then Plex (1.1.5 or later) if installed, before resuming the jobs. Watchfolder checks for the core VOD services and settings columns. Before rolling back core, back up the shared settings and revert the modules first.

Configure API credentials and title rules under **Settings → VOD Import**. The global IMDb switch is off by default and overrides folder search modes. On upgrade, legacy `watch_settings` credentials and rules fill empty core fields. Configured values are preserved. The old table remains until uninstall.

A category language overrides the folder language, which overrides the panel default. **Auto-Add Subtitles** attaches existing files. Folder downloads require **Download Subtitles** and a regular local video. Enabling downloads also enables attachment. Leave providers and languages empty to use the panel defaults. MAIN can attach subtitles listed by another node.

## Relink renamed files

Run `php console.php watch:relink <folder_id>` on MAIN to preview changes. Add `--apply` to update a single-source movie or episode with exactly one unused match. The command skips ambiguous matches and rclone folders. It follows a renamed subtitle only when the old path is missing and a file with the same suffix exists beside the new video on the same server. It preserves custom selections, labels and character sets.

Applying a match resets server state, queues encoding if configured and records an Upgraded result in VOD Import Logs. Run `php console.php cron:cache` afterwards. If **Delete Missing** is enabled, preview and apply renames before the next scan.

For diagnostics, `WATCH_DEBUG=1 php console.php cron:watch <folder_id>` runs imports sequentially and shows their output and exit codes. Run `php ../XC_VM/tests/phpunit.phar -c tests/phpunit.xml` with the sibling panel's test MariaDB to test the module.

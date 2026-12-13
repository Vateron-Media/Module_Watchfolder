<?php

namespace XcVm\Module\Watchfolder;

use XcVm\Domain\Vod\Subtitles\SubtitleDownloader;
use XcVm\Domain\Vod\Import\VodImportOptions;
use XcVm\Core\Cluster\NodeFlows;
use XcVm\Core\Cluster\NodeRole;
use XcVm\Core\Config\SettingsManager;
use XcVm\Core\Http\ApiClient;
use XcVm\Core\Process\Multithread;
use XcVm\Domain\Cluster\NodeRegistry;
use XcVm\Domain\Vod\Import\VodItemImporter;
use XcVm\Domain\Stream\StreamRepository;

/**
 * WatchCron — cron task for watch folders.
 *
 * This class implements the scheduled job that scans configured watch
 * directories (local or rclone), detects new media files, prepares
 * work items and dispatches core `vod_import_item` console jobs to import or
 * update streams and bouquets.
 *
 * @package XC_VM_Module_Watch
 * @author  Divarion_D <https://github.com/Divarion-D>
 * @copyright 2025-2026 Vateron Media
 * @link    https://github.com/Vateron-Media/XC_VM
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */

/**
 * Class WatchCron
 *
 * Provides utility methods and the entrypoint for the watch cron job.
 */
class WatchCron {
    use \XcVm\Infrastructure\Database\DatabaseAware;

    /** Extensions scanned by default when a folder has none configured. */
    public const DEFAULT_WATCH_EXTENSIONS = array('mp4', 'mkv', 'avi', 'mpg', 'flv', '3gp', 'm4v', 'wmv', 'mov', 'ts');

    /** A file counts as "done writing" and ready to process N seconds after its last change. */
    private const FILE_STABLE_SECONDS = 30;


    /**
        * Get bouquet by its ID.
        *
        * @param int $rID Bouquet identifier.
        * @return array|null Bouquet row array or null when not found.
     */
    public static function getBouquet($rID) {
        $db = self::db();
        $db->query('SELECT * FROM `bouquets` WHERE `id` = ?;', $rID);
        if ($db->num_rows() == 1) {
            return $db->get_row();
        }
    }

    /**
        * Process bouquet files found in the temporary directory.
        *
        * Reads `.bouquet` JSON files from the configured temporary path and
        * merges their contents into the corresponding bouquets in the
        * database.
     */
    public static function checkBouquets() {
        $db = self::db();
        $rBouquetUpdates = array();
        $rBouquetFiles = (glob(WATCH_TMP_PATH . '*.bouquet') ?: array());
        foreach ($rBouquetFiles as $rBouquetFile) {
            $rBouquet = json_decode((string) file_get_contents($rBouquetFile), true);
            if (!is_array($rBouquet) || !isset($rBouquet['bouquet_id'], $rBouquet['type'], $rBouquet['id'])) continue;
            if (!isset($rBouquetUpdates[$rBouquet['bouquet_id']])) {
                $rBouquetUpdates[$rBouquet['bouquet_id']] = array('movie' => array(), 'series' => array());
            }
            $rBouquetUpdates[$rBouquet['bouquet_id']][$rBouquet['type']][] = $rBouquet['id'];
            unlink($rBouquetFile);
        }
        foreach ($rBouquetUpdates as $rBouquetID => $rBouquetData) {
            $rBouquet = self::getBouquet($rBouquetID);
            if ($rBouquet) {
                foreach (array('movie', 'series') as $rType) {
                    $rColumn = ($rType == 'movie') ? 'bouquet_movies' : 'bouquet_series';
                    $rChannels = json_decode($rBouquet[$rColumn], true);
                    foreach ($rBouquetData[$rType] as $rID) {
                        if (intval($rID) > 0 && !in_array($rID, $rChannels)) {
                            $rChannels[] = $rID;
                        }
                    }
                    $db->query('UPDATE `bouquets` SET `' . $rColumn . '` = ? WHERE `id` = ?;', '[' . implode(',', array_map('intval', $rChannels)) . ']', $rBouquetID);
                }
            }
        }
    }

    /**
     * Cleanup missing streams for a folder.
     *
     * Removes streams from the database when their source files no longer
     * exist in the scanned file list and the folder is configured with
     * `delete_missing` enabled.
     *
     * @param array $rFolderRow Watch folder row from DB.
     * @param array $rExistingFiles Array of found file paths for the folder.
     * @param int|null $rServerID The folder's server (null: this one).
     * @return void
     */
    public static function cleanupMissing($rFolderRow, $rExistingFiles, $rServerID = null) {
        $rServerID = intval($rServerID ?? SERVER_ID);
        $db = self::db();
        $rTypeMap = array('movie' => 2, 'series' => 5);
        $rType = $rTypeMap[$rFolderRow['type']] ?? 0;
        if (!$rType) return;
        $rExistingLookup = array_flip($rExistingFiles);
        $rDir = rtrim($rFolderRow['directory'], '/') . '/';
        $db->query('SELECT s.id, s.stream_source FROM streams s LEFT JOIN streams_servers ss ON ss.stream_id = s.id WHERE s.type = ? AND ss.server_id = ?', $rType, $rServerID);
        $rDeleted = 0;
        foreach ($db->get_rows() as $rStream) {
            $rSource = json_decode($rStream['stream_source'], true);
            if (!$rSource || empty($rSource[0])) continue;
            $rPrefix = 's:' . $rServerID . ':';
            if (substr($rSource[0], 0, strlen($rPrefix)) !== $rPrefix) continue;
            $rFilePath = substr($rSource[0], strlen($rPrefix));
            if ($rFilePath && substr($rFilePath, 0, strlen($rDir)) === $rDir && !isset($rExistingLookup[$rFilePath])) {
                StreamRepository::deleteStream($rStream['id'], $rServerID, true, true);
                $rDeleted++;
            }
        }
        if ($rDeleted > 0) {
            echo 'Deleted' . $rDeleted . ' missing from ' . $rFolderRow['directory'] . "\n";
        }
    }

    /**
     * Scan interval (seconds), parallel imports and files per folder per scan
     * (0 = no limit). The interval falls back to the original XUI's 3600; the
     * parallel imports are core's setting (Settings → VOD Import).
     *
     * @param array $rSettings
     * @return int[] [scan seconds, threads, max items]
     */
    public static function scanSettings(array $rSettings) {
        return array(intval($rSettings['scan_seconds'] ?? 0) ?: 3600, VodItemImporter::importThreads(), intval($rSettings['max_items'] ?? 0));
    }

    /**
     * The servers whose watch folders this one scans: its own and, on MAIN,
     * every load balancer enrolled in the cluster API (mode 1 or 2). Such a
     * node reads its settings from MAIN's replica, which never carries the
     * TMDb key, and in mode 2 cannot reach MAIN's database at all, so MAIN
     * lists its folders through the node's system API and imports for it
     * (scannedByMain() is the node's side of it).
     *
     * @return int[]
     */
    public static function scannedServers() {
        $rServers = array(intval(SERVER_ID));
        if (NodeRole::isMain() && class_exists(NodeRegistry::class)) {
            foreach (NodeRegistry::enrolled() as $rServerID => $rNode) {
                if (intval($rNode['mode'] ?? 0) >= 1) {
                    $rServers[] = intval($rServerID);
                }
            }
        }
        return array_values(array_unique($rServers));
    }

    /** Does MAIN scan this server's watch folders (a node in mode 1 or 2)? */
    public static function scannedByMain() {
        return !NodeRole::isMain() && intval(NodeFlows::current()['mode'] ?? 0) >= 1;
    }

    /**
     * Run the watch cron.
     *
     * Scans the watch folders of every server this one scans (scannedServers()),
     * prepares import jobs for newly discovered media files and dispatches
     * processing commands. When `$rForce` is provided, only the folder with
     * that ID is processed.
     *
     * @param int|false $rForce Folder ID to force-run, or false to run normal schedule.
     * @return void
     */
    public static function run($rForce) {
        $db = self::db();
        $rSettings = SettingsManager::getAll();
        list($rScanOffset, $rThreadCount, $rMaxFilesPerRun) = self::scanSettings($rSettings);
        if (count((glob(WATCH_TMP_PATH . '*.bouquet') ?: array())) > 0) {
            self::checkBouquets();
        }
        $rServers = self::scannedServers();
        $rIn = implode(',', array_fill(0, count($rServers), '?'));
        if (!$rForce) {
            $db->query("SELECT * FROM `watch_folders` WHERE `type` <> 'plex' AND `server_id` IN (" . $rIn . ") AND `active` = 1 AND (UNIX_TIMESTAMP() - `last_run` > ? OR `last_run` IS NULL) ORDER BY `id` ASC;", ...array_merge($rServers, array($rScanOffset)));
        } else {
            $db->query("SELECT * FROM `watch_folders` WHERE `type` <> 'plex' AND `server_id` IN (" . $rIn . ") AND `id` = ?;", ...array_merge($rServers, array($rForce)));
        }
        $rByServer = array();
        foreach ($db->get_rows() as $rRow) {
            $rByServer[intval($rRow['server_id'])][] = $rRow;
        }
        if (count($rByServer) > 0) {
            shell_exec('rm -f ' . WATCH_TMP_PATH . '*.wpid');
        }
        foreach ($rByServer as $rServerID => $rRows) {
            $rStreamDatabaseSet = self::buildCaches($rServerID);
            foreach ($rRows as $rRow) {
                self::scanFolder($rRow, $rServerID, $rStreamDatabaseSet, $rSettings, $rThreadCount, $rMaxFilesPerRun);
            }
        }
    }

    /**
     * One server's import caches: the TMDb ids of its movies and episodes
     * (WATCH_TMP_PATH, read by the importer for duplicates and upgrades) and
     * the sources it already has, as a set.
     *
     * @return array<string, int> json_encode(stream_source) => index
     */
    private static function buildCaches($rServerID) {
        $db = self::db();
        $rSeriesTMDB = $rStreamDatabase = array();
        $rTMDBDatabase = array('movie' => array(), 'series' => array());
        echo 'Generating cache...' . "\n";
        $db->query('SELECT `id`, `tmdb_id` FROM `streams_series` WHERE `tmdb_id` IS NOT NULL AND `tmdb_id` > 0;');
        foreach ($db->get_rows() as $rRow) {
            $rSeriesTMDB[$rRow['id']] = $rRow['tmdb_id'];
        }
        $db->query('SELECT `streams`.`id`, `streams_episodes`.`series_id`, `streams_episodes`.`season_num`, `streams_episodes`.`episode_num`, `streams`.`stream_source` FROM `streams_episodes` LEFT JOIN `streams` ON `streams`.`id` = `streams_episodes`.`stream_id` LEFT JOIN `streams_servers` ON `streams_servers`.`stream_id` = `streams`.`id` WHERE `streams_servers`.`server_id` = ?;', $rServerID);
        foreach ($db->get_rows() as $rRow) {
            $rStreamDatabase[] = $rRow['stream_source'];
            $rTMDBID = $rSeriesTMDB[$rRow['series_id']] ?? null;
            if ($rTMDBID) {
                list($rSource) = json_decode($rRow['stream_source'], true);
                $rTMDBDatabase['series'][$rTMDBID][$rRow['season_num'] . '_' . $rRow['episode_num']] = array('id' => $rRow['id'], 'source' => $rSource);
            }
        }
        $db->query('SELECT `streams`.`id`, `streams`.`stream_source`, `streams`.`movie_properties` FROM `streams` LEFT JOIN `streams_servers` ON `streams_servers`.`stream_id` = `streams`.`id` WHERE `streams`.`type` = 2 AND `streams_servers`.`server_id` = ?;', $rServerID);
        foreach ($db->get_rows() as $rRow) {
            $rStreamDatabase[] = $rRow['stream_source'];
            $rTMDBID = (json_decode($rRow['movie_properties'], true)['tmdb_id'] ?? null) ?: null;
            if ($rTMDBID) {
                list($rSource) = json_decode($rRow['stream_source'], true);
                $rTMDBDatabase['movie'][$rTMDBID] = array('id' => $rRow['id'], 'source' => $rSource);
            }
        }
        exec('find ' . WATCH_TMP_PATH . ' -maxdepth 1 -name "*.cache" -print0 | xargs -0 -r rm');
        foreach ($rTMDBDatabase['series'] as $rTMDBID => $rData) {
            file_put_contents(WATCH_TMP_PATH . 'series_' . $rTMDBID . '.cache', json_encode($rData));
        }
        foreach ($rTMDBDatabase['movie'] as $rTMDBID => $rData) {
            file_put_contents(WATCH_TMP_PATH . 'movie_' . $rTMDBID . '.cache', json_encode($rData));
        }
        echo 'Finished generating cache!' . "\n";
        return array_flip($rStreamDatabase);
    }

    /** New nodes return paginated modification times. Old nodes return paths only. */
    public static function remoteFiles(int $rServerID, string $directory, array $rExtensions): ?array {
        $rFiles = ApiClient::scanRecursive($rServerID, $directory, $rExtensions, true);
        if (!is_array($rFiles) || isset($rFiles['result'])) {
            return null;
        }
        if (array_is_list($rFiles)) {
            if (array_filter($rFiles, static fn($path) => !is_string($path))) {
                return null;
            }
            $rFiles = array_fill_keys($rFiles, null);
        }
        // A malformed listing must never drive delete_missing.
        $prefix = rtrim($directory, '/') . '/';
        foreach ($rFiles as $path => $time) {
            if (!str_starts_with($path, $prefix) || preg_match('~(?:^|/)\.\.(?:/|$)|\x00~', $path) || ($time !== null && !is_numeric($time))) {
                return null;
            }
        }
        return $rFiles;
    }

    /**
     * A load balancer's folder through its system API: its media files as
     * path => modification time (null each, from a node that predates the
     * listing's `stat` option) and its subtitle files. Null when the node did
     * not answer or refused the folder (it lists only under its Scan Roots).
     *
     * @return array{files: array<string, int|null>, subtitles: list<string>}|null
     */
    private static function remoteListing($rServerID, array $rRow, array $rExtensions) {
        $rFiles = self::remoteFiles($rServerID, $rRow['directory'], $rExtensions);
        if ($rFiles === null) {
            return null;
        }
        $rSubtitles = array();
        if (!empty($rRow['auto_subtitles']) || !empty($rRow['download_subtitles'])) {
            $rSubtitles = array_keys(self::remoteFiles($rServerID, $rRow['directory'], SubtitleDownloader::SUBTITLE_EXTENSIONS) ?? []);
        }
        return array('files' => $rFiles, 'subtitles' => $rSubtitles);
    }

    /**
     * The files of a folder listed without times that have now been seen for
     * FILE_STABLE_SECONDS: the stand-in for "not written to lately" on a node
     * whose listing has no times. Kept per folder in WATCH_TMP_PATH; a file no
     * longer listed is forgotten.
     *
     * @param string[] $rFiles
     * @return array<string, true>
     */
    public static function settled($rFolderID, array $rFiles, $rNow) {
        $rPath = WATCH_TMP_PATH . 'seen_' . intval($rFolderID) . '.json';
        $rSeen = json_decode((string) @file_get_contents($rPath), true);
        $rSeen = is_array($rSeen) ? $rSeen : array();
        $rNext = $rOut = array();
        foreach ($rFiles as $rFile) {
            $rNext[$rFile] = intval($rSeen[$rFile] ?? $rNow);
            if ($rNow - $rNext[$rFile] >= self::FILE_STABLE_SECONDS) {
                $rOut[$rFile] = true;
            }
        }
        file_put_contents($rPath, json_encode($rNext, JSON_UNESCAPED_UNICODE));
        return $rOut;
    }

    /**
     * The `find` that lists a folder's files with one of $rExtensions (every
     * file when none is given). The folder is one argument whatever it holds:
     * it stood between double quotes through escapeshellcmd(), which leaves
     * paired quotes alone, so a path with two of them added arguments to find
     * (-delete, -exec). An extension is letters and digits, or matches
     * nothing, and a folder that is not an absolute path lists nothing (one
     * starting with `-` would be read as an option).
     *
     * @param list<string> $rExtensions
     */
    public static function findCommand(string $rDirectory, array $rExtensions): string {
        if (substr($rDirectory, 0, 1) !== '/') {
            return '/usr/bin/find /dev/null -false';
        }
        $rCommand = '/usr/bin/find ' . escapeshellarg($rDirectory);
        if (count($rExtensions) == 0) {
            return $rCommand;
        }
        $rValid = array_values(array_filter(array_map('strval', $rExtensions), static fn(string $rExtension): bool => (bool) preg_match('/^[A-Za-z0-9]{1,16}\z/', $rExtension)));
        if (count($rValid) == 0) {
            return $rCommand . ' -false';
        }
        return $rCommand . ' -regex ' . escapeshellarg('.*\.\(' . implode('\|', $rValid) . '\)');
    }

    /**
     * Resolve the effective TMDb/IMDb metadata language for a watch folder row.
     */
    public static function resolveFolderLanguage(array $rRow, array $rSettings = array()): string {
        $rCategoryLanguages = json_decode((string) ($rRow['category_languages'] ?? '{}'), true);
        if (is_array($rCategoryLanguages)) {
            $rCatLang = VodImportOptions::normalizeLanguage((string) ($rCategoryLanguages[(string) intval($rRow['category_id'] ?? 0)] ?? ''));
            if ($rCatLang !== '') {
                return $rCatLang;
            }
        }
        $rFolderLang = VodImportOptions::normalizeLanguage((string) ($rRow['language'] ?? ''));
        if ($rFolderLang !== '') {
            return $rFolderLang;
        }
        return VodImportOptions::normalizeLanguage((string) ($rSettings['tmdb_language'] ?? ''));
    }

    public static function videoExtensions(array $folder): array {
        $extensions = json_decode((string) ($folder['allowed_extensions'] ?? ''), true);
        return is_array($extensions) && $extensions ? $extensions : self::DEFAULT_WATCH_EXTENSIONS;
    }

    /** Scan one folder of $rServerID and import its new files. */
    private static function scanFolder(array $rRow, $rServerID, array $rStreamDatabaseSet, array $rSettings, $rThreadCount, $rMaxFilesPerRun) {
        $db = self::db();
        // Another server's folder: MAIN lists it through the node and imports for it.
        $rRemote = $rServerID !== intval(SERVER_ID);
        $db->query('UPDATE `watch_folders` SET `last_run` = UNIX_TIMESTAMP() WHERE `id` = ?;', $rRow['id']);
        $rExtensions = self::videoExtensions($rRow);
        $rSubtitles = $rFiles = array();
        $rTimes = null;
        if (!empty($rRow['rclone_dir'])) {
            $rCommand = 'rclone --config "' . CONFIG_PATH . 'rclone.conf" lsjson ' . escapeshellarg($rRow['rclone_dir']) . ' -R --fast-list --files-only';
            exec($rCommand, $rRcloneFiles, $status);
            if ($status !== 0) return;
            $rData = implode(' ', $rRcloneFiles);
            $rPos = strpos($rData, '[');
            if ($rPos === false) return;
            $rData = substr($rData, $rPos);
            $rRcloneFiles = json_decode($rData, true);
            if (!is_array($rRcloneFiles) || !array_is_list($rRcloneFiles)) return;
            foreach ($rRcloneFiles as $rFile) {
                if (!is_array($rFile) || empty($rFile['Path']) || empty($rFile['Name'])) return;
                $rFile['Path'] = rtrim($rRow['directory'], '/') . '/' . $rFile['Path'];
                if (in_array(strtolower(pathinfo($rFile['Name'], PATHINFO_EXTENSION)), $rExtensions, true)) {
                    $rFiles[] = $rFile['Path'];
                }
                if (!empty($rRow['auto_subtitles']) || !empty($rRow['download_subtitles'])) {
                    if (in_array(strtolower(pathinfo($rFile['Path'], PATHINFO_EXTENSION)), SubtitleDownloader::SUBTITLE_EXTENSIONS)) {
                        $rSubtitles[] = $rFile['Path'];
                    }
                }
            }
        } elseif ($rRemote) {
            $rListing = self::remoteListing($rServerID, $rRow, $rExtensions);
            if ($rListing === null) {
                // Nothing listed is not "every file is gone": no cleanup either.
                echo 'Server #' . $rServerID . ' did not list ' . $rRow['directory'] . ' (offline, or outside its Scan Roots).' . "\n";
                return;
            }
            $rTimes = $rListing['files'];
            $rFiles = array_keys($rTimes);
            $rSubtitles = $rListing['subtitles'];
        } else {
            // The folder is one escapeshellarg()'d argument and each extension letters and digits (findCommand()).
            // nosemgrep: php.lang.security.exec-use.exec-use
            exec(self::findCommand((string) $rRow['directory'], $rExtensions), $rFiles, $status);
            if ($status !== 0) return;
            if (!empty($rRow['auto_subtitles']) || !empty($rRow['download_subtitles'])) {
                // nosemgrep: php.lang.security.exec-use.exec-use
                exec(self::findCommand((string) $rRow['directory'], SubtitleDownloader::SUBTITLE_EXTENSIONS) . ' -type f', $rSubtitles);
            } else {
                $rSubtitles = array();
            }
        }
        $rNow = time();
        $rSettled = ($rTimes !== null && in_array(null, $rTimes, true)) ? self::settled($rRow['id'], $rFiles, $rNow) : array();
        $rThreadData = self::importItems($rRow, $rServerID, $rFiles, $rTimes, $rSettled, $rSubtitles, $rStreamDatabaseSet, $rSettings, $rMaxFilesPerRun, $rNow);
        if (count($rThreadData) > 0) {
            echo 'Scan complete! Adding ' . count($rThreadData) . ' files...' . "\n";
        }
        $rCommands = array();
        foreach ($rThreadData as $rData) {
            $rCommands[] = '/usr/bin/timeout 60 ' . PHP_BIN . ' ' . MAIN_HOME . 'console.php vod_import_item ' . escapeshellarg(base64_encode(json_encode($rData, JSON_UNESCAPED_UNICODE)));
        }
        $db->close_mysql();
        if (getenv('WATCH_DEBUG')) {
            foreach ($rCommands as $rCommand) {
                passthru($rCommand . ' 2>&1', $rCode);
                echo 'Import exit code: ' . $rCode . PHP_EOL;
            }
        } else {
            Multithread::pool($rCommands, $rThreadCount);
        }
        $db->db_connect();
        if (!empty($rRow['delete_missing'])) {
            self::cleanupMissing($rRow, $rFiles, $rServerID);
        }
        self::checkBouquets();
    }

    /**
     * The import jobs for a folder's new files: those settled (not written to
     * for FILE_STABLE_SECONDS, by their time, or by settled() when the listing
     * had none) and not yet a stream of $rServerID. Another server's file is
     * imported for it (import mode, `s:<server>:<path>`, no ffprobe here).
     *
     * @param string[] $rFiles
     * @param array<string, int|null>|null $rTimes a remote listing's times; null: stat the files here
     * @param array<string, true> $rSettled
     * @param string[] $rSubtitles
     * @return list<array<string, mixed>>
     */
    public static function importItems(array $rRow, $rServerID, array $rFiles, $rTimes, array $rSettled, array $rSubtitles, array $rStreamDatabaseSet, array $rSettings, $rMaxFilesPerRun, $rNow) {
        $rRemote = $rServerID !== intval(SERVER_ID);
        $rSubtitlesSet = array_flip($rSubtitles);
        $rAttachSubtitles = !empty($rRow['auto_subtitles']) || !empty($rRow['download_subtitles']);
        $rResolvedLanguage = self::resolveFolderLanguage($rRow, $rSettings);
        $rMetadataSource = (string) ($rRow['metadata_source'] ?? ($rSettings['vod_metadata_source'] ?? 'tmdb_imdb'));
        $rThreadData = array();

        foreach ($rFiles as $rFile) {
            if ($rTimes !== null) {
                $rStable = $rTimes[$rFile] !== null ? $rNow - $rTimes[$rFile] >= self::FILE_STABLE_SECONDS : isset($rSettled[$rFile]);
            } else {
                $rStable = $rNow - (int) @filemtime($rFile) >= self::FILE_STABLE_SECONDS;
            }
            if ($rStable) {
                if (!isset($rStreamDatabaseSet[json_encode(array('s:' . $rServerID . ':' . $rFile), JSON_UNESCAPED_UNICODE)])) {
                    $rPathInfo = pathinfo($rFile);
                    $rSubtitleData = $rAttachSubtitles ? SubtitleDownloader::matchSidecars($rFile, $rSubtitlesSet, intval($rServerID)) : array();

                    $rData = array(
                        'type'                 => $rRow['type'],
                        'directory'            => $rRow['directory'],
                        'file'                 => $rFile,
                        'subtitles'            => $rSubtitleData,
                        'category_id'          => $rRow['category_id'],
                        'bouquets'             => $rRow['bouquets'],
                        'disable_tmdb'         => $rRow['disable_tmdb'],
                        'ignore_no_match'      => $rRow['ignore_no_match'],
                        'fb_bouquets'          => $rRow['fb_bouquets'],
                        'fb_category_id'       => $rRow['fb_category_id'],
                        'language'             => $rResolvedLanguage,
                        'metadata_source'      => $rMetadataSource,
                        'attach_subtitles'     => (int) $rAttachSubtitles,
                        'download_subtitles'   => (int) ($rRow['download_subtitles'] ?? 0),
                        'subtitle_languages'   => $rRow['subtitle_languages'] ?? '[]',
                        'subtitle_providers'   => $rRow['subtitle_providers'] ?? '[]',
                        'read_native'          => $rRow['read_native'],
                        'movie_symlink'        => $rRow['movie_symlink'],
                        'remove_subtitles'     => $rRow['remove_subtitles'],
                        'auto_encode'          => $rRow['auto_encode'],
                        'auto_upgrade'         => $rRow['auto_upgrade'],
                        'fallback_title'       => $rRow['fallback_title'],
                        'ffprobe_input'        => $rRow['ffprobe_input'],
                        'extract_metadata'     => $rRow['extract_metadata'],
                        'transcode_profile_id' => $rRow['transcode_profile_id'],
                        'max_genres'           => intval($rSettings['max_genres'] ?? 0),
                        'duplicate_tmdb'       => $rRow['duplicate_tmdb'],
                        'target_container'     => $rRow['target_container'],
                        'alternative_titles'   => $rSettings['alternative_titles'] ?? 0,
                        'fallback_parser'      => $rSettings['fallback_parser'] ?? 0,
                    );

                    if ($rRemote) {
                        $rTitle = $rPathInfo['filename'];
                        $rData = array_merge($rData, array(
                            'import'           => true,
                            'file'             => 's:' . $rServerID . ':' . $rFile,
                            'title'            => $rTitle,
                            'servers'          => array($rServerID),
                            'direct_source'    => 0,
                            'direct_proxy'     => 0,
                            'ffprobe_input'    => 0,
                            'extract_metadata' => 0,
                        ));
                    }
                    $rThreadData[] = $rData;
                    if (0 < $rMaxFilesPerRun && count($rThreadData) == $rMaxFilesPerRun) {
                        break;
                    }
                }
            }
        }
        return $rThreadData;
    }
}

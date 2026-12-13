<?php

namespace XcVm\Module\Watchfolder;

use XcVm\Cli\CommandInterface;
use XcVm\Domain\Vod\Files\FileRelinker;
use XcVm\Domain\Vod\Subtitles\SubtitleDownloader;
use XcVm\Domain\Vod\Import\VodImportLog;
use XcVm\Core\Events\Vod\VodImportResultEvent;

/**
 * watch:relink <folder id> [--apply]
 *
 * Points the panel's movies / episodes of one watch folder whose file is gone
 * at the file that is there now under another name (Juzni Vetar S03E10.mp4 ->
 * Juzni.Vetar.S03E10.mp4), in one go. Run on MAIN, as xc_vm.
 *
 * - Lists the folder: this server's disk, or another server's through its
 *   system API (as the scan does; the folder must be under its Scan Roots).
 * - Takes the streams of that type whose source lies in the folder and whose
 *   file is not in the listing.
 * - For each, looks for exactly one listed file with the same key (title +
 *   SxxEyy, or title + year: FileRelinker::matchKey) that no stream uses.
 *   None or several: left alone and reported.
 * - Without --apply it only prints what it would do. With --apply each match
 *   is relinked as core's upgrade does it (FileRelinker::relink).
 *
 * @package XC_VM_Module_Watch
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */
class RelinkCommand implements CommandInterface {
    use \XcVm\Infrastructure\Database\DatabaseAware;

    public function getName(): string {
        return 'watch:relink';
    }

    public function getDescription(): string {
        return 'Watch Folder — point streams whose file was renamed at the new file (dry run unless --apply)';
    }

    public function execute(array $rArgs): int {
        $rFolderID = intval($rArgs[0] ?? 0);
        $rApply = in_array('--apply', $rArgs, true);
        $rFolder = $rFolderID > 0 ? WatchService::getWatchFolder($rFolderID) : null;
        if (!is_array($rFolder) || !in_array($rFolder['type'] ?? '', array('movie', 'series'), true)) {
            echo 'Usage: console.php watch:relink <movie or series folder id> [--apply]' . "\n";
            return 1;
        }
        if (!empty($rFolder['rclone_dir'])) {
            echo 'Relink requires a local or node folder, not an rclone listing.' . PHP_EOL;
            return 1;
        }
        $rServerID = intval($rFolder['server_id']);
        $rDir = rtrim((string) $rFolder['directory'], '/') . '/';
        $rType = $rFolder['type'] === 'movie' ? 1 : 2;

        $rFiles = self::listFiles($rFolder, $rServerID, $rDir);
        if ($rFiles === null) {
            echo 'Could not list ' . $rDir . ' on server #' . $rServerID . ' (offline, or outside its Scan Roots).' . "\n";
            return 1;
        }
        $rFiles = array_values(array_filter($rFiles, static fn($rFile) => str_starts_with($rFile, $rDir) && !preg_match('~(?:^|/)\.\.(?:/|$)|\x00~', $rFile)));
        $rFileSet = array_fill_keys($rFiles, true);
        $rFiles = array_filter($rFiles, static fn($file) => !in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), SubtitleDownloader::SUBTITLE_EXTENSIONS, true));

        // Every stream source in the folder (what is in use), and the missing ones.
        $serverPrefix = 's:' . $rServerID . ':';
        $rPrefix = $serverPrefix . $rDir;
        $db = self::db();
        if (!$db->query('SELECT `id`, `type`, `stream_source` FROM `streams` WHERE `type` IN (2, 5) AND `stream_source` LIKE ?;', '%"' . $serverPrefix . '%')) {
            echo 'Cannot read stream sources.' . PHP_EOL;
            return 1;
        }
        $rUsed = $rMissing = $missingKeys = [];
        foreach ($db->get_rows() ?: [] as $rRow) {
            $rSources = json_decode((string) $rRow['stream_source'], true);
            if (!is_array($rSources)) {
                continue;
            }
            foreach ($rSources as $rSource) {
                if (!is_string($rSource) || !str_starts_with($rSource, $rPrefix)) {
                    continue;
                }
                $rPath = substr($rSource, strlen($serverPrefix));
                $rUsed[$rPath] = true;
                if (isset($rFileSet[$rPath]) || count($rSources) !== 1 || (int) $rRow['type'] !== ($rType === 1 ? 2 : 5)) {
                    continue;
                }
                $key = FileRelinker::matchKey(basename($rPath), $rType);
                $missingKeys[$key] = ($missingKeys[$key] ?? 0) + 1;
                $rMissing[] = ['id' => (int) $rRow['id'], 'key' => $key, 'path' => $rPath];
            }
        }

        // Unused listed files by key.
        $rByKey = array();
        foreach ($rFiles as $rFile) {
            if (isset($rUsed[$rFile])) {
                continue;
            }
            $rKey = FileRelinker::matchKey(basename($rFile), $rType);
            if ($rKey !== '' && $rKey !== '|') {
                $rByKey[$rKey][] = $rFile;
            }
        }

        echo ($rApply ? 'Relinking' : 'Dry run (add --apply to change)') . ': folder #' . $rFolderID . ' ' . $rDir . ' on server #' . $rServerID . ', ' . count($rFiles) . ' files, ' . count($rMissing) . ' streams with a missing file.' . "\n";
        $rDone = $rNone = $rAmbiguous = $failed = 0;
        foreach ($rMissing as $rStream) {
            $rKey = $rStream['key'];
            $rCandidates = $rByKey[$rKey] ?? array();
            if (count($rCandidates) === 0) {
                $rNone++;
                echo '  no file:   #' . $rStream['id'] . ' ' . basename($rStream['path']) . "\n";
                continue;
            }
            if (count($rCandidates) > 1 || $missingKeys[$rKey] > 1) {
                $rAmbiguous++;
                echo '  ambiguous: #' . $rStream['id'] . ' ' . basename($rStream['path']) . ' -> ' . implode(' | ', array_map('basename', $rCandidates)) . "\n";
                continue;
            }
            $rNew = $rCandidates[0];
            if ($rApply) {
                try {
                    if (!FileRelinker::relink($rStream['id'], $rServerID, $rNew, $rFolder, 's:' . $rServerID . ':' . $rStream['path'], $rFileSet)) {
                        throw new \RuntimeException('Invalid replacement path');
                    }
                } catch (\RuntimeException $error) {
                    echo '  failed: #' . $rStream['id'] . ' ' . $error->getMessage() . PHP_EOL;
                    $failed++;
                    continue;
                }
                VodImportLog::record(new VodImportResultEvent($rType, $rServerID, $rNew, VodImportResultEvent::STATUS_UPGRADED, $rStream['id']));
            }
            echo '  ' . ($rApply ? 'relinked' : 'would link') . ': #' . $rStream['id'] . ' ' . basename($rStream['path']) . ' -> ' . basename($rNew) . "\n";
            unset($rByKey[$rKey]);
            $rDone++;
        }
        echo ($rApply ? 'Relinked ' : 'Would relink ') . $rDone . ', no matching file ' . $rNone . ', ambiguous ' . $rAmbiguous . '.' . "\n";
        if ($rApply && $rDone > 0) {
            echo 'Now refresh the caches: console.php cron:cache' . "\n";
        }
        return $failed > 0 ? 1 : 0;
    }

    /** @return list<string>|null the folder's videos and subtitles (full paths) */
    private static function listFiles(array $rFolder, int $rServerID, string $rDir): ?array {
        $rExtensions = array_values(array_unique(array_merge(WatchCron::videoExtensions($rFolder), SubtitleDownloader::SUBTITLE_EXTENSIONS)));
        if ($rServerID === intval(SERVER_ID)) {
            $rOut = array();
            // nosemgrep: php.lang.security.exec-use.exec-use
            exec(WatchCron::findCommand(rtrim($rDir, '/'), $rExtensions) . ' -type f', $rOut, $status);
            return $status === 0 ? $rOut : null;
        }
        $rList = WatchCron::remoteFiles($rServerID, rtrim($rDir, '/'), $rExtensions);
        return $rList === null ? null : array_keys($rList);
    }
}

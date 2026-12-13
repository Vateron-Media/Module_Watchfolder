<?php

namespace XcVm\Module\Watchfolder;

use XcVm\Core\Config\SettingsManager;
use XcVm\Core\Database\QueryHelper;
use XcVm\Core\Process\ProcessManager;
use XcVm\Core\Process\ProcessRunner;
use XcVm\Domain\Vod\Subtitles\SubtitleFile;
use XcVm\Domain\Vod\Import\VodImportOptions;
use XcVm\Core\Util\AdminHelpers;

/**
 * WatchService — watch service
 *
 * @package XC_VM_Module_Watch
 * @author  Divarion_D <https://github.com/Divarion-D>
 * @copyright 2025-2026 Vateron Media
 * @link    https://github.com/Vateron-Media/XC_VM
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */

class WatchService {

    use \XcVm\Infrastructure\Database\DatabaseAware;

	/** The core version alone does not distinguish builds with migration 112. */
	public static function migrateImportSettings(): void {
		$db = self::db();
		if (!class_exists(VodImportOptions::class) || !class_exists(SubtitleFile::class)
			|| !$db->query('SHOW COLUMNS FROM settings;')
			|| array_diff([...array_values(VodImportOptions::FIELDS), 'vod_imdb_enabled', 'vod_subtitles_enabled'], array_column($db->get_rows(), 'Field'))) {
			throw new \RuntimeException('Watchfolder 1.4.0 requires the VOD import services and core migration 112.');
		}
		if (!$db->query("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'watch_settings';")) {
			throw new \RuntimeException('Cannot inspect legacy import settings');
		}
		if (!$db->num_rows()) {
			return;
		}
		if (!$db->query('SELECT setting_key, setting_value FROM watch_settings;')) {
			throw new \RuntimeException('Cannot read legacy import settings');
		}
		$legacy = [];
		foreach ($db->get_rows() as $row) {
			$column = VodImportOptions::FIELDS[$row['setting_key']] ?? null;
			if ($column !== null && (string) $row['setting_value'] !== '') {
				$legacy[$column] = $row['setting_value'];
			}
		}
		// One atomic update also leaves ModuleManager's migration transaction in charge.
		$values = VodImportOptions::normalize($legacy);
		if ($values) {
			$assignments = [];
			foreach (array_keys($values) as $column) {
				$assignments[] = "`$column` = COALESCE(NULLIF(`$column`, ''), ?)";
			}
			if (!$db->query('UPDATE settings SET ' . implode(', ', $assignments), ...array_values($values))) {
				throw new \RuntimeException('Cannot migrate import settings');
			}
			SettingsManager::clearCache();
		}
	}

	/**
	 * Save the folder-scan settings. TMDb matching, parallel imports and the
	 * genre mapping are core's (Settings → VOD Import).
	 *
	 * @param array $rData
	 * @return array
	 */
	public static function editWatchSettings($rData) {
		$db = self::db();
		$db->query('UPDATE `settings` SET `scan_seconds` = ?, `max_items` = ?;', intval($rData['scan_seconds'] ?? 0), intval($rData['max_items'] ?? 0));

		SettingsManager::clearCache();

		return array('status' => STATUS_SUCCESS);
	}

	public static function processWatchFolder($rData) {
		$db = self::db();
		$rExisting = null;
		if (isset($rData['edit'])) {
			$rExisting = self::getWatchFolder((int) $rData['edit']);
			if (!$rExisting) {
				return array('status' => STATUS_FAILURE);
			}
			unset($rData['id']);
			$rArray = AdminHelpers::overwriteData($rExisting, $rData);
		} else {
			$rArray = QueryHelper::verifyPostTable('watch_folders', $rData);
			unset($rArray['id']);
		}

		$rPath = (string) ($rData['selected_path'] ?? '');
		// An absolute path, and not the root: the scan hands it to find.
		if (!(0 < strlen($rPath) && $rPath != '/' && substr($rPath, 0, 1) === '/')) {
			return array('status' => STATUS_INVALID_DIR, 'data' => $rData);
		}

		$rFolderType = (string) ($rData['folder_type'] ?? $rExisting['type'] ?? 'movie');
		if (!in_array($rFolderType, ['movie', 'series'], true)) {
			return array('status' => STATUS_FAILURE);
		}
		if (isset($rData['edit'])) {
			$db->query('SELECT COUNT(*) AS `count` FROM `watch_folders` WHERE `directory` = ? AND `server_id` = ? AND `type` = ? AND `id` <> ?;', $rPath, $rArray['server_id'], $rFolderType, $rArray['id']);
		} else {
			$db->query('SELECT COUNT(*) AS `count` FROM `watch_folders` WHERE `directory` = ? AND `server_id` = ? AND `type` = ?;', $rPath, $rArray['server_id'], $rFolderType);
		}

		if (0 < $db->get_row()['count']) {
			return array('status' => STATUS_EXISTS_DIR, 'data' => $rData);
		}

		$bouquets = is_array($rData['bouquets'] ?? null) ? $rData['bouquets'] : array();
		$fbBouquets = is_array($rData['fb_bouquets'] ?? null) ? $rData['fb_bouquets'] : array();

		$rArray['type'] = $rFolderType;
		$rArray['directory'] = $rPath;
		$rArray['bouquets'] = '[' . implode(',', array_map('intval', $bouquets)) . ']';
		$rArray['fb_bouquets'] = '[' . implode(',', array_map('intval', $fbBouquets)) . ']';
		$rArray['allowed_extensions'] = is_array($rData['allowed_extensions'] ?? null) && count($rData['allowed_extensions']) > 0 ? json_encode(array_values($rData['allowed_extensions'])) : '[]';
		$rArray['target_container'] = (($rData['target_container'] ?? 'auto') == 'auto' ? null : $rData['target_container']);
		$rArray['category_id'] = intval($rData['category_id_' . $rFolderType] ?? 0);
		$rArray['fb_category_id'] = intval($rData['fb_category_id_' . $rFolderType] ?? 0);

		// Folder-level TMDb/IMDb language & metadata source.
		$rArray['language'] = VodImportOptions::normalizeLanguage((string) ($rData['language'] ?? ''));
		$rSource = strtolower(trim((string) ($rData['metadata_source'] ?? 'tmdb')));
		$rArray['metadata_source'] = in_array($rSource, VodImportOptions::METADATA_SOURCES, true) ? $rSource : 'tmdb';

		// Per-category language overrides (preserving entries for other categories).
		$categoryLanguage = VodImportOptions::normalizeLanguage((string) ($rData['category_language_' . $rFolderType] ?? ''));
		$rCategoryLanguages = is_array($rExisting) ? (json_decode((string) ($rExisting['category_languages'] ?? '{}'), true) ?: array()) : array();
		if (!is_array($rCategoryLanguages)) {
			$rCategoryLanguages = array();
		}
		if ($rArray['category_id'] > 0 && $categoryLanguage !== '') {
			$rCategoryLanguages[(string) $rArray['category_id']] = $categoryLanguage;
		} elseif ($rArray['category_id'] > 0) {
			unset($rCategoryLanguages[(string) $rArray['category_id']]);
		}
		$rArray['category_languages'] = count($rCategoryLanguages) > 0 ? json_encode($rCategoryLanguages, JSON_UNESCAPED_SLASHES) : '{}';

		// Subtitle languages & providers.
		$rArray['subtitle_languages'] = json_encode(VodImportOptions::languages((array) ($rData['subtitle_languages'] ?? [])));
		$rArray['subtitle_providers'] = json_encode(VodImportOptions::sanitizeProviders($rData['subtitle_providers'] ?? []));

		foreach (array('remove_subtitles', 'duplicate_tmdb', 'extract_metadata', 'fallback_title', 'disable_tmdb', 'ignore_no_match', 'auto_subtitles', 'download_subtitles', 'auto_upgrade', 'read_native', 'movie_symlink', 'auto_encode', 'ffprobe_input', 'delete_missing', 'active') as $rKey) {
			$rArray[$rKey] = !empty($rData[$rKey]) ? 1 : 0;
		}

		$rPrepare = QueryHelper::prepareArray($rArray);
		$rQuery = 'REPLACE INTO `watch_folders`(' . $rPrepare['columns'] . ') VALUES(' . $rPrepare['placeholder'] . ');';

		if ($db->query($rQuery, ...$rPrepare['data'])) {
			$rInsertID = $db->last_insert_id();
			return array('status' => STATUS_SUCCESS, 'data' => array('insert_id' => $rInsertID));
		}

		return array('status' => STATUS_FAILURE, 'data' => $rData);
	}

	/**
	 * Admin API: one folder.
	 *
	 * @param int $rID
	 * @return array
	 */
	public static function apiGetFolder(int $rID) {
		$rFolder = self::getWatchFolder($rID);
		return $rFolder ? array('status' => STATUS_SUCCESS, 'data' => $rFolder) : array('status' => STATUS_FAILURE);
	}

	/**
	 * Admin API: create a folder, or edit the one `$rID` names; replies with
	 * the stored folder.
	 *
	 * @param array    $rData
	 * @param int|null $rID
	 * @return array
	 */
	public static function apiSaveFolder(array $rData, ?int $rID = null) {
		unset($rData['edit'], $rData['id']);
		if ($rID !== null) {
			if (!self::getWatchFolder($rID)) {
				return array('status' => STATUS_FAILURE);
			}
			$rData['edit'] = $rID;
		}
		$rReturn = self::processWatchFolder($rData);
		if (isset($rReturn['data']['insert_id'])) {
			$rReturn['data'] = self::apiGetFolder((int) $rReturn['data']['insert_id'])['data'] ?? null;
		}
		return $rReturn;
	}

	/**
	 * Admin API: delete a folder.
	 *
	 * @param int $rID
	 * @return array
	 */
	public static function apiDeleteFolder(int $rID) {
		return array('status' => self::deleteWatchFolder($rID) ? STATUS_SUCCESS : STATUS_FAILURE);
	}

	/**
	 * A watch-folder row by id.
	 *
	 * @param int $rID
	 * @return array|false The row, or false if there is none.
	 */
	public static function getWatchFolder(int $rID) {
		$db = self::db();
		$db->query('SELECT * FROM `watch_folders` WHERE `id` = ?;', $rID);
		return $db->num_rows() == 1 ? $db->get_row() : false;
	}

	/**
	 * Delete a watch folder.
	 *
	 * @param int $rID
	 * @return bool False if there is no such folder.
	 */
	public static function deleteWatchFolder(int $rID) {
		if (!self::getWatchFolder($rID)) {
			return false;
		}
		self::db()->query('DELETE FROM `watch_folders` WHERE `id` = ?;', $rID);
		return true;
	}

	public static function getWatchFolders($rType = null) {
		$db = self::db();
		if ($rType) {
			$db->query("SELECT * FROM `watch_folders` WHERE `type` = ? AND `type` <> 'plex' ORDER BY `id` ASC;", $rType);
		} else {
			$db->query("SELECT * FROM `watch_folders` WHERE `type` <> 'plex' ORDER BY `id` ASC;");
		}

		return $db->get_rows();
	}

	public static function forceWatch($rServerID, $rWatchID) {
		// A folder this server scans (its own, or on MAIN a cluster node's) runs here.
		// No other server is left to ask: the `/api` watch_force went with PR #392,
		// and MAIN scans every node of mode 1 and up (WatchCron::scannedServers()).
		if (in_array(intval($rServerID), WatchCron::scannedServers(), true)) {
			return ProcessRunner::start(array(PHP_BIN, MAIN_HOME . 'console.php', 'cron:watch', (string) intval($rWatchID)));
		}
		return false;
	}

	public static function enableWatch() {
		return self::db()->query("UPDATE `watch_folders` SET `active` = 1 WHERE `type` <> 'plex';");
	}

	public static function disableWatch() {
		return self::db()->query("UPDATE `watch_folders` SET `active` = 0 WHERE `type` <> 'plex';");
	}

	/**
	 * Stop the scan and its import workers. They run here for every folder
	 * this server scans, the cluster nodes' included (WatchCron::scannedServers()),
	 * as the php-fpm user, so this server stops them itself: the `/api`
	 * kill_watch each server was once asked through went with PR #392.
	 */
	public static function killWatch() {
		$rPidFile = CACHE_TMP_PATH . 'watch_pid';
		$rPID = file_exists($rPidFile) ? intval(file_get_contents($rPidFile)) : 0;
		if ($rPID && ProcessManager::isRunning($rPID, 'php')) {
			ProcessManager::kill($rPID);
		}
		foreach (glob(WATCH_TMP_PATH . '*.wpid') ?: array() as $rWorkerFile) {
			$rWorker = intval(basename($rWorkerFile, '.wpid'));
			if ($rWorker && ProcessManager::isRunning($rWorker, 'php')) {
				ProcessManager::kill($rWorker);
			}
			@unlink($rWorkerFile);
		}
		return true;
	}

	/**
	 * Remove a deleted bouquet from every watch folder that referenced it.
	 *
	 * Reacts to BouquetDeletedEvent so core bouquet deletion no longer needs to
	 * touch the watch_folders table directly.
	 *
	 * @param int $rBouquetID Deleted bouquet id.
	 * @return void
	 */
	public static function handleBouquetDeleted($rBouquetID) {
		$db = self::db();
		$db->query("SELECT `id`, `bouquets`, `fb_bouquets` FROM `watch_folders` WHERE JSON_CONTAINS(`bouquets`, ?, '\$') OR JSON_CONTAINS(`fb_bouquets`, ?, '\$');", $rBouquetID, $rBouquetID);

		foreach ($db->get_rows() as $rRow) {
			$rBouquets = json_decode($rRow['bouquets'], true) ?: array();
			if (($rKey = array_search($rBouquetID, $rBouquets)) !== false) {
				unset($rBouquets[$rKey]);
			}

			$rFbBouquets = json_decode($rRow['fb_bouquets'], true) ?: array();
			if (($rKey = array_search($rBouquetID, $rFbBouquets)) !== false) {
				unset($rFbBouquets[$rKey]);
			}

			$db->query(
				"UPDATE `watch_folders` SET `bouquets` = ?, `fb_bouquets` = ? WHERE `id` = ?;",
				'[' . implode(',', array_map('intval', $rBouquets)) . ']',
				'[' . implode(',', array_map('intval', $rFbBouquets)) . ']',
				$rRow['id']
			);
		}
	}

	/**
	 * A deleted category: folders that named it (as their category or their
	 * fallback) name none. Reacts to CategoryDeletedEvent.
	 *
	 * @param int $rCategoryID
	 * @return void
	 */
	public static function handleCategoryDeleted($rCategoryID) {
		$db = self::db();
		$db->query('UPDATE `watch_folders` SET `category_id` = 0 WHERE `category_id` = ?;', (int) $rCategoryID);
		$db->query('UPDATE `watch_folders` SET `fb_category_id` = 0 WHERE `fb_category_id` = ?;', (int) $rCategoryID);
	}

	/**
	 * A deleted transcoding profile: folders that used it transcode with none.
	 * Reacts to TranscodeProfileDeletedEvent.
	 *
	 * @param int $rProfileID
	 * @return void
	 */
	public static function handleTranscodeProfileDeleted($rProfileID) {
		self::db()->query('UPDATE `watch_folders` SET `transcode_profile_id` = 0 WHERE `transcode_profile_id` = ?;', (int) $rProfileID);
	}

	/** Copy old outcomes once per file; keep the source table for rollback. */
	public static function migrateImportLogs(): void {
		$db = self::db();
		if (!$db->query("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'watch_logs';")) {
			throw new \RuntimeException('watchfolder: cannot check the legacy import log');
		}
		if ($db->num_rows() === 0) {
			return;
		}
		$rBefore = PHP_INT_MAX;
		do {
			if (!$db->query('SELECT * FROM `watch_logs` WHERE `id` < ? ORDER BY `id` DESC LIMIT 500;', $rBefore)) {
				throw new \RuntimeException('watchfolder: cannot read the legacy import log');
			}
			$rRows = $db->get_rows();
			foreach ($rRows as $rRow) {
				$rFilename = htmlspecialchars_decode((string) $rRow['filename'], ENT_QUOTES);
				if (!$db->query(
					'INSERT INTO `vod_import_logs` (`type`, `server_id`, `filename`, `title`, `status`, `stream_id`, `dateadded`) SELECT ?, ?, ?, ?, ?, ?, ? WHERE NOT EXISTS (SELECT 1 FROM `vod_import_logs` WHERE `type` = ? AND `server_id` = ? AND `filename` = ?);',
					(int) $rRow['type'], (int) $rRow['server_id'], $rFilename, $rRow['title'] ?? null, (int) $rRow['status'], (int) $rRow['stream_id'], $rRow['dateadded'],
					(int) $rRow['type'], (int) $rRow['server_id'], $rFilename,
				)) {
					throw new \RuntimeException('watchfolder: cannot copy legacy import log row ' . $rRow['id']);
				}
				$rBefore = (int) $rRow['id'];
			}
		} while (count($rRows) === 500);
	}

	/**
	 * Copy the watch folders of a restored backup into watch_folders — moved
	 * here from core's migration, which no longer writes module tables. Only
	 * into an empty table: the same rows handed over again (a reinstall) must
	 * not add the folders twice. All or nothing: one refused row rolls the
	 * copy back.
	 *
	 * Null when nothing was taken (the table already has folders, or a row was
	 * refused): the backup's file must then be kept — core discards it as soon
	 * as `copied` is a number.
	 *
	 * @param iterable<array<string, mixed>> $rRows   the backup's rows (LegacyTableMigrationEvent::rows())
	 * @param string                         $rFormat `xui` or `xc` (an Xtream Codes backup keeps bouquet ids as JSON strings)
	 * @return int|null folders copied; null when none were taken
	 */
	public static function migrateLegacy(iterable $rRows, string $rFormat): ?int {
		$db = self::db();
		$db->query('SELECT COUNT(*) AS `count` FROM `watch_folders`;');
		if ((int) ($db->get_row()['count'] ?? 0) > 0) {
			error_log('watchfolder: watch_folders already has folders; the backup\'s stay in Modules/migration/watch_folders.sql');
			return null;
		}
		try {
			return $db->transactional(static function ($db) use ($rRows, $rFormat): int {
				$rCopied = 0;
				foreach ($rRows as $rRow) {
					$rRow = QueryHelper::verifyPostTable('watch_folders', $rRow);
					if ($rFormat === 'xc') {
						foreach (['bouquets', 'fb_bouquets'] as $rKey) {
							$rRow[$rKey] = '[' . implode(',', array_map('intval', (array) (json_decode((string) ($rRow[$rKey] ?? '[]'), true) ?: []))) . ']';
						}
					}
					$rPrepare = QueryHelper::prepareArray($rRow);
					if (!$db->query('INSERT INTO `watch_folders`(' . $rPrepare['columns'] . ') VALUES(' . $rPrepare['placeholder'] . ');', ...$rPrepare['data'])) {
						throw new \RuntimeException('folder ' . ($rRow['id'] ?? '?') . ' was refused');
					}
					$rCopied++;
				}
				return $rCopied;
			});
		} catch (\RuntimeException $e) {
			error_log('watchfolder: backup folders not copied (' . $e->getMessage() . '); they stay in Modules/migration/watch_folders.sql');
			return null;
		}
	}
}

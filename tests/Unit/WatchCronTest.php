<?php

use XcVm\Core\Events\EventDispatcher;
use XcVm\Module\Watchfolder\WatchCron;
use PHPUnit\Framework\TestCase;

/**
 * DB/filesystem-touching WatchCron methods, driven against TestDb and a
 * throwaway WATCH_TMP_PATH directory.
 */
final class WatchCronTest extends TestCase {

    private TestDb $db;
    private $watchTmp;

    protected function setUp(): void {
        EventDispatcher::setInstance(new EventDispatcher());

        $this->db = new TestDb();
        // cleanupMissing()'s own query, plus every table StreamRepository::
        // deleteStream() touches on the way to actually removing a row (kept
        // minimal — just the columns referenced in its WHERE/SET clauses —
        // so the regression test below exercises the real deletion path
        // instead of a re-implementation of cleanupMissing()'s own SQL).
        $this->db->exec('CREATE TABLE streams (id INT PRIMARY KEY AUTO_INCREMENT, type INTEGER, stream_source TEXT);');
        $this->db->exec('CREATE TABLE streams_servers (stream_id INTEGER, server_id INTEGER, server_stream_id INTEGER, parent_id INTEGER);');
        $this->db->exec('CREATE TABLE servers (id INTEGER PRIMARY KEY, server_type INTEGER);');
        $this->db->exec('CREATE TABLE lines_logs (stream_id INTEGER);');
        $this->db->exec('CREATE TABLE mag_claims (stream_id INTEGER);');
        $this->db->exec('CREATE TABLE streams_episodes (stream_id INTEGER);');
        $this->db->exec('CREATE TABLE streams_errors (stream_id INTEGER);');
        $this->db->exec('CREATE TABLE streams_logs (stream_id INTEGER);');
        $this->db->exec('CREATE TABLE streams_options (stream_id INTEGER);');
        $this->db->exec('CREATE TABLE streams_stats (stream_id INTEGER);');
        $this->db->exec('CREATE TABLE recordings (created_id INTEGER, stream_id INTEGER);');
        $this->db->exec('CREATE TABLE lines_activity (stream_id INTEGER);');
        $this->db->exec('CREATE TABLE signals (server_id INTEGER, time INTEGER, custom_data TEXT, cache INTEGER);');
        $this->db->exec('CREATE TABLE bouquets (id INTEGER PRIMARY KEY, bouquet_movies TEXT, bouquet_series TEXT);');
        // Core's TMDb refresh queue (2.6.3), which deleteStream() empties too.
        $this->db->exec('CREATE TABLE watch_refresh (id INT PRIMARY KEY AUTO_INCREMENT, stream_id INT);');
        WatchCron::setDb($this->db);
        \XcVm\Domain\Stream\StreamRepository::setDb($this->db);
        \XcVm\Domain\Vod\Catalog\MovieService::setDb($this->db);

        // Isolated per-test staging dir for .bouquet fixtures — checkBouquets()
        // itself always globs the real WATCH_TMP_PATH constant, so tests copy
        // their fixtures in and clean them back out (see runCheckBouquetsAgainst()).
        $this->watchTmp = WATCH_TMP_PATH . 'cron_test_' . uniqid() . '/';
        mkdir($this->watchTmp, 0775, true);
    }

    protected function tearDown(): void {
        // A setUp() that threw first (no test DB) leaves it null, and glob('*')
        // unlinked every file in the working directory: the repo root.
        if ($this->watchTmp === null) {
            return;
        }
        foreach (glob($this->watchTmp . '*') as $rFile) {
            unlink($rFile);
        }
        @rmdir($this->watchTmp);
    }

    // --- cleanupMissing: regression for the type=3/type=5 mismatch bug -----

    public function testCleanupMissingDeletesASeriesStreamWhoseFileIsGone(): void {
        // Series episodes are stored with streams.type = 5 (see core VodItemImporter's
        // array('movie' => 2, 'series' => 5) mapping). cleanupMissing() used
        // to filter on type = 3, so a series folder's delete_missing pass
        // never matched anything at all — this exercises the real method.
        $this->db->query("INSERT INTO streams (id, type, stream_source) VALUES (1, 5, '[\"s:1:/media/series/show/ep1.mkv\"]');");
        $this->db->query('INSERT INTO streams_servers (stream_id, server_id) VALUES (1, 1);');

        WatchCron::cleanupMissing(array('type' => 'series', 'directory' => '/media/series'), array());

        $this->db->query('SELECT COUNT(*) AS `count` FROM `streams` WHERE `id` = 1;');
        $this->assertSame(0, (int) $this->db->get_col());
    }

    public function testCleanupMissingSkipsFilesOutsideTheWatchedDirectory(): void {
        $this->db->query("INSERT INTO streams (id, type, stream_source) VALUES (1, 5, '[\"s:1:/media/other/show/ep1.mkv\"]');");
        $this->db->query('INSERT INTO streams_servers (stream_id, server_id) VALUES (1, 1);');

        // A file outside $rFolderRow['directory'] must never be treated as
        // "missing" by this folder's cleanup pass.
        WatchCron::cleanupMissing(array('type' => 'series', 'directory' => '/media/series'), array());

        $this->db->query('SELECT COUNT(*) AS `count` FROM `streams` WHERE `id` = 1;');
        $this->assertSame(1, (int) $this->db->get_col());
    }

    public function testCleanupMissingKeepsStreamsWhoseFileStillExists(): void {
        $this->db->query("INSERT INTO streams (id, type, stream_source) VALUES (1, 5, '[\"s:1:/media/series/show/ep1.mkv\"]');");
        $this->db->query('INSERT INTO streams_servers (stream_id, server_id) VALUES (1, 1);');

        WatchCron::cleanupMissing(
            array('type' => 'series', 'directory' => '/media/series'),
            array('/media/series/show/ep1.mkv')
        );

        $this->db->query('SELECT COUNT(*) AS `count` FROM `streams` WHERE `id` = 1;');
        $this->assertSame(1, (int) $this->db->get_col());
    }

    public function testCleanupMissingIgnoresAnUnrecognizedFolderType(): void {
        $this->db->query("INSERT INTO streams (id, type, stream_source) VALUES (1, 5, '[\"s:1:/media/series/show/ep1.mkv\"]');");
        $this->db->query('INSERT INTO streams_servers (stream_id, server_id) VALUES (1, 1);');

        WatchCron::cleanupMissing(array('type' => 'plex', 'directory' => '/media/series'), array());

        $this->db->query('SELECT COUNT(*) AS `count` FROM `streams` WHERE `id` = 1;');
        $this->assertSame(1, (int) $this->db->get_col());
    }

    // --- checkBouquets ---------------------------------------------------

    public function testCheckBouquetsMergesFileQueuedItemsIntoTheBouquetColumns(): void {
        $this->db->query("INSERT INTO bouquets (id, bouquet_movies, bouquet_series) VALUES (1, '[1,2]', '[]');");
        $this->stageBouquetFile(array('type' => 'movie', 'bouquet_id' => 1, 'id' => 3));

        WatchCron::checkBouquets();

        $this->db->query('SELECT `bouquet_movies` FROM `bouquets` WHERE `id` = 1;');
        $this->assertSame('[1,2,3]', $this->db->get_col());
    }

    public function testCheckBouquetsDeduplicatesAlreadyPresentIds(): void {
        $this->db->query("INSERT INTO bouquets (id, bouquet_movies, bouquet_series) VALUES (1, '[3]', '[]');");
        $this->stageBouquetFile(array('type' => 'movie', 'bouquet_id' => 1, 'id' => 3));

        WatchCron::checkBouquets();

        $this->db->query('SELECT `bouquet_movies` FROM `bouquets` WHERE `id` = 1;');
        $this->assertSame('[3]', $this->db->get_col());
    }

    public function testCheckBouquetsIgnoresNonPositiveIds(): void {
        $this->db->query("INSERT INTO bouquets (id, bouquet_movies, bouquet_series) VALUES (1, '[]', '[]');");
        $this->stageBouquetFile(array('type' => 'movie', 'bouquet_id' => 1, 'id' => 0));

        WatchCron::checkBouquets();

        $this->db->query('SELECT `bouquet_movies` FROM `bouquets` WHERE `id` = 1;');
        $this->assertSame('[]', $this->db->get_col());
    }

    public function testCheckBouquetsConsumesTheStagedFiles(): void {
        $this->db->query("INSERT INTO bouquets (id, bouquet_movies, bouquet_series) VALUES (1, '[]', '[]');");
        $rPath = $this->stageBouquetFile(array('type' => 'movie', 'bouquet_id' => 1, 'id' => 3));

        WatchCron::checkBouquets();

        $this->assertFileDoesNotExist($rPath);
    }

    /**
     * checkBouquets() glob()s the module-wide WATCH_TMP_PATH constant, so a
     * fixture has to be written there directly (not into the per-test
     * subdirectory) — tearDown() only ever cleans up $this->watchTmp, so any
     * file left behind here after an assertion failure would leak into other
     * tests; keep every write inside a single call to this helper.
     */
    private function stageBouquetFile(array $rData): string {
        $rPath = WATCH_TMP_PATH . uniqid('test_', true) . '.bouquet';
        file_put_contents($rPath, json_encode($rData));
        return $rPath;
    }

    // --- scanSettings: the cron used to read them from globals nothing set ---

    public function testScanSettingsReadTheSettingsWithTheirFallbacks(): void {
        \XcVm\Core\Config\SettingsManager::set(array('thread_count' => 6));
        $this->assertSame(array(120, 6, 25), WatchCron::scanSettings(array('scan_seconds' => '120', 'max_items' => '25')));

        \XcVm\Core\Config\SettingsManager::set(array());
        $this->assertSame(array(3600, 4, 0), WatchCron::scanSettings(array()), 'unset: hourly scans, 4 at a time, no limit');
    }

    /**
     * The `find` a local scan runs takes the folder as one argument, whatever
     * it holds. It stood between double quotes through escapeshellcmd(), which
     * leaves paired quotes alone: a folder path with two of them added
     * arguments to find (-printf here; -delete or -exec the same way).
     */
    public function testAFoldersPathIsOneArgumentOfFind(): void {
        $rDir = sys_get_temp_dir() . '/watch-find-' . bin2hex(random_bytes(4));
        mkdir($rDir . '/sub', 0775, true);
        touch($rDir . '/a.mkv');
        touch($rDir . '/sub/b.MP4');
        touch($rDir . '/c.txt');
        try {
            exec(WatchCron::findCommand($rDir, array('mkv', 'MP4')), $rFiles);
            sort($rFiles);
            $this->assertSame(array($rDir . '/a.mkv', $rDir . '/sub/b.MP4'), $rFiles);

            exec(WatchCron::findCommand($rDir . '" -name "a.mkv" -printf "INJECTED:%f\n" -o -name "zz', array('mkv')) . ' 2>/dev/null', $rInjected);
            $this->assertSame(array(), $rInjected, 'no such folder: nothing listed, nothing run');

            exec(WatchCron::findCommand($rDir, array('mkv" -o -name "c.txt')), $rOdd);
            $this->assertSame(array(), $rOdd, 'what is not an extension matches nothing');

            exec(WatchCron::findCommand($rDir, array()), $rAll);
            $this->assertContains($rDir . '/c.txt', $rAll, 'no extensions: every file');

            $rBefore = getcwd();
            chdir($rDir);
            exec(WatchCron::findCommand('-delete', array('mkv')) . ' 2>/dev/null', $rDash);
            chdir($rBefore);
            $this->assertSame(array(), $rDash);
            $this->assertFileExists($rDir . '/a.mkv', 'a path that is not absolute is never an option of find');
        } finally {
            exec('rm -rf ' . escapeshellarg($rDir));
        }
    }
}

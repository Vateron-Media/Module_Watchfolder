<?php

use PHPUnit\Framework\TestCase;
use XcVm\Core\Container\ServiceContainer;
use XcVm\Domain\Vod\Import\VodImportLog;
use XcVm\Core\Events\Vod\VodImportResultEvent;
use XcVm\Module\Watchfolder\WatchService;
use XcVm\Module\Watchfolder\WatchfolderModule;
use XcVm\Tests\Support\InstallSchema;

final class WatchImportLogMigrationTest extends TestCase {
    private TestDb $db;

    protected function setUp(): void {
        $this->db = new TestDb();
        $this->db->exec(InstallSchema::table('vod_import_logs'));
        WatchService::setDb($this->db);
        VodImportLog::setDb($this->db);
    }

    private function legacyTable(): void {
        $this->db->exec('CREATE TABLE watch_logs (id INT PRIMARY KEY AUTO_INCREMENT, type INTEGER, server_id INTEGER, filename TEXT, title TEXT, status INTEGER, stream_id INTEGER, dateadded TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP);');
    }

    private function migrate(): void {
        (new WatchfolderModule())->getMigrations()['1.2.0'](ServiceContainer::getInstance());
    }

    public function testUpgradeDecodesPathsAndPreservesHistoryWithoutOverwritingCoreResults(): void {
        $this->legacyTable();
        $rFile = "/media/Tom & Jerry's <cut> &amp;.mkv";
        $this->db->query('INSERT INTO watch_logs (type, server_id, filename, title, status, stream_id, dateadded) VALUES (1, 2, ?, ?, 7, 42, ?), (1, 1, ?, NULL, 4, 0, ?), (2, 2, ?, NULL, 4, 0, ?);',
            htmlspecialchars($rFile, ENT_QUOTES, 'UTF-8'), 'Tom & Jerry', '2026-01-02 03:04:05',
            htmlspecialchars($rFile, ENT_QUOTES, 'UTF-8'), '2026-01-02 03:04:05',
            htmlspecialchars($rFile, ENT_QUOTES, 'UTF-8'), '2026-01-02 03:04:05');
        $rPayload = ['type' => 'movie', 'file' => $rFile, 'title' => 'Existing result'];
        VodImportLog::record(new VodImportResultEvent(1, 2, $rFile, VodImportResultEvent::STATUS_NO_MATCH, 0, 'Existing result'), $rPayload);

        $this->migrate();
        $this->migrate();

        $rRows = $this->db->pdo->query('SELECT * FROM vod_import_logs ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(3, $rRows);
        $this->assertSame('Existing result', $rRows[0]['title']);
        $this->assertSame($rPayload, json_decode($rRows[0]['payload'], true));
        $this->assertSame(4, $rRows[0]['status']);
        $this->assertSame(array_fill(0, 3, $rFile), array_column($rRows, 'filename'));
        $this->assertSame('2026-01-02 03:04:05', $rRows[1]['dateadded']);
        $this->assertNull($rRows[1]['payload']);
        $this->assertFalse(VodImportLog::retry($rRows[1]['id'], 'A corrected title', 2));
        $this->assertSame(3, (int) $this->db->pdo->query('SELECT COUNT(*) FROM watch_logs')->fetchColumn());
    }

    public function testUpgradeCopiesEveryBatchAndKeepsTheNewestLegacyDuplicate(): void {
        $this->legacyTable();
        for ($rID = 1; $rID <= 501; $rID++) {
            $this->db->query('INSERT INTO watch_logs (id, type, server_id, filename, title, status, stream_id) VALUES (?, 1, 2, ?, NULL, 4, 0);', $rID, '/media/' . $rID . '.mkv');
        }
        $this->db->query("INSERT INTO watch_logs (type, server_id, filename, title, status, stream_id) VALUES (1, 2, '/media/1.mkv', 'Newer result', 1, 42);");

        $this->migrate();

        $this->assertSame(501, (int) $this->db->pdo->query('SELECT COUNT(*) FROM vod_import_logs')->fetchColumn());
        $this->assertSame(['Newer result', 1, 42], array_values($this->db->pdo->query("SELECT title, status, stream_id FROM vod_import_logs WHERE filename = '/media/1.mkv'")->fetch(PDO::FETCH_ASSOC)));
    }

    public function testFreshInstallDoesNotCreateALegacyLogAndUninstallKeepsTheCoreLog(): void {
        $this->db->exec((string) file_get_contents(dirname(__DIR__, 2) . '/database.sql'));
        $this->db->exec(InstallSchema::table('settings'));
        (new WatchfolderModule())->install();
        $this->assertSame(0, (int) $this->db->pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'watch_logs'")->fetchColumn());
        VodImportLog::record(new VodImportResultEvent(1, 1, '/media/movie.mkv', VodImportResultEvent::STATUS_IMPORTED, 42));

        $this->db->exec((string) file_get_contents(dirname(__DIR__, 2) . '/database_drop.sql'));

        $this->assertSame(1, (int) $this->db->pdo->query('SELECT COUNT(*) FROM vod_import_logs')->fetchColumn());
    }

    public function testMigrationFailsIfTheCoreLogIsMissingAndLeavesTheArchiveIntact(): void {
        $this->legacyTable();
        $this->db->exec('DROP TABLE vod_import_logs;');
        $this->db->query("INSERT INTO watch_logs (type, server_id, filename, status, stream_id) VALUES (1, 1, '/movie.mkv', 4, 0);");
        try {
            $this->migrate();
            $this->fail('A failed copy must stop the module update');
        } catch (PDOException $rError) {
            $this->assertStringContainsString('vod_import_logs', $rError->getMessage());
        }
        $this->assertSame(1, (int) $this->db->pdo->query('SELECT COUNT(*) FROM watch_logs')->fetchColumn());
    }
}

<?php

use PHPUnit\Framework\TestCase;
use XcVm\Core\Cluster\NodeRpc;
use XcVm\Module\Watchfolder\{WatchService, WatchCron, RelinkCommand};
use XcVm\Domain\Vod\Files\FileRelinker;
use XcVm\Domain\Vod\Metadata\MetadataResolver;
use XcVm\Domain\Vod\Subtitles\SubtitleDownloader;
use XcVm\Tests\Support\InstallSchema;
use XcVm\Domain\Vod\Import\VodImportLog;

final class WatchExtensionsTest extends TestCase {
    public function testLanguageAndOverridesAndSidecars(): void {
        $this->assertSame('South Wind', MetadataResolver::titleOverride('Južni.Vetar', ['title_overrides' => 'Juzni Vetar = South Wind']));
        $this->assertSame('ru', WatchCron::resolveFolderLanguage(['category_id' => 3, 'category_languages' => '{"3":"ru"}', 'language' => 'en'], ['tmdb_language' => 'fr']));
        $rSubs = SubtitleDownloader::matchSidecars('/media/Film.mkv', array_flip(['/media/Film.en.srt', '/media/Film.ru.ass', '/media/Film.srt']), 2);
        $this->assertCount(3, $rSubs['files']);
        $this->assertSame(2, $rSubs['location']);
        $this->assertNull(MetadataResolver::pick([['id' => 'tt1234567', 'title' => 'Different Show', 'kind' => 'tvSeries', 'year' => 2020]], 'Juzni Vetar', 'series', null));
        $this->assertSame('tt1234567', MetadataResolver::pick([['id' => 'tt1234567', 'title' => 'Južni Vetar', 'kind' => 'tvSeries', 'year' => 2020]], 'Juzni Vetar', 'series', null));
    }

    public function testUpgradeFromCurrentVersionCreatesNewFieldsAndSettings(): void {
        $db = new TestDb();
        $db->exec('CREATE TABLE watch_folders (id INT PRIMARY KEY, language VARCHAR(32));');
        $db->exec("INSERT INTO watch_folders VALUES (7, 'ru');");
        $db->exec((string) file_get_contents(dirname(__DIR__, 2) . '/migrations/1.4.0.sql'));
        $db->exec((string) file_get_contents(dirname(__DIR__, 2) . '/migrations/1.4.0.sql'));
        $this->assertSame('ru', $db->pdo->query('SELECT language FROM watch_folders WHERE id = 7')->fetchColumn());
        $this->assertSame(0, (int) $db->pdo->query('SELECT download_subtitles FROM watch_folders WHERE id = 7')->fetchColumn());
    }

    public function testSavedFolderOptionsReachCoreWithCategoryPriority(): void {
        $db = new TestDb();
        $db->exec((string) file_get_contents(dirname(__DIR__, 2) . '/database.sql'));
        WatchService::setDb($db);
        $previous = $GLOBALS['db'] ?? null;
        $GLOBALS['db'] = $db;
        try {
            $input = ['server_id' => 1, 'selected_path' => '/media', 'folder_type' => 'series',
                'language' => 'pt_br', 'category_id_series' => 7, 'category_language_series' => 'RU',
                'metadata_source' => 'imdb', 'subtitle_languages' => ['RU', 'ru', 'pt_br', 'invalid'],
                'subtitle_providers' => ['subdl', 'unknown', 'SUBDL'], 'download_subtitles' => '1'];
            $result = WatchService::apiSaveFolder($input);
            $this->assertSame(STATUS_SUCCESS, $result['status']);
            $row = $result['data'];
            $this->assertSame('pt-BR', $row['language']);
            $file = '/media/Show.S01E02.mkv';
            $item = WatchCron::importItems($row, 1, [$file], [$file => 100], [], [], [], [], 0, 200)[0];
            $this->assertSame('ru', $item['language']);
            $this->assertSame('imdb', $item['metadata_source']);
            $this->assertSame(['ru', 'pt-BR'], json_decode($item['subtitle_languages'], true));
            $this->assertSame(['subdl'], json_decode($item['subtitle_providers'], true));
            $this->assertSame(1, $item['download_subtitles']);
            $input['download_subtitles'] = '0';
            $input['category_language_series'] = '';
            $edited = WatchService::apiSaveFolder($input, (int) $row['id']);
            $this->assertSame(STATUS_SUCCESS, $edited['status']);
            $this->assertSame(0, (int) $edited['data']['download_subtitles']);
            $this->assertSame('pt-BR', WatchCron::resolveFolderLanguage($edited['data']));
        } finally {
            $GLOBALS['db'] = $previous;
        }
    }

    private function relinkDb(): TestDb {
        $db = new TestDb();
        $db->exec(InstallSchema::table('streams'));
        $db->exec(InstallSchema::table('streams_servers'));
        $db->exec(InstallSchema::table('vod_import_logs'));
        $db->exec((string) file_get_contents(dirname(__DIR__, 2) . '/database.sql'));
        WatchService::setDb($db);
        FileRelinker::setDb($db);
        RelinkCommand::setDb($db);
        VodImportLog::setDb($db);
        return $db;
    }

    public function testRemoteRelinkUsesAllPagesAndLeavesSharedOrAmbiguousFilesAlone(): void {
        $db = $this->relinkDb();
        $db->exec("INSERT INTO watch_folders (id, type, directory, server_id, auto_encode) VALUES (3, 'series', '/tv', 2, 0);");
        $original = [
            1 => ['s:2:/tv/Show S01E01.mkv'],
            2 => ['s:2:/tv/Show S01E02.mkv'],
            3 => ['s:1:/other.mkv', 's:2:/tv/Show.S01E02.mkv'],
            4 => ['s:2:/tv/Show S01E03.mkv'],
            5 => ['s:2:/tv/Show_S01E03.mkv'],
        ];
        foreach ($original as $id => $sources) {
            $db->query('INSERT INTO streams (id, type, stream_source) VALUES (?, 5, ?);', $id, json_encode($sources));
        }
        $db->query('UPDATE streams SET movie_subtitles = ? WHERE id = 1;', json_encode(['files' => ['/tv/Show S01E01.ru.srt'], 'location' => 2]));
        NodeRpc::useTransport(static function ($kind, $servers, $request) {
            return json_encode(isset($request['after'])
                ? ['files' => ['/tv/Show.S01E01.ru.srt' => 10, '/tv/Show.S01E02.mkv' => 10, '/tv/Show.S01E03.mkv' => 10]]
                : ['files' => ['/tv/Show.S01E01.mkv' => 10], 'next' => '/tv/Show.S01E01.mkv']);
        });
        ob_start();
        try {
            $this->assertSame(0, (new RelinkCommand())->execute(['3', '--apply']));
        } finally {
            ob_end_clean();
            NodeRpc::useTransport(null);
        }
        $original[1] = ['s:2:/tv/Show.S01E01.mkv'];
        foreach ($db->pdo->query('SELECT * FROM streams') as $row) {
            $this->assertSame($original[$row['id']], json_decode($row['stream_source'], true));
        }
        $this->assertSame(['/tv/Show.S01E01.ru.srt'], json_decode($db->pdo->query('SELECT movie_subtitles FROM streams WHERE id = 1')->fetchColumn(), true)['files']);
        $this->assertSame(1, (int) $db->pdo->query('SELECT COUNT(*) FROM vod_import_logs')->fetchColumn());
    }

    public function testRelinkDryRunDoesNotWriteAndApplyUpdatesSourceAndContainer(): void {
        $db = $this->relinkDb();
        $rDir = sys_get_temp_dir() . '/watch-relink-' . bin2hex(random_bytes(5));
        mkdir($rDir);
        file_put_contents($rDir . '/Film.2024.mkv', 'fixture');
        $rOld = json_encode(['s:1:' . $rDir . '/Film 2024.mkv']);
        $selected = ['files' => [$rDir . '/Film 2024.ru.srt', '/manual/other.ass', $rDir . '/Film 2024.en.srt'],
            'names' => ['Russian', 'Custom', 'Original'], 'charset' => ['WINDOWS-1251', 'UTF-8', 'UTF-8'], 'location' => 1];
        foreach (['Film.2024.ru.srt', 'Film 2024.en.srt', 'Film.2024.en.srt'] as $name) {
            file_put_contents($rDir . '/' . $name, 'fixture');
        }
        $db->query('INSERT INTO streams (id, type, stream_source, movie_subtitles) VALUES (9, 2, ?, ?);', $rOld, json_encode($selected));
        $db->query('INSERT INTO watch_folders (id, type, directory, server_id, auto_encode, target_container) VALUES (3, ?, ?, 1, 0, ?);', 'movie', $rDir, 'auto');
        try {
            ob_start();
            try { $this->assertSame(0, (new RelinkCommand())->execute(['3'])); } finally { ob_end_clean(); }
            $this->assertSame($selected, json_decode($db->pdo->query('SELECT movie_subtitles FROM streams WHERE id = 9')->fetchColumn(), true));
            $this->assertSame($rOld, $db->pdo->query('SELECT stream_source FROM streams WHERE id = 9')->fetchColumn());
            ob_start();
            try { $this->assertSame(0, (new RelinkCommand())->execute(['3', '--apply'])); } finally { ob_end_clean(); }
            $this->assertSame(['s:1:' . $rDir . '/Film.2024.mkv'], json_decode($db->pdo->query('SELECT stream_source FROM streams WHERE id = 9')->fetchColumn(), true));
            $selected['files'][0] = $rDir . '/Film.2024.ru.srt';
            $this->assertSame($selected, json_decode($db->pdo->query('SELECT movie_subtitles FROM streams WHERE id = 9')->fetchColumn(), true));
            $this->assertSame('mkv', $db->pdo->query('SELECT target_container FROM streams WHERE id = 9')->fetchColumn());
            $this->assertSame(6, (int) $db->pdo->query('SELECT status FROM vod_import_logs')->fetchColumn());
            $this->assertFalse(FileRelinker::relink(9, 1, '/outside/file.mkv', ['directory' => $rDir]));
        } finally { foreach (glob($rDir . '/*') as $path) unlink($path); rmdir($rDir); }
    }

    public function testAnOldPanelCannotSilentlyInstallTheNewFolderOptions(): void {
        $db = new TestDb();
        WatchService::setDb($db);
        $db->exec('CREATE TABLE settings (id INT);');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('migration 112');
        WatchService::migrateImportSettings();
    }

    public function testLegacyCredentialsMigrateWithoutReplacingCoreValues(): void {
        $db = new TestDb();
        $db->exec(InstallSchema::table('settings'));
        $db->exec("INSERT INTO settings (id, vod_subdl_api_key) VALUES (1, 'configured-core-key');");
        $db->exec("CREATE TABLE watch_settings (setting_key VARCHAR(128), setting_value TEXT); INSERT INTO watch_settings VALUES ('subdl_api_key', 'legacy-key'), ('title_overrides', 'A = B');");
        WatchService::setDb($db);
        $db->beginTransaction();
        WatchService::migrateImportSettings();
        $this->assertTrue($db->isInTransaction(), 'The migration must leave the outer transaction open');
        $db->rollback();
        $this->assertNull($db->pdo->query('SELECT vod_title_overrides FROM settings')->fetchColumn());
        WatchService::migrateImportSettings();
        WatchService::migrateImportSettings();
        $row = $db->pdo->query('SELECT * FROM settings')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('configured-core-key', $row['vod_subdl_api_key']);
        $this->assertSame('A = B', $row['vod_title_overrides']);
        $this->assertSame(2, (int) $db->pdo->query('SELECT COUNT(*) FROM watch_settings')->fetchColumn());
    }
}

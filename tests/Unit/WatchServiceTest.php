<?php

use XcVm\Module\Watchfolder\WatchService;
use PHPUnit\Framework\TestCase;

/**
 * DB-touching WatchService methods, driven against TestDb (in-memory SQLite)
 * via the setDb() seam from the DatabaseAware trait — the same pattern
 * XC_VM's own BouquetServiceTest uses.
 */
final class WatchServiceTest extends TestCase {

    private TestDb $db;

    protected function setUp(): void {
        $this->db = new TestDb();
        $this->db->exec(
            'CREATE TABLE watch_folders (id INT PRIMARY KEY AUTO_INCREMENT, bouquets TEXT, fb_bouquets TEXT);'
        );
        WatchService::setDb($this->db);
    }

    public function testEditWatchSettingsSavesOnlyTheScanSettings(): void {
        $this->db->exec('CREATE TABLE settings (percentage_match INTEGER, scan_seconds INTEGER, thread_count INTEGER, max_items INTEGER);');
        $this->db->query('INSERT INTO settings (percentage_match, scan_seconds, thread_count, max_items) VALUES (80, 0, 4, 0);');

        $rResult = WatchService::editWatchSettings(array('scan_seconds' => '60', 'thread_count' => '2', 'max_items' => '10', 'percentage_match' => '10'));

        $this->assertSame(STATUS_SUCCESS, $rResult['status']);
        $this->db->query('SELECT * FROM settings;');
        $this->assertSame(array(80, 60, 4, 10), array_map('intval', array_values($this->db->get_row())));
    }

    // --- Admin API actions (registered from WatchfolderModule::boot()) -------------

    public function testBootRegistersTheFolderActionsOfTheAdminApi(): void {
        \XcVm\Core\Module\AdminApiRegistry::reset();
        (new \XcVm\Module\Watchfolder\WatchfolderModule())->boot(\XcVm\Core\Container\ServiceContainer::getInstance());

        foreach (array('get_watch_folders', 'get_watch_folder', 'create_watch_folder', 'edit_watch_folder', 'delete_watch_folder', 'reload_watch_folder') as $rAction) {
            $this->assertNotNull(\XcVm\Core\Module\AdminApiRegistry::get($rAction), $rAction);
        }
        \XcVm\Core\Module\AdminApiRegistry::reset();
    }

    public function testApiGetAndDeleteFolder(): void {
        $this->db->query('INSERT INTO watch_folders (id, bouquets, fb_bouquets) VALUES (3, ?, ?);', '[]', '[]');

        $this->assertSame(3, (int) WatchService::apiGetFolder(3)['data']['id']);
        $this->assertSame(array('status' => STATUS_FAILURE), WatchService::apiGetFolder(4));
        $this->assertSame(array('status' => STATUS_FAILURE), WatchService::apiSaveFolder(array(), 4), 'editing a missing folder');
        $this->assertSame(array('status' => STATUS_SUCCESS), WatchService::apiDeleteFolder(3));
        $this->assertSame(array('status' => STATUS_FAILURE), WatchService::apiDeleteFolder(3));
    }

    public function testImportLogLinksUseCorePermissionsAndLegacyLogActionsAreGone(): void {
        $rGlobals = array($GLOBALS['db'] ?? null, $GLOBALS['rUserInfo'] ?? null, $GLOBALS['rPermissions'] ?? null);
        $rModule = new \XcVm\Module\Watchfolder\WatchfolderModule();
        $GLOBALS['db'] = $this->db;
        $GLOBALS['rUserInfo'] = array('id' => 2, 'member_group_id' => 2);
        try {
            foreach (array('import_movies', 'import_episodes') as $rPermission) {
                $GLOBALS['rPermissions'] = array('is_admin' => 1, 'advanced' => array($rPermission));
                \XcVm\Core\Module\TopbarRegistry::reset();
                $rModule->registerTopbar(new \XcVm\Core\Module\TopbarRegistry());
                foreach (array('watch', 'settings_watch') as $rPage) {
                    $this->assertSame(array('vod_import_logs', $rPermission, null), \XcVm\Core\Module\TopbarRegistry::forPage($rPage)['VOD Import Logs']);
                }
            }
            $rRouter = new \XcVm\Core\Http\Router();
            $rModule->registerRoutes($rRouter);
            $this->assertFalse($rRouter->dispatchApi('watch_output'));
            $this->assertFalse($rRouter->dispatchApi('watch_clear_logs'));
        } finally {
            list($GLOBALS['db'], $GLOBALS['rUserInfo'], $GLOBALS['rPermissions']) = $rGlobals;
            \XcVm\Core\Module\TopbarRegistry::reset();
        }
    }
}

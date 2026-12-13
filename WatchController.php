<?php

namespace XcVm\Module\Watchfolder;

use XcVm\Core\Http\RequestManager;
use XcVm\Core\Http\Response;
use XcVm\Core\Reference\LocaleReference;
use XcVm\Domain\Vod\Import\VodImportOptions;
use XcVm\Core\Localization\Translator;
use XcVm\Core\Util\AdminHelpers;
use XcVm\Core\Util\LayoutRenderer;
use XcVm\Domain\Bouquet\BouquetService;
use XcVm\Infrastructure\Database\DatabaseFactory;

/**
 * Watch Module Controller
 *
 * Handles all routes of the Watch module:
 * - Watch Folder list (index)
 * - Add/edit (add)
 * - Watch settings (settings)
 * - Legacy log URL (redirect to core)
 * - API: enable/disable/kill/folder actions
 *
 * @see WatchService
 * @see WatchfolderModule
 *
 * @package XC_VM_Module_Watch
 * @author  Divarion_D <https://github.com/Divarion-D>
 * @copyright 2025-2026 Vateron Media
 * @link    https://github.com/Vateron-Media/XC_VM
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */

class WatchController {

    /**
     * Path to the module's views directory
     * @var string
     */
    protected $viewsPath;


    public function __construct() {
        $this->viewsPath = __DIR__ . '/views';
    }

    // ───────────────────────────────────────────────────────────
    //  Pages (GET)
    // ───────────────────────────────────────────────────────────

    public function index() {
        global $rMobile, $rSettings, $rServers;
        $_TITLE = 'Watch Folder';

        LayoutRenderer::renderHeader('admin', ['_TITLE' => $_TITLE]);
        include $this->viewsPath . '/watch.php';
        LayoutRenderer::renderFooter('admin');
        include $this->viewsPath . '/watch_scripts.php';
    }

    public function add() {
        global $rMobile, $rSettings, $rPermissions;
        // No global $language on the web path: a null one fatals mid-page.
        $language = Translator::class;

        if (isset(RequestManager::getAll()['id'])) {
            $rFolder = WatchService::getWatchFolder(RequestManager::getAll()['id']);
            if (!$rFolder) {
                AdminHelpers::goHome();
            }
        }

        $rSelectableLanguages = LocaleReference::tmdbLanguages();
        unset($rSelectableLanguages['']);
        asort($rSelectableLanguages, SORT_NATURAL | SORT_FLAG_CASE);
        $rMetadataSources = VodImportOptions::METADATA_SOURCES;
        $rSubtitleProviders = VodImportOptions::PROVIDERS;
        $rBouquets = BouquetService::getAllSimple();
        $_TITLE = isset($rFolder) ? 'Edit Folder' : 'Add Folder';

        LayoutRenderer::renderHeader('admin', ['_TITLE' => $_TITLE]);
        include $this->viewsPath . '/watch_add.php';
        LayoutRenderer::renderFooter('admin');
        include $this->viewsPath . '/watch_add_scripts.php';
    }

    public function settings() {
        global $rMobile, $rSettings;
        $db = DatabaseFactory::get();
        $rBouquets = BouquetService::getAllSimple();
        $_TITLE = 'Watch Settings';

        LayoutRenderer::renderHeader('admin', ['_TITLE' => $_TITLE]);
        include $this->viewsPath . '/settings_watch.php';
        LayoutRenderer::renderFooter('admin');
        include $this->viewsPath . '/settings_watch_scripts.php';
    }

    public function output() {
        Response::redirect('vod_import_logs');
    }

    // ───────────────────────────────────────────────────────────
    //  API actions (JSON)
    // ───────────────────────────────────────────────────────────

    /** action=settings_watch_save — save the Watch Settings form (POST only). */
    public function apiSaveSettings() {
        self::postOnly();
        self::reply(WatchService::editWatchSettings(RequestManager::getAll()), 'settings_watch');
    }

    /** action=watch_folder_save — add or edit a folder (POST only). */
    public function apiSaveFolder() {
        self::postOnly();
        self::reply(WatchService::processWatchFolder(RequestManager::getAll()), 'watch');
    }

    /**
     * State changes never run from a GET (a CSRF via <img src>): answer 405,
     * as core's post.php does.
     */
    private static function postOnly() {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            echo json_encode(['result' => false, 'status' => 0, 'error' => 'Method Not Allowed']);
            exit();
        }
    }

    /** The JSON the forms expect: redirect to $rPage on success, else the error. */
    private static function reply(array $rReturn, string $rPage) {
        if ($rReturn['status'] == STATUS_SUCCESS) {
            echo json_encode(['result' => true, 'location' => $rPage . '?status=' . intval($rReturn['status']), 'status' => $rReturn['status']]);
        } else {
            echo json_encode(['result' => false, 'data' => $rReturn['data'] ?? null, 'status' => $rReturn['status']]);
        }
        exit();
    }

    public function apiEnable() {
        WatchService::enableWatch();
        echo json_encode(['result' => true]);
        exit();
    }

    public function apiDisable() {
        WatchService::disableWatch();
        echo json_encode(['result' => true]);
        exit();
    }

    public function apiKill() {
        WatchService::killWatch();
        echo json_encode(['result' => true]);
        exit();
    }

    public function apiFolder() {
        $rSub = RequestManager::getAll()['sub'] ?? '';
        $rFolderID = RequestManager::getAll()['folder_id'] ?? 0;

        if ($rSub === 'delete') {
            WatchService::deleteWatchFolder($rFolderID);
            echo json_encode(['result' => true]);
            exit();
        }

        if ($rSub === 'force') {
            $rFolder = WatchService::getWatchFolder($rFolderID);
            if ($rFolder) {
                WatchService::forceWatch($rFolder['server_id'], $rFolder['id']);
                echo json_encode(['result' => true]);
                exit();
            }
        }

        echo json_encode(['result' => false]);
        exit();
    }
}

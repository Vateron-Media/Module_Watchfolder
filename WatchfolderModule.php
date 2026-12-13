<?php

namespace XcVm\Module\Watchfolder;

use XcVm\Cli\CommandRegistry;
use XcVm\Core\Auth\Authorization;
use XcVm\Core\Events\Bouquet\BouquetDeletedEvent;
use XcVm\Core\Events\ListensTo;
use XcVm\Core\Events\Migration\LegacyTableMigrationEvent;
use XcVm\Core\Events\Stream\CategoryDeletedEvent;
use XcVm\Core\Events\Stream\TranscodeProfileDeletedEvent;
use XcVm\Core\Container\ServiceContainer;
use XcVm\Core\Http\Router;
use XcVm\Core\Module\AdminApiRegistry;
use XcVm\Core\Module\BaseModule;
use XcVm\Core\Module\NavbarItem;
use XcVm\Core\Module\NavbarRegistry;
use XcVm\Core\Module\PermissionRegistry;
use XcVm\Core\Module\TopbarRegistry;

/**
 * Watch Module
 *
 * Watch Folder module: scans folders and hands each new file to
 * core's `vod_import_item`, which owns the import log. Registers routes, API actions,
 * the `cron:watch` job and event listeners.
 *
 * ──────────────────────────────────────────────────────────────────
 * What it includes:
 * ──────────────────────────────────────────────────────────────────
 *
 *   Services:
 *     - WatchService    — Watch Folder CRUD, settings, enable/disable/kill
 *
 *   Controller:
 *     - WatchController — HTTP request and API handling
 *
 *   Pages:
 *     - watch          — folder list
 *     - watch/add      — add/edit
 *     - watch/output   — legacy redirect to core VOD Import Logs
 *     - settings/watch — watch settings (settings_watch)
 *
 *   API actions:
 *     - settings_watch_save / watch_folder_save — the two forms (POST only)
 *     - enable_watch   — enable all folders
 *     - disable_watch  — disable all folders
 *     - kill_watch     — kill processes
 *     - folder         — delete/run a folder
 *
 * @see WatchService
 * @see WatchController
 *
 * @package XC_VM_Module_Watch
 * @author  Divarion_D <https://github.com/Divarion-D>
 * @copyright 2025-2026 Vateron Media
 * @link    https://github.com/Vateron-Media/XC_VM
 * @license AGPL-3.0 https://www.gnu.org/licenses/agpl-3.0.html
 */

class WatchfolderModule extends BaseModule {

    public function getName(): string {
        return 'watchfolder';
    }

    public function getVersion(): string {
        return '1.4.0';
    }

    /**
     * Clean up watch folders when a bouquet is deleted (core fires the event).
     */
    #[ListensTo(BouquetDeletedEvent::class)]
    public function onBouquetDeleted(BouquetDeletedEvent $rEvent): void {
        WatchService::handleBouquetDeleted($rEvent->bouquetId);
    }

    /** Folders stop naming a deleted category (core no longer writes watch_folders). */
    #[ListensTo(CategoryDeletedEvent::class)]
    public function onCategoryDeleted(CategoryDeletedEvent $rEvent): void {
        WatchService::handleCategoryDeleted($rEvent->categoryId);
    }

    /** Folders stop using a deleted transcoding profile (core no longer writes watch_folders). */
    #[ListensTo(TranscodeProfileDeletedEvent::class)]
    public function onTranscodeProfileDeleted(TranscodeProfileDeletedEvent $rEvent): void {
        WatchService::handleTranscodeProfileDeleted($rEvent->profileId);
    }

    /**
     * The migration of a restored backup hands over the backup's watch_folders
     * (core no longer writes this module's tables). `copied` stays null when
     * none were taken, so core keeps the file.
     */
    #[ListensTo(LegacyTableMigrationEvent::class)]
    public function onLegacyTableMigration(LegacyTableMigrationEvent $rEvent): void {
        if ($rEvent->table === 'watch_folders') {
            $rEvent->copied = WatchService::migrateLegacy($rEvent->rows(), $rEvent->format);
        }
    }

    /**
     * Installed after a backup was migrated without it: take this module's
     * folders from the file the migration saved them to (Modules/migration/),
     * then remove it. A core without the event has nothing to hand over; a
     * file that cannot be loaded, or folders not taken, stay for the admin
     * and do not fail the install.
     */
    public function install(): void {
        WatchService::migrateImportLogs();
        WatchService::migrateImportSettings();
        if (!class_exists(LegacyTableMigrationEvent::class)) {
            return;
        }
        try {
            $rBackup = LegacyTableMigrationEvent::fromBackup('watch_folders');
        } catch (\RuntimeException $e) {
            error_log('watchfolder: ' . $e->getMessage());
            return;
        }
        if ($rBackup !== null && WatchService::migrateLegacy($rBackup->rows(), $rBackup->format) !== null) {
            $rBackup->discard();
        }
    }

    public function getMigrations(): array {
        return ['1.2.0' => static fn() => WatchService::migrateImportLogs(), '1.4.0' => static fn() => WatchService::migrateImportSettings()];
    }

    /**
     * The module's Admin REST API actions (core no longer has a case for them).
     */
    public function boot(ServiceContainer $container): void {
        AdminApiRegistry::add('get_watch_folders', static fn(array $rData): array => array('status' => STATUS_SUCCESS, 'data' => WatchService::getWatchFolders()), 'rows');
        AdminApiRegistry::add('get_watch_folder', static fn(array $rData): array => WatchService::apiGetFolder((int) ($rData['id'] ?? 0)), 'row');
        AdminApiRegistry::add('create_watch_folder', static fn(array $rData): array => WatchService::apiSaveFolder($rData));
        AdminApiRegistry::add('edit_watch_folder', static fn(array $rData): array => WatchService::apiSaveFolder($rData, (int) ($rData['id'] ?? 0)));
        AdminApiRegistry::add('delete_watch_folder', static fn(array $rData): array => WatchService::apiDeleteFolder((int) ($rData['id'] ?? 0)));
        AdminApiRegistry::add('reload_watch_folder', static function (array $rData): array {
            WatchService::forceWatch($rData['server_id'] ?? SERVER_ID, $rData['id'] ?? 0);
            return array('status' => STATUS_SUCCESS);
        });
    }

    public function registerRoutes(Router $router): void {
        $router->group('watch', function (Router $r) {
            $r->get('', [WatchController::class, 'index'], [
                'permission' => ['adv', 'folder_watch'],
            ]);
            $r->get('add', [WatchController::class, 'add'], [
                'permission' => ['adv', 'folder_watch'],
            ]);
            $r->get('output', [WatchController::class, 'output'], [
                'permission' => ['adv', 'folder_watch'],
            ]);
        });

        $router->get('settings/watch', [WatchController::class, 'settings'], [
            'permission' => ['adv', 'folder_watch_settings'],
        ]);

        $router->api('settings_watch_save', [WatchController::class, 'apiSaveSettings'], [
            'permission' => ['adv', 'folder_watch_settings'],
        ]);
        $router->api('watch_folder_save', [WatchController::class, 'apiSaveFolder'], [
            'permission' => ['adv', 'folder_watch_add'],
        ]);
        $router->api('enable_watch', [WatchController::class, 'apiEnable'], [
            'permission' => ['adv', 'folder_watch_settings'],
        ]);
        $router->api('disable_watch', [WatchController::class, 'apiDisable'], [
            'permission' => ['adv', 'folder_watch_settings'],
        ]);
        $router->api('kill_watch', [WatchController::class, 'apiKill'], [
            'permission' => ['adv', 'folder_watch'],
        ]);
        $router->api('folder', [WatchController::class, 'apiFolder'], [
            'permission' => ['adv', 'folder_watch'],
        ]);
    }

    public function registerCommands(CommandRegistry $registry): void {
        $registry->register(new WatchCronJob());
        $registry->register(new RelinkCommand());
    }

    public function registerNavbar(NavbarRegistry $registry): void {
        // Profile dropdown: core registers items under the 'profile' parent
        // (CoreNavbarProvider::_profile), reserving order 100–980 for modules.
        // watch owns the divider that separates core items from the folder
        // settings group (watch + the plex dependency); orphan dividers are
        // collapsed by NavbarRegistry::collapseDividers() when hidden by perms.
        $registry->add((new NavbarItem('profile.folder_divider'))
            ->parent('profile')->makeDivider()->order(100));
        $registry->add((new NavbarItem('profile.watch_settings'))
            ->parent('profile')->url('settings_watch')
            ->label('watch_settings')->permissions(['folder_watch_settings'])->order(110));
        $registry->add((new NavbarItem('management.service_setup.watch'))
            ->parent('management.service_setup')->url('watch')
            ->label('folder_watch')->permissions(['folder_watch'])->order(60));
    }

    /**
     * Per-page topbar buttons owned by this module.
     *
     * add($page, $label, $url, $permission, $attr, $order). The module both
     * defines its OWN pages (watch, watch_add, settings_watch)
     * and injects buttons into existing CORE pages (movies, series, settings,
     * backups, cache). Core no longer hard-codes any of these.
     */
    public function registerTopbar(TopbarRegistry $registry): void {
        $rImportPermission = Authorization::check('adv', 'import_movies') ? 'import_movies' : 'import_episodes';
        // Own page: Watch Folders list.
        $registry->add('watch', 'Add Folder', 'watch_add', 'folder_watch_add', null, 10);
        $registry->add('watch', 'Settings', 'settings_watch', 'folder_watch_settings', null, 20);
        $registry->add('watch', 'VOD Import Logs', 'vod_import_logs', $rImportPermission, null, 30);
        $registry->add('watch', 'Kill Running', null, 'folder_watch_settings', 'onClick="killWatchFolder();"', 40);
        $registry->add('watch', 'Enable All', null, 'folder_watch_settings', 'onClick="enableAll();"', 50);
        $registry->add('watch', 'Disable All', null, 'folder_watch_settings', 'onClick="disableAll();"', 60);

        // Own page: add/edit a folder.
        $registry->add('watch_add', 'Manage Folders', 'watch', 'folder_watch', null, 10);

        // Own page: watch settings.
        $registry->add('settings_watch', 'Folders', 'watch', 'folder_watch', null, 10);
        $registry->add('settings_watch', 'General Settings', 'settings', 'settings', null, 20);
        $registry->add('settings_watch', 'Backup Settings', 'backups', 'database', null, 30);
        $registry->add('settings_watch', 'VOD Import Logs', 'vod_import_logs', $rImportPermission, null, 40);

        // Inject into existing core content pages.
        $registry->add('movies', 'Watch Folder', 'watch', 'folder_watch', null, 200);
        $registry->add('series', 'Watch Folder', 'watch', 'folder_watch', null, 200);

        // Inject the Watch Settings link into the core settings pages.
        $registry->add('settings', 'Watch Settings', 'settings_watch', 'folder_watch_settings', null, 200);
        $registry->add('backups', 'Watch Settings', 'settings_watch', 'folder_watch_settings', null, 200);
        $registry->add('cache', 'Watch Settings', 'settings_watch', 'folder_watch_settings', null, 200);
    }

    /**
     * Reseller sub-permission keys this module gates on (moved out of core
     * PermissionReference). Shared with the dependent plex module. Labels come
     * from the Translator as `permission_<key>` / `permission_<key>_text`.
     */
    public function registerPermissions(PermissionRegistry $registry): void {
        $registry->add('folder_watch');
        $registry->add('folder_watch_settings');
        $registry->add('folder_watch_add');
    }
}

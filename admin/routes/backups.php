<?php
declare(strict_types=1);

/**
 * Раздел «Бэкапы»: создание, скачивание, удаление архивов.
 *
 * Подключается из admin/index.php и работает в его области видимости:
 * $config, $security, $cms, $users, $user, $action, $sub, $isPost, $common
 * и остальное объявлены там.
 */

defined('FFC_ADMIN') or exit;

// ----------------------------------------------------------------
// Бэкапы (только Admin)
// ----------------------------------------------------------------

if ($action === 'backups') {
    requireRole(['admin'], $user);

    $backups = new BackupManager($config);

    if ($sub === 'create' && $isPost) {
        if (!$security->verifyCsrf($_POST['csrf'] ?? null)) {
            csrfFail();
        }
        $result = $backups->create();
        if (!isset($result['error'])) {
            activityLog('backup.created', (string)($result['file'] ?? ''));
        }
        adminRedirect($adminBase . 'backups/?' . (isset($result['error'])
            ? 'backup_err=' . urlencode(t($result['error']))
            : 'backup_ok=1'));
    }

    if ($sub === 'download') {
        if (isDemoMode()) demoDenied($adminBase . 'backups/');
        $path = $backups->path((string)($_GET['file'] ?? ''));
        if ($path === null) {
            http_response_code(404);
            exit('Backup not found.');
        }
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . basename($path) . '"');
        header('Content-Length: ' . (string)filesize($path));
        readfile($path);
        exit;
    }

    // Расписание автобэкапа (POST + CSRF). Живёт на этой же странице:
    // настройка бессмысленна в отрыве от списка архивов
    if ($sub === 'schedule' && $isPost) {
        if (!$security->verifyCsrf($_POST['csrf'] ?? null)) {
            csrfFail();
        }
        // Периодичность и «включено» — разные контролы: тумблер выключен,
        // а выбранный период остаётся в поле, чтобы при включении не выбирать заново
        $schedule = (string)($_POST['backup_schedule'] ?? 'off');
        if (empty($_POST['backup_auto']) || !isset(BackupManager::SCHEDULES[$schedule]) || $schedule === 'off') {
            $schedule = 'off';
        }
        $changes = [
            'backup_schedule' => $schedule,
            'backups_keep'    => max(0, min(100, (int)($_POST['backups_keep'] ?? BackupManager::DEFAULT_KEEP))),
        ];
        if (!DataFile::update(ROOT_DIR . '/config', fn(array $current) => array_merge($current, $changes))) {
            adminRedirect($adminBase . 'backups/?backup_err=' . urlencode(t('Не удалось записать config.json (права на запись?).')));
        }
        activityLog('settings.saved', 'backups');
        adminRedirect($adminBase . 'backups/?saved=1');
    }

    if ($sub === 'delete' && $isPost) {
        if (!$security->verifyCsrf($_POST['csrf'] ?? null)) {
            csrfFail();
        }
        if (!$backups->delete((string)($_POST['file'] ?? ''))) {
            adminRedirect($adminBase . 'backups/?backup_err=' . urlencode(t('Не удалось удалить бэкап.')));
        }
        activityLog('backup.deleted', (string)($_POST['file'] ?? ''));
        adminRedirect($adminBase . 'backups/?backup_deleted=1');
    }

    adminRender('backups', $common + [
        'title'         => t('Бэкапы'),
        'backupsList'   => isDemoMode() ? [] : $backups->all(),
        'backupsDir'    => $backups->dir(),
        'backupsSafe'   => $backups->isOutsideWebRoot(),
        'legacyArchives' => $backups->hasLegacyArchives(),
        'backupOk'      => isset($_GET['backup_ok']),
        'backupDeleted' => isset($_GET['backup_deleted']),
        'backupErr'     => (string)($_GET['backup_err'] ?? $backups->lastError()),
        'backupSaved'   => isset($_GET['saved']),
        'backupSchedule' => $backups->schedule(),
        'backupKeep'    => $backups->keep(),
        'schedules'     => array_keys(BackupManager::SCHEDULES),
    ]);
    exit;
}

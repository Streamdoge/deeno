<?php
declare(strict_types=1);

/**
 * Раздел «Журнал»: кто что делал в панели.
 *
 * Подключается из admin/index.php и работает в его области видимости:
 * $config, $security, $cms, $users, $user, $action, $sub, $isPost, $common
 * и остальное объявлены там.
 */

defined('FFC_ADMIN') or exit;

// ----------------------------------------------------------------
// Журнал действий (только Admin)
// ----------------------------------------------------------------

if ($action === 'activity') {
    requireRole(['admin'], $user);

    // В песочнице журнал закрыт по той же причине, что и настройки сайта:
    // демо-админ — это гость с улицы, а здесь видны логины и адреса остальных
    if (isDemoMode()) {
        adminErrorPage(403, t('Доступ запрещён'), t('У вас нет прав для этого действия.'));
    }

    $log = $GLOBALS['ffcActivity'] instanceof ActivityLog
        ? $GLOBALS['ffcActivity']
        : new ActivityLog($config, $user, $security->clientIp());

    // Очистка (POST + CSRF)
    if ($sub === 'clear' && $isPost) {
        if (!$security->verifyCsrf($_POST['csrf'] ?? null)) {
            csrfFail();
        }
        if (!$log->clear()) adminRedirect($adminBase . 'activity/?error=1');
        // Саму очистку записываем сразу после: журнал не должен уметь
        // бесследно исчезать по клику
        $log->record('activity.cleared');
        adminRedirect($adminBase . 'activity/?cleared=1');
    }

    $filter = [
        'user'  => (string)($_GET['user'] ?? ''),
        'group' => (string)($_GET['group'] ?? ''),
        'q'     => (string)($_GET['q'] ?? ''),
    ];
    $page   = max(1, (int)($_GET['page'] ?? 1));
    $result = $log->page(($page - 1) * ActivityLog::PER_PAGE, ActivityLog::PER_PAGE, $filter);

    adminRender('activity', $common + [
        'title'      => t('Журнал'),
        'rows'       => $result['rows'],
        'total'      => $result['total'],
        'page'       => $page,
        'perPage'    => ActivityLog::PER_PAGE,
        'logEnabled' => $log->isEnabled(),
        'logActors'  => $log->actors(),
        'fUser'      => $filter['user'],
        'fGroup'     => $filter['group'],
        'fSearch'    => $filter['q'],
        'cleared'    => isset($_GET['cleared']),
        'error'      => isset($_GET['error']),
    ]);
    exit;
}

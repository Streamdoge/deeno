<?php
declare(strict_types=1);

/**
 * Раздел «Плагины»: список, включение, настройки, установка, удаление.
 *
 * Подключается из admin/index.php и работает в его области видимости:
 * $config, $security, $cms, $users, $user, $action, $sub, $isPost, $common
 * и остальное объявлены там.
 */

defined('FFC_ADMIN') or exit;

// ----------------------------------------------------------------
// Плагины (только Admin)
// ----------------------------------------------------------------

if ($action === 'plugins') {
    requireRole(['admin'], $user);
    require_once dirname(__DIR__) . '/PluginInstaller.php';
    $pluginInstaller = new PluginInstaller();

    // Вкл/выкл (POST + CSRF). Запись в config.json сама сбросит кэш страниц.
    if ($sub === 'toggle' && $isPost) {
        if (!$security->verifyCsrf($_POST['csrf'] ?? null)) {
            csrfFail();
        }
        $name = (string)($_POST['name'] ?? '');
        $package = PluginManager::all()[$name] ?? null;
        if ($package !== null) {
            if (!$package['valid'] && !in_array($name, PluginManager::enabled($config), true)) {
                adminRedirect($adminBase . 'plugins/?error=' . urlencode(t('Некорректный манифест расширения.')));
            }
            $enabled = [];
            if (!DataFile::update(ROOT_DIR . '/config', function (array $current) use ($name, &$enabled): array {
                $enabled = array_values(array_filter((array)($current['plugins'] ?? []), 'is_string'));
                $enabled = in_array($name, $enabled, true)
                    ? array_values(array_diff($enabled, [$name]))
                    : array_merge($enabled, [$name]);
                $current['plugins'] = $enabled;
                return $current;
            })) {
                adminRedirect($adminBase . 'plugins/?error=' . urlencode(t('Не удалось сохранить настройки.')));
            }
            activityLog(in_array($name, $enabled, true) ? 'plugin.enabled' : 'plugin.disabled', $name);
        }
        adminRedirect($adminBase . 'plugins/?' . ($package !== null ? 'saved=1' : 'error=' . urlencode(t('Некорректный манифест расширения.'))));
    }

    // Установка из ZIP (POST + CSRF)
    if ($sub === 'install' && $isPost) {
        if (!$security->verifyCsrf($_POST['csrf'] ?? null)) {
            csrfFail();
        }
        $result = $pluginInstaller->install($_FILES['plugin_zip'] ?? []);
        if (!isset($result['error'])) {
            activityLog('plugin.installed', (string)($result['name'] ?? ''));
        }
        adminRedirect($adminBase . 'plugins/?' . (isset($result['error'])
            ? 'error=' . urlencode(t($result['error']))
            : 'installed=1'));
    }

    // Настройки плагина (POST + CSRF). Схема — в plugin.json, значения
    // хранятся отдельно от кода плагина (system/plugin-data.php).
    if ($sub === 'settings' && $isPost) {
        if (!$security->verifyCsrf($_POST['csrf'] ?? null)) {
            csrfFail();
        }
        $name = (string)($_POST['name'] ?? '');
        $err  = '';
        if (!PluginManager::hasSettings($name)) {
            $err = t('У этого плагина нет настроек.');
        } elseif (!PluginManager::saveSettings($name, $_POST)) {
            $err = t('Не удалось сохранить настройки плагина (права на /system/?).');
        }
        if ($err === '') {
            activityLog('plugin.settings', $name);
        }
        adminRedirect($adminBase . 'plugins/?' . ($err !== '' ? 'error=' . urlencode($err) : 'saved=1'));
    }

    // Удаление (POST + CSRF)
    if ($sub === 'delete' && $isPost) {
        if (!$security->verifyCsrf($_POST['csrf'] ?? null)) {
            csrfFail();
        }
        $name = (string)($_POST['name'] ?? '');
        if (!isset(PluginManager::all()[$name])) {
            adminRedirect($adminBase . 'plugins/?error=' . urlencode(t('Не удалось удалить плагин.')));
        }
        if (!DataFile::update(ROOT_DIR . '/config', function (array $current) use ($name): array {
            $current['plugins'] = array_values(array_diff((array)($current['plugins'] ?? []), [$name]));
            return $current;
        })) {
            adminRedirect($adminBase . 'plugins/?error=' . urlencode(t('Не удалось сохранить настройки.')));
        }
        if (!$pluginInstaller->delete($name) || !PluginManager::forget($name)) {
            adminRedirect($adminBase . 'plugins/?error=' . urlencode(t('Не удалось удалить плагин.')));
        }
        activityLog('plugin.deleted', $name);
        adminRedirect($adminBase . 'plugins/?deleted=1');
    }

    // Значения настроек для форм в модалках
    $allPlugins     = PluginManager::all();
    $pluginSettings = [];
    foreach ($allPlugins as $dir => $meta) {
        if (!empty($meta['settings'])) {
            $pluginSettings[$dir] = PluginManager::settings($dir);
        }
    }

    adminRender('plugins', $common + [
        'title'          => t('Плагины'),
        'plugins'        => $allPlugins,
        'enabled'        => PluginManager::enabled($config),
        'pluginSettings' => $pluginSettings,
        'saved'          => isset($_GET['saved']),
        'installed'      => isset($_GET['installed']),
        'deleted'        => isset($_GET['deleted']),
        'pluginsErr'     => (string)($_GET['error'] ?? ''),
    ]);
    exit;
}

<?php
declare(strict_types=1);

// Встроенный PHP-сервер придерживается ограничений на прямой доступ Apache/nginx.
if (PHP_SAPI === 'cli-server') {
    $p = rawurldecode(explode('?', $_SERVER['REQUEST_URI'] ?? '/', 2)[0]);
    $p = preg_replace('~/+~', '/', $p) ?? $p;
    $f = __DIR__ . $p;
    if (str_contains($p, "\0") || str_contains($p, '\\')
        || preg_match('~^/(?:system|users|cache|content|backups|admin/views)(?:/|$)~i', $p)
        || preg_match('~(?:^|/)[.](?!well-known(?:/|$))~i', $p)
        || preg_match('~[.](md|json|log|key|lock)$~i', $p)
        || preg_match('~^/media/.*[.](php|phtml|php[0-9]|phar|cgi|pl|py)([.]|$)~i', $p)) {
        http_response_code(403);
        exit('Forbidden');
    }
    if ($p === '/install.php' && is_file($f)) {
        return false;
    }
    if ($p !== '/' && is_file($f) && !preg_match('/[.]php$/i', $p)) {
        return false;
    }
}

define('ROOT_DIR', __DIR__);
require __DIR__ . '/system/version.php';

// Автозагрузка классов системы (нужна уже для чтения конфига)
spl_autoload_register(function (string $class): void {
    $file = ROOT_DIR . '/system/' . $class . '.php';
    if (file_exists($file)) {
        require_once $file;
    }
});

// Конфиг — guard-файл config.php (см. DataFile); config.json читается как legacy
[$config, $configPath] = DataFile::readWithLegacy(ROOT_DIR . '/config');
if ($configPath !== null && $config === null) {
    Security::preventCaching();
    http_response_code(500);
    exit('Config is damaged or unreadable. Restore it from a verified backup.');
}

// Zero-config установка: нет пользователей ИЛИ нет конфига —
// значит CMS ещё не установлена, отправляем в мастер (он создаст и то и другое).
// Абсолютный путь: относительный редирект с /admin/ увёл бы в /admin/install.php
$notInstalled = !is_array($config)
    || count(glob(ROOT_DIR . '/users/*.{php,json}', GLOB_BRACE) ?: []) === 0;
if ($notInstalled && is_file(ROOT_DIR . '/install.php')) {
    Security::preventCaching();
    $dir = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/')));
    while (basename($dir) === 'admin') { // SCRIPT_NAME может указывать в /admin/
        $dir = dirname($dir);
    }
    header('Location: ' . rtrim($dir, '/') . '/install.php');
    exit;
}
if (is_array($config) && array_key_exists('installed', $config) && $config['installed'] === false) {
    Security::preventCaching();
    http_response_code(503);
    exit('Installation is incomplete. Check the configuration and users before resuming the setup.');
}
if (!is_array($config)) {
    Security::preventCaching();
    http_response_code(500);
    die('Config not found and install.php is missing. Re-upload install.php and open it.');
}

// В production ошибки не выводятся (правило 5 ТЗ); включаются флагом debug в config.json
error_reporting(E_ALL);
ini_set('display_errors', empty($config['debug']) ? '0' : '1');

// Timezone
if (!empty($config['timezone'])) {
    date_default_timezone_set($config['timezone']);
}

// Плагины (см. PLUGINS.md)
PluginManager::loadEnabled($config);
if (PluginManager::safeMode()) {
    $config['theme'] = ThemeManager::FALLBACK_THEME;
    $config['cache_enabled'] = false;
}

// Ядро
$cache = new CacheManager($config);
$cms   = new ContentManager($config, $cache);
$theme = new ThemeManager($config);

// Роутер
$router = new Router($config, $cms, $theme, $cache);
$router->dispatch();

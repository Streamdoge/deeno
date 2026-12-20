<?php
declare(strict_types=1);

/**
 * Роутер админки.
 * Вызывается двумя путями: Apache напрямую (/admin/ — реальная папка)
 * или через главный Router (когда URL вида /admin/posts/ уходит в index.php).
 * Поэтому файл самодостаточен.
 */

if (!defined('ROOT_DIR')) {
    define('ROOT_DIR', dirname(__DIR__));
    spl_autoload_register(function (string $class): void {
        $file = ROOT_DIR . '/system/' . $class . '.php';
        if (file_exists($file)) {
            require_once $file;
        }
    });
}

define('FFC_ADMIN', true);

// Версия. Нужна явно: на Apache /admin/ — реальная папка, запрос сюда приходит
// в обход корневого index.php, и без этого «Система» на дашборде показывала «—»
require_once ROOT_DIR . '/system/version.php';

// Хелперы и иконки нужны и роутам, и вьюхам — подключаем до всего остального
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/icons.php';

// Конфиг — guard-файл config.php; config.json читается как legacy (см. DataFile)
[$config, $configPath] = DataFile::readWithLegacy(ROOT_DIR . '/config');
if ($configPath !== null && $config === null) {
    Security::preventCaching();
    http_response_code(500);
    exit('Config is damaged or unreadable. Restore it from a verified backup.');
}
$config = is_array($config) ? $config : [];

// Нет пользователей или конфига → CMS не установлена → в мастер (zero-config).
// Путь строим от корня сайта: работает и при установке в подпапку
if (is_file(ROOT_DIR . '/install.php')
    && (empty($config) || count(glob(ROOT_DIR . '/users/*.{php,json}', GLOB_BRACE) ?: []) === 0)) {
    Security::preventCaching();
    $dir = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/')));
    while (basename($dir) === 'admin') {
        $dir = dirname($dir);
    }
    header('Location: ' . rtrim($dir, '/') . '/install.php');
    exit;
}

if (array_key_exists('installed', $config) && $config['installed'] === false) {
    Security::preventCaching();
    http_response_code(503);
    exit('Installation is incomplete. Check the configuration and users before resuming the setup.');
}
if ($config === []) {
    Security::preventCaching();
    http_response_code(500);
    exit('Config not found.');
}

error_reporting(E_ALL);
ini_set('display_errors', empty($config['debug']) ? '0' : '1');
if (!empty($config['timezone'])) {
    date_default_timezone_set($config['timezone']);
}

// Плагины: слушатели post.saved / media.uploaded должны работать и в админке.
// Повторный вызов безопасен — require_once не подключит plugin.php дважды.
PluginManager::loadEnabled($config);

$security = new Security($config);
$security->startSession();
Security::preventCaching();

// Content-Security-Policy: инлайн-скрипты только с nonce
$cspNonce = base64_encode(random_bytes(16));
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'nonce-{$cspNonce}'; "
    . "style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; object-src 'none'; "
    . "base-uri 'self'; frame-ancestors 'self'; form-action 'self'");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');

$users = new UserManager();
$cache = new CacheManager($config);
$cms   = new ContentManager($config, $cache);

// Журнал действий. Актора подставляем ниже, когда известен вошедший: до входа
// писать некого, кроме неудачных попыток — их пишет routes/auth.php сам.
$GLOBALS['ffcActivity'] = new ActivityLog($config, [], $security->clientIp());


// «Запомнить меня»: сессия истекла, но кука жива — открываем новую сессию.
// Стоит до чтения профиля ниже, иначе восстановленный вход не получил бы
// свой язык и тему панели. В песочнице долгий вход выключен.
if ($security->currentUser() === null && empty($config['demo_mode'])) {
    $restored = $security->loginFromCookie($users);
    if ($restored !== null) {
        (new ActivityLog($config, $restored, $security->clientIp()))
            ->record('auth.login', '', ['remember' => '1']);
    }
}

// Сначала блокировка сессии, затем общая блокировка записи сайта.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
    && ($security->currentUser() !== null || ($_POST['do'] ?? '') === 'set')) {
    if (!SiteLock::acquire()) {
        http_response_code(503);
        exit('Site data is unavailable for writing. Try again.');
    }
    [$freshConfig] = DataFile::readWithLegacy(ROOT_DIR . '/config');
    if ($freshConfig === null) {
        http_response_code(500);
        exit('Config is damaged or unreadable.');
    }
    $config = $freshConfig;
    $security->refreshUser();
}


$currentUser = $security->currentUser();
$adminLang   = (string)($_SESSION['admin_lang'] ?? '');
$adminTheme  = 'light';
if (!empty($config['demo_mode'])) {
    $adminLang = $currentUser !== null && in_array($adminLang, ['ru', 'en'], true) ? $adminLang : 'en';
    if ($currentUser !== null && in_array($_SESSION['admin_theme'] ?? '', ['light', 'dark'], true)) {
        $adminTheme = $_SESSION['admin_theme'];
    }
} elseif ($currentUser !== null) {
    // Личные настройки панели живут в профиле (Настройки → «Панель управления»)
    $profile = (new UserManager())->find((string)($currentUser['username'] ?? ''));
    if ($adminLang === '' && in_array((string)($profile['language'] ?? ''), ['ru', 'en'], true)) {
        $adminLang = (string)$profile['language'];
    }
    if (in_array((string)($profile['admin_theme'] ?? ''), ['light', 'dark'], true)) {
        $adminTheme = (string)$profile['admin_theme'];
    }
}
if ($adminLang === '') {
    $adminLang = $currentUser !== null
        ? (string)($config['language'] ?? 'ru')
        : detectAdminLang($config);
}
$GLOBALS['ffcLang'] = new Lang($adminLang);

$adminPath = (string)($config['admin_path'] ?? 'admin');
$adminBase = '/' . $adminPath . '/';

// Контекст для adminErrorPage: при ЧПУ этот файл подключается внутри метода
// Router, поэтому «глобальные» переменные не видны через global — кладём явно
$GLOBALS['ffcAdminBase'] = $adminBase;
$GLOBALS['ffcCspNonce']  = $cspNonce;
$GLOBALS['ffcSiteTitle'] = (string)($config['site_title'] ?? 'deeno');
// Демо-режим (публичная песочница demo.deeno.tech): флаг только в конфиге, в UI
// его нет. При ЧПУ этот файл подключается внутри метода Router, поэтому top-level
// $config не виден функциям через global — кладём флаг явно, как ffcAdminBase.
$GLOBALS['ffcDemoMode'] = !empty($config['demo_mode']);

// ----------------------------------------------------------------
// Разбор URL: /admin/<action>/<sub>/
// ----------------------------------------------------------------
$uriPath  = (string)(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
$segments = array_values(array_filter(explode('/', trim($uriPath, '/')), fn($s) => $s !== ''));
if (($segments[0] ?? '') === $adminPath) {
    array_shift($segments);
}
$action = $segments[0] ?? 'dashboard';
$sub    = $segments[1] ?? '';
if ($action === 'index.php' || $action === '') {
    $action = 'dashboard';
}

$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$user   = $security->currentUser();

// ----------------------------------------------------------------
// Экраны до входа
// ----------------------------------------------------------------
require __DIR__ . '/routes/auth.php';


// Сюда доходят только авторизованные (страховка)
if ($user === null) {
    adminRedirect($adminBase);
}

// Теперь известно, кто действует — записи журнала получат автора
$GLOBALS['ffcActivity'] = new ActivityLog($config, $user, $security->clientIp());

// Миграции данных после обновления кода. Выполняются молча при первом входе;
// в конфиг пишется current_build, поэтому дальше проверка стоит один
// version_compare. Демо-режим не трогаем — там конфиг менять нельзя.
$migrated = [];
$migrationError = false;
if (!isDemoMode()) {
    $migrated = Migrator::run($config);
    [$fresh] = DataFile::readWithLegacy(ROOT_DIR . '/config');
    if (is_array($fresh)) $config = $fresh;
    $migrationError = $fresh === null || version_compare((string)($config['current_build'] ?? '0'), DEENO_VERSION, '<');
}

// Автобэкап по расписанию. Проверяем только на «Обзоре»: раз в сутки лишний
// stat не жалко, а вот делать zip всего сайта на каждой странице панели —
// жалко. Настоящий крон (system/cron.php) не мешает этому и наоборот.
if ($action === 'dashboard' && !isDemoMode()) {
    TrashManager::prune();
    MaterialDraft::prune();
    InquiryManager::prune();
    $autoBackup = (new BackupManager($config))->runScheduled();
    if (isset($autoBackup['file'])) {
        activityLog('backup.created', (string)$autoBackup['file'], ['auto' => '1']);
    }
}

// ----------------------------------------------------------------
// Демо-режим: единая точка отказа для изменяющих действий (сервер, не UI).
// Максимальная защита публичной песочницы от злоупотреблений:
//   • загрузка медиа ЗАПРЕЩЕНА (иначе демо = публичный файлхостинг для
//     чужих/незаконных файлов);
//   • правка категорий ЗАПРЕЩЕНА (их название видно на фронте);
//   • создание/правка постов и страниц РАЗРЕШЕНЫ, но принудительно уходят в
//     draft (см. ниже, обработчик save) — гость видит свою работу в редакторе
//     и предпросмотре, но на публичный фронт она не попадает;
//   • reorder и личная тема/язык — разрешены (публичного текста не несут).
// Запрещено также: удаление контента, всё в users/backups, темы/плагины,
// профиль. Настройки сайта закрываются через $isSiteAdmin ниже.
// ----------------------------------------------------------------
if (isDemoMode() && $isPost) {
    $demoBlocked = [
        // archive убрал бы демо-пост с публичной витрины — это не правка своего
        // черновика, а изменение того, что видят остальные гости
        'posts'      => ['delete', 'archive', 'recover', 'share'],
        'pages'      => ['delete', 'recover', 'share'],
        'trash'      => ['purge'],
        'categories' => ['create', 'save', 'delete'],
        'users'      => ['save', 'delete'],
        'profile'    => [''],   // POST на /profile/ без sub — смена пароля/email
        'themes'     => ['activate', 'install', 'delete'],
        'plugins'    => ['toggle', 'install', 'delete', 'settings'],
        'backups'    => ['create', 'delete', 'schedule'],
        'media'      => ['upload', 'delete'],
    ];
    if (isset($demoBlocked[$action]) && in_array($sub, $demoBlocked[$action], true)) {
        // Загрузка медиа — AJAX-эндпоинт, ждёт JSON (иначе редактор молча
        // «повиснет» на редиректе). Остальные — обычные form-POST с редиректом.
        if ($action === 'media' && $sub === 'upload') {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(403);
            exit(json_encode(['error' => t('В демо-режиме загрузка отключена.')]));
        }
        demoDenied($adminBase . $action . '/');
    }
}

// Маршрут /admin/lang/ убран (2026-07-20): язык выбирается в Настройках →
// «Панель управления» и хранится в профиле пользователя, а не только в сессии.

// ----------------------------------------------------------------
// Общие данные для layout
// ----------------------------------------------------------------
$siteTitle = (string)($config['site_title'] ?? 'deeno');
$siteUrl   = rtrim((string)($config['site_url'] ?? ''), '/');
$common    = [
    'user'      => $user,
    'adminBase' => $adminBase,
    'siteTitle'   => $siteTitle,
    'siteUrl'     => $siteUrl,
    'siteLogo'    => (string)($config['logo'] ?? ''),
    'siteFavicon' => (string)($config['favicon'] ?? ''),
    'security'  => $security,
    'action'    => $action,
    'cspNonce'  => $cspNonce,
    'adminLang' => $adminLang,
    'adminTheme' => $adminTheme,
    'demoMode'  => isDemoMode(),
    'contactFormEnabled' => defined('DEENO_CONTACT_FORM'),
    'migrated'  => $migrated,
    'migrationError' => $migrationError,
    'autoBackupError' => (string)($autoBackup['error'] ?? ''),
    'currentBuild' => (string)($config['current_build'] ?? ''),
];

// Справочник открывается только по запросу из окна выбора.
$role = (string)($user['role'] ?? 'author');
if ($action === 'lookup' && !$isPost) {
    require __DIR__ . '/routes/lookup.php';
    exit;
}
$categoriesCount = 0;
$postCount = 0;
$pageCount = 0;
if (!$isPost) {
    $counts = $cms->adminPostCounts($role === 'author' ? (string)$user['username'] : null);
    $postCount = array_sum($counts);
    if ($role !== 'author') {
        $pageCount = count($cms->pages());
        $categoriesCount = count($counts + (new CategoryManager())->all());
    }
}

$paletteActions = [
    ['title' => t('+ Новый пост'), 'url' => $adminBase . 'posts/new/', 'group' => t('Действия'), 'meta' => ''],
];
if ($role !== 'author') {
    $paletteActions[] = ['title' => t('+ Новая страница'), 'url' => $adminBase . 'pages/new/', 'group' => t('Действия'), 'meta' => ''];
    $paletteActions[] = ['title' => t('Категории'), 'url' => $adminBase . 'categories/', 'group' => t('Действия'), 'meta' => ''];
    if (defined('DEENO_CONTACT_FORM')) {
        $paletteActions[] = ['title' => t('Заявки'), 'url' => $adminBase . 'inquiries/', 'group' => t('Действия'), 'meta' => ''];
    }
}
$paletteActions[] = ['title' => t('Медиа'), 'url' => $adminBase . 'media/', 'group' => t('Действия'), 'meta' => ''];
$paletteActions[] = ['title' => t('Корзина'), 'url' => $adminBase . 'trash/', 'group' => t('Действия'), 'meta' => ''];
if ($role === 'admin') {
    $paletteActions[] = ['title' => t('Пользователи'), 'url' => $adminBase . 'users/',    'group' => t('Действия'), 'meta' => ''];
    $paletteActions[] = ['title' => t('Плагины'),      'url' => $adminBase . 'plugins/',  'group' => t('Действия'), 'meta' => ''];
    $paletteActions[] = ['title' => t('Настройки'),    'url' => $adminBase . 'settings/', 'group' => t('Действия'), 'meta' => ''];
}
$paletteActions[] = ['title' => t('Открыть сайт'), 'url' => ($siteUrl ?: '') . '/', 'group' => t('Действия'), 'meta' => ''];

$common['paletteItems'] = $paletteActions;
$common['navCounts']    = ['posts' => $postCount, 'pages' => $pageCount, 'categories' => $categoriesCount];

// ----------------------------------------------------------------
// Диспетчер разделов
// ----------------------------------------------------------------
// Каждый раздел живёт в своём файле /admin/routes/. Подключается только
// нужный — остальные с диска даже не читаются. Роут сам решает, обработать
// запрос или пропустить (например, /reorder/ отвечает только на POST),
// поэтому после require выполнение может дойти до 404 ниже.
$routes = [
    'dashboard'  => 'dashboard',
    'posts'      => 'posts',
    'pages'      => 'posts',
    'trash'      => 'posts',
    'categories' => 'categories',
    'reorder'    => 'reorder',
    'structure'  => 'structure',
    'themes'     => 'themes',
    'plugins'    => 'plugins',
    'profile'    => 'profile',
    'users'      => 'users',
    'backups'    => 'backups',
    'settings'   => 'settings',
    'media'      => 'media',
    'activity'   => 'activity',
    'inquiries'  => 'inquiries',
];
if (isset($routes[$action])) {
    require __DIR__ . '/routes/' . $routes[$action] . '.php';
}


// Неизвестный раздел админки
http_response_code(404);
adminRender('404', $common + ['title' => t('Раздел не найден')]);

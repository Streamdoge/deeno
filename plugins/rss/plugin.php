<?php
declare(strict_types=1);

/**
 * RSS-лента как плагин.
 *
 * Ядро о ленте больше не знает: плагин сам регистрирует адрес /rss.xml,
 * сам добавляет автодискавери-<link> в <head> и сам сообщает теме, что
 * ленту можно показывать (фильтр site.rss → иконка RSS в шапке/подвале).
 * Выключили плагин — ленты нет вообще.
 */

// 1. Адрес ленты. Router спрашивает плагины, только если ничего своего не нашёл,
//    поэтому перебить существующую страницу этот маршрут не может.
PluginManager::route('rss.xml', function (): void {
    // $config и $cms создаются в index.php на верхнем уровне, то есть глобальны
    global $config, $cms;
    if (!is_array($config) || !($cms instanceof ContentManager)) {
        http_response_code(500);
        echo 'RSS is unavailable.';
        return;
    }
    require_once __DIR__ . '/RssManager.php';
    (new RssManager($config, $cms))->output();
});

// 1b. Лента одной рубрики: /новости/rss.xml. Отдаём её только для рубрики,
//     которая действительно есть, иначе любой адрес вида /что-угодно/rss.xml
//     возвращал бы пустую ленту вместо честного 404.
$categoryFeed = function (array $segments): void {
    global $config, $cms;
    if (!is_array($config) || !($cms instanceof ContentManager)) {
        http_response_code(500);
        echo 'RSS is unavailable.';
        return;
    }
    array_pop($segments);
    $slug = (string)end($segments);
    $categories = new CategoryManager();
    $known = $categories->exists($slug) || $cms->posts(0, ['category' => $slug]) !== [];
    if (!$known) {
        http_response_code(404);
        echo 'Feed not found.';
        return;
    }
    $canonical = $categories->urlPath($slug) . 'rss.xml';
    if ('/' . implode('/', $segments) . '/rss.xml' !== $canonical) {
        header('Location: ' . $canonical, true, 301);
        return;
    }
    require_once __DIR__ . '/RssManager.php';
    (new RssManager($config, $cms))->output($slug);
};
PluginManager::route('*/rss.xml', $categoryFeed);
$feedCategories = new CategoryManager();
foreach ($feedCategories->all() as $slug => $meta) {
    if (!empty($meta['parent'])) {
        PluginManager::route($feedCategories->urlPath((string)$slug) . 'rss.xml', $categoryFeed);
    }
}

// 2. Тема показывает иконку/ссылку RSS только когда лента существует
Hooks::add('site.rss', fn(): bool => true);

// 3. Автодискавери: браузеры и агрегаторы находят ленту по <link> в <head>
Hooks::add('site.head', function (string $html): string {
    global $config;
    $siteUrl = rtrim((string)($config['site_url'] ?? ''), '/');
    $title   = (string)($config['site_title'] ?? '');
    $e       = fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

    $tags = $html . '<link rel="alternate" type="application/rss+xml" title="'
        . $e($title) . '" href="' . $e($siteUrl . '/rss.xml') . '">';

    // На странице рубрики добавляем вторую ссылку — на её собственную ленту.
    // Текущую рубрику определяем по адресу: ядро не передаёт контекст в этот
    // фильтр, а лишний <link> на посторонней странице был бы враньём.
    $path = trim((string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/'), '/');
    $segments = $path === '' ? [] : explode('/', $path);
    $prefix = ContentManager::normalizePrefix($config['category_prefix'] ?? '');
    if ($prefix !== '' && ($segments[0] ?? '') === $prefix) {
        array_shift($segments);
    }
    if ($segments !== []) {
        global $cms;
        $slug = (string)end($segments);
        $categories = new CategoryManager();
        $exists = $categories->exists($slug)
            || ($cms instanceof ContentManager && $cms->posts(0, ['category' => $slug]) !== []);
        if ($exists && $categories->urlPath($slug) === '/' . implode('/', $segments) . '/') {
            $meta = $categories->get($slug);
            $tags .= '<link rel="alternate" type="application/rss+xml" title="'
                . $e($meta['title'] . ' — ' . $title)
                . '" href="' . $e($siteUrl . $categories->urlPath($slug) . 'rss.xml') . '">';
        }
    }

    return $tags;
});

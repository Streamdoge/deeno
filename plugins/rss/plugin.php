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
PluginManager::route('*/rss.xml', function (array $segments): void {
    global $config, $cms;
    if (!is_array($config) || !($cms instanceof ContentManager)) {
        http_response_code(500);
        echo 'RSS is unavailable.';
        return;
    }
    $slug = (string)($segments[0] ?? '');
    // Рубрика есть, если у неё заведены метаданные ИЛИ есть посты — как решает
    // роутер. Виртуальная рубрика (посты без рубрики) метаданных не имеет
    // никогда, поэтому для неё остаётся только вторая половина проверки.
    $filter = $slug === Post::DEFAULT_CATEGORY ? '' : $slug;
    $known = (new CategoryManager())->exists($slug) || $cms->posts(0, ['category' => $filter]) !== [];
    if (!$known) {
        http_response_code(404);
        echo 'Feed not found.';
        return;
    }
    require_once __DIR__ . '/RssManager.php';
    (new RssManager($config, $cms))->output($slug);
});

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
    if (count($segments) === 1 && $segments[0] !== '') {
        // Один сегмент — это может быть и страница, и рубрика. CategoryManager::get()
        // подставляет слаг вместо названия и потому «существование» не доказывает:
        // спрашиваем метаданные или наличие постов, как это делает роутер.
        global $cms;
        $slug   = $segments[0];
        $filter = $slug === Post::DEFAULT_CATEGORY ? '' : $slug;
        $exists = (new CategoryManager())->exists($slug)
            || ($cms instanceof ContentManager && $cms->posts(0, ['category' => $filter]) !== []);
        if ($exists) {
            $meta = (new CategoryManager())->get($slug);
            $tags .= '<link rel="alternate" type="application/rss+xml" title="'
                . $e($meta['title'] . ' — ' . $title)
                . '" href="' . $e($siteUrl . '/' . $slug . '/rss.xml') . '">';
        }
    }

    return $tags;
});

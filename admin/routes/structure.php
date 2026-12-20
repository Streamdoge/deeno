<?php
declare(strict_types=1);

/**
 * Раздел «Структура»: дерево разделов и статей с расстановкой мышью.
 *
 * Тот же порядок, что видит сайт, но независимо от активной темы: перетаскивание
 * прямо на сайте умеет только тема документации, а разложить материалы бывает
 * нужно и на блоге. Сохранение идёт в общий эндпоинт /admin/reorder/ — правила
 * (что можно двигать при какой сортировке) остаются в одном месте.
 *
 * Подключается из admin/index.php и работает в его области видимости:
 * $config, $security, $cms, $users, $user, $action, $sub, $isPost, $common
 * и остальное объявлены там.
 */

defined('FFC_ADMIN') or exit;

if ($action === 'structure') {
    requireRole(['admin', 'editor'], $user);

    $categories = new CategoryManager();
    $posts      = $cms->posts(0, ['status' => 'all']);

    // Группируем по разделам. Ключ «без рубрики» — виртуальная категория,
    // как в адресах: /posts/…
    $grouped = [];
    foreach ($posts as $post) {
        $slug = $post->category !== '' ? $post->category : Post::DEFAULT_CATEGORY;
        $grouped[$slug][] = $post;
    }
    // Пустые разделы тоже показываем: иначе в только что созданный раздел
    // нечем перетащить первую статью
    foreach (array_keys($categories->all()) as $slug) {
        if (!isset($grouped[$slug])) {
            $grouped[$slug] = [];
        }
    }

    // Порядок разделов — как на сайте (Настройки → «Порядок разделов»)
    $ordered = $categories->hierarchy(array_keys($grouped), (string)($config['category_order'] ?? 'alpha'));

    $tree = [];
    foreach ($ordered as $slug => $depth) {
        $items = $grouped[$slug] ?? [];
        $items = ContentManager::orderPostsBy($items, (string)($config['article_order'] ?? 'manual'));
        $meta = $categories->get($slug);
        $tree[] = [
            'slug'  => (string)$slug,
            'depth' => $depth,
            'title' => $slug === Post::DEFAULT_CATEGORY ? t('Без категории') : $meta['title'],
            'posts' => $items,
        ];
    }

    adminRender('structure', $common + [
        'title'          => t('Структура'),
        'tree'           => $tree,
        'structureVersion' => $cms->structureVersionForView(),
        'manualPosts'    => (string)($config['article_order'] ?? 'manual') === 'manual',
        'manualSections' => (string)($config['category_order'] ?? 'alpha') === 'manual',
    ]);
    exit;
}

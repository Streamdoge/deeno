<?php
declare(strict_types=1);

/**
 * Расстановка drag-and-drop: порядок разделов и статей, перенос.
 *
 * Подключается из admin/index.php и работает в его области видимости:
 * $config, $security, $cms, $users, $user, $action, $sub, $isPost, $common
 * и остальное объявлены там.
 */

defined('FFC_ADMIN') or exit;

// ----------------------------------------------------------------
// Расстановка (drag-and-drop): новый порядок разделов/статей и перенос
// поста между разделами. JSON-ответ. Роли admin/editor.
// ----------------------------------------------------------------
if ($action === 'reorder' && $isPost) {
    header('Content-Type: application/json; charset=UTF-8');
    if (!$security->verifyCsrf($_POST['csrf'] ?? null)) {
        http_response_code(403);
        echo json_encode(['error' => 'csrf']);
        exit;
    }
    if (!in_array((string)($user['role'] ?? ''), ['admin', 'editor'], true)) {
        http_response_code(403);
        echo json_encode(['error' => 'role']);
        exit;
    }
    $payload = json_decode((string)($_POST['data'] ?? ''), true);
    if (!is_array($payload['sections'] ?? null)) {
        http_response_code(400);
        echo json_encode(['error' => 'bad']);
        exit;
    }

    $version = $payload['version'] ?? '';
    if (!is_string($version) || !hash_equals($cms->structureVersion(), $version)) {
        http_response_code(409);
        echo json_encode(['error' => 'conflict']);
        exit;
    }

    // Номера пишем ТОЛЬКО там, где выбран ручной порядок: при сортировке по
    // алфавиту или датам дерево всё равно рендерится расчётом, и записанный
    // position игнорировался бы — перестановка «откатывалась» на глазах у
    // пользователя, а файлы молча переписывались. Перенос МЕЖДУ разделами
    // меняет категорию и работает при любом режиме. Проверка именно здесь,
    // а не только в теме: JS можно обойти, правило должно быть одно.
    $manualPosts    = (string)($config['article_order'] ?? 'manual') === 'manual';
    $manualSections = (string)($config['category_order'] ?? 'alpha') === 'manual';

    $catMgr = new CategoryManager();
    $redirects = new RedirectManager();
    $prefix = ContentManager::normalizePrefix($config['post_prefix'] ?? '');
    $posts = [];
    foreach ((new ContentManager($config))->posts(0, ['status' => 'all']) as $post) {
        $posts[basename($post->filePath)] = $post;
    }
    $knownCategories = array_fill_keys(array_keys($catMgr->all()), true);
    $knownCategories[Post::DEFAULT_CATEGORY] = true;
    foreach ($posts as $post) $knownCategories[$post->category !== '' ? $post->category : Post::DEFAULT_CATEGORY] = true;
    $planned = [];
    $positions = [];
    $seen = [];
    $failure = function (): void {
        http_response_code(409);
        echo json_encode(['error' => 'conflict']);
        exit;
    };

    foreach ($payload['sections'] as $i => $sec) {
        $cat = (string)($sec['category'] ?? '');
        $category = $cat !== '' ? $cat : Post::DEFAULT_CATEGORY;
        if (!isset($knownCategories[$category]) || ContentManager::reservedSegment($category, $config, true)) $failure();
        if ($manualSections && isset($sec['position']) && $catMgr->exists($cat)
            && $catMgr->get($cat)['position'] !== (int)$sec['position']) $positions[$cat] = (int)$sec['position'];
        foreach ((array)($sec['posts'] ?? []) as $j => $entry) {
            $file = is_array($entry) ? ($entry['file'] ?? '') : $entry;
            $position = is_array($entry) ? ($entry['position'] ?? null) : $j;
            if (!is_string($file) || !is_int($position) || $position < 0) $failure();
            if (isset($seen[$file]) || !isset($posts[$file])) $failure();
            $seen[$file] = true;
            $post = $posts[$file];
            $oldCat = $post->category !== '' ? $post->category : Post::DEFAULT_CATEGORY;
            $meta = [];
            if ($manualPosts && $post->position !== $position) $meta['position'] = $position;
            if ($oldCat !== $category) $meta['category'] = $category === Post::DEFAULT_CATEGORY ? '' : $category;
            if ($meta !== []) $planned[$file] = $meta;
        }
    }

    $addresses = [];
    foreach ($posts as $file => $post) {
        $cat = $planned[$file]['category'] ?? $post->category;
        $cat = $cat !== '' ? $cat : Post::DEFAULT_CATEGORY;
        if (isset($planned[$file]['category']) && $catMgr->get($post->slug)['parent'] === $cat) $failure();
        $address = $cat . '/' . $post->slug;
        if (isset($addresses[$address]) && (isset($planned[$file]['category']) || isset($planned[$addresses[$address]]['category']))) {
            $failure();
        }
        $addresses[$address] = $file;
    }

    $originals = [];
    foreach ($planned as $file => $meta) {
        $path = $posts[$file]->filePath;
        $raw = @file_get_contents($path);
        if ($raw === false || !is_writable($path) || !is_writable(dirname($path))) $failure();
        $originals[$file] = $raw;
    }
    $links = [];
    foreach ($planned as $file => $meta) {
        if (!array_key_exists('category', $meta)) continue;
        $post = $posts[$file];
        $oldCat = $post->category !== '' ? $post->category : Post::DEFAULT_CATEGORY;
        $newCat = $meta['category'] !== '' ? $meta['category'] : Post::DEFAULT_CATEGORY;
        $to = $catMgr->urlPath($newCat, $prefix) . $post->slug . '/';
        $links[$catMgr->urlPath($oldCat, $prefix) . $post->slug . '/'] = $to;
        if ($prefix !== '') $links[$catMgr->urlPath($oldCat) . $post->slug . '/'] = $to;
    }
    $ok = $redirects->addMany($links, function () use ($planned, $posts, $originals, $cms, $catMgr, $positions): bool {
        $written = [];
        foreach ($planned as $file => $meta) {
            if (!$cms->updatePostMeta($file, $meta)) break;
            $written[] = $file;
        }
        if (count($written) === count($planned) && $catMgr->setPositions($positions)) return true;
        foreach ($written as $name) {
            if (!DataFile::writeText($posts[$name]->filePath, $originals[$name])) error_log('deeno reorder: rollback failed');
        }
        return false;
    });
    if (!$ok) $failure();

    if ($planned !== [] || $positions !== []) {
        activityLog('category.reordered', '', ['posts' => count($planned)]);
    }
    echo json_encode(['ok' => true, 'positions' => $manualPosts, 'version' => $cms->structureVersion()]);
    exit;
}

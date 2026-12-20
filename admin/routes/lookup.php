<?php declare(strict_types=1); defined('FFC_ADMIN') or exit;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$kind = $_GET['kind'] ?? '';
$query = is_string($_GET['q'] ?? null) ? mb_strtolower(trim($_GET['q']), 'UTF-8') : '';
$page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($page === false || $page > intdiv(PHP_INT_MAX, 50) || !in_array($kind, ['jump', 'related', 'media'], true)) {
    http_response_code(400);
    echo '{}';
    return;
}
$matches = static fn(string $text): bool => $query === '' || str_contains(mb_strtolower($text, 'UTF-8'), $query);
$items = [];
if ($kind === 'media') {
    foreach ((new MediaManager())->all() as $item) {
        if ($item['isImage'] && $matches($item['name'])) $items[] = $item;
    }
} elseif ($kind === 'related') {
    $categories = new CategoryManager();
    $except = $_GET['except'] ?? '';
    foreach ($cms->posts() as $post) {
        $file = basename($post->filePath);
        if ($file === $except || !$matches($post->title . ' ' . $file)) continue;
        $items[] = ['slug' => $file, 'title' => $post->title !== '' ? $post->title : $post->slug,
            'category' => $categories->get($post->category !== '' ? $post->category : Post::DEFAULT_CATEGORY)['title']];
    }
} else {
    $filters = ['status' => 'all'];
    if ($role === 'author') $filters['author'] = (string)$user['username'];
    $posts = $cms->posts(0, $filters);
    if ($role !== 'author') $posts = array_merge($posts, $cms->pages());
    foreach ($posts as $post) {
        if (!$matches($post->title . ' ' . $post->slug)) continue;
        $section = $post->isPage ? 'pages' : 'posts';
        $items[] = ['title' => $post->title !== '' ? $post->title : $post->slug,
            'url' => $adminBase . $section . '/edit/?file=' . urlencode(basename($post->filePath)),
            'group' => t($post->isPage ? 'Страницы' : 'Посты'), 'meta' => $post->status];
    }
}
echo json_encode(['items' => array_slice($items, ($page - 1) * 50, 50),
    'total' => count($items)], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);

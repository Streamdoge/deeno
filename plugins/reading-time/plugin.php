<?php
declare(strict_types=1);

/**
 * Время чтения: фильтр post.content добавляет строку «≈ N мин чтения»
 * перед текстом поста. Пример фильтра для PLUGINS.md.
 */
$readingLang = new Lang((string)($config['language'] ?? 'ru'));
Hooks::add('post.content', function (string $html, array $ctx) use ($readingLang): string {
    $post = $ctx['post'] ?? null;
    if (!$post instanceof Post || empty($ctx['reading_time']) || $post->wordCount() < 100) return $html;
    $label = sprintf($readingLang->get('≈ %s мин чтения'), $post->readingMinutes());
    return '<p class="reading-time" style="color:#737373;font-size:.875em;margin-top:0">'
        . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</p>' . $html;
});

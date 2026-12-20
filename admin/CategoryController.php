<?php
declare(strict_types=1);

defined('FFC_ADMIN') or exit;

/**
 * Контроллер категорий: агрегированный список, метаданные (Название/Описание)
 * и массовое переименование/объединение/удаление.
 * Категория сама по себе — не отдельная сущность, а поле `category` в
 * frontmatter постов; переименование/объединение/удаление — это переписывание
 * файлов постов, метаданные (CategoryManager) — опциональная надстройка сверху.
 */
class CategoryController
{
    private CategoryManager $meta;

    /**
     * $config нужен только для приставки адресов при записи 301-редиректов;
     * по умолчанию пуст — вызовы, которым нужен лишь список категорий,
     * ничего не передают.
     */
    public function __construct(private ContentManager $cms, private array $config = [])
    {
        $this->meta = new CategoryManager();
    }

    /**
     * Все категории с количеством постов (все статусы — черновики тоже,
     * в отличие от ContentManager::categories(), который считает только видимые)
     * и метаданными (title/description). Включает и категории без единого
     * поста, если для них явно заведены метаданные (count = 0).
     */
    public function all(): array
    {
        $counts = $this->cms->adminPostCounts();
        foreach ($this->meta->all() as $slug => $m) {
            $counts[$slug] ??= 0;
        }
        ksort($counts);

        $result = [];
        foreach ($counts as $slug => $count) {
            $meta = $this->meta->get((string)$slug);
            $result[$slug] = [
                'title'       => $meta['title'],
                'description' => $meta['description'],
                'position'    => $meta['position'],
                'icon'        => $meta['icon'],
                'created'     => $meta['created'],
                'modified'    => $meta['modified'],
                'count'       => $count,
            ];
        }
        return $result;
    }

    /**
     * Завести новую категорию без единого поста (только метаданные).
     * Возвращает ['error' => true] или ['ok' => true].
     */
    public function create(string $title, string $slugRaw, string $description, int $position = 0, string $icon = ''): array
    {
        $slug = Slugger::make($slugRaw);
        if (!SiteLock::acquire()) return ['error' => true];
        try {
            $fresh = new ContentManager($this->config);
            if ($slug === '' || ContentManager::reservedSegment($slug, $this->config, true)
                || $fresh->page($slug) !== null || isset((new CategoryController($fresh, $this->config))->all()[$slug])) {
                return ['error' => true];
            }
            return $this->meta->save($slug, $title, $description, $position, $icon)
                ? ['ok' => true] : ['error' => true];
        } finally {
            SiteLock::release();
        }
    }

    /**
     * Сохранить категорию: метаданные (title/description) +, если ссылка
     * изменилась, переименование/объединение по всем постам.
     * Возвращает ['error' => true] или ['ok' => true].
     */
    public function save(string $from, string $title, string $slugRaw, string $description, int $position = 0, string $icon = '', string $mergeTarget = ''): array
    {
        $to = Slugger::make($slugRaw);
        if (!SiteLock::acquire()) return ['error' => true];
        try {
            if ($from === '' || $to === '' || ($to !== $from && (
                ContentManager::reservedSegment($to, $this->config, true)
                || (new ContentManager($this->config))->page($to) !== null))) {
                return ['error' => true];
            }
            $fresh = (new CategoryController(new ContentManager($this->config), $this->config))->all();
            if (!isset($fresh[$from]) || ($from !== $to && isset($fresh[$to]) && $mergeTarget !== $to)) {
                return ['error' => true];
            }
            $commit = fn(): bool => $this->meta->save($to, $title, $description, $position, $icon, $from);
            $ok = $to === $from ? $commit() : $this->reassignPosts($from, $to, $commit);
            return $ok ? ['ok' => true] : ['error' => true];
        } finally {
            SiteLock::release();
        }
    }

    /** Удалить категорию: посты возвращаются к дефолтной, метаданные стираются. */
    public function delete(string $slug): bool
    {
        if (!SiteLock::acquire()) return false;
        try {
            if ($slug === Post::DEFAULT_CATEGORY || !isset((new CategoryController(new ContentManager($this->config), $this->config))->all()[$slug])) return false;
            return $this->reassignPosts($slug, '', fn(): bool => $this->meta->delete($slug));
        } finally {
            SiteLock::release();
        }
    }

    /**
     * Переписать поле category во всех постах с $from на $to для всех постов.
     * $to === '' — сброс к дефолтной категории (blog).
     */
    private function reassignPosts(string $from, string $to, callable $commit): bool
    {
        $dir = $this->cms->postsDir();
        $target = $to !== '' ? $to : Post::DEFAULT_CATEGORY;
        $changes = [];
        $addresses = [];
        foreach (glob($dir . '*.md') ?: [] as $path) {
            $raw = @file_get_contents($path);
            if ($raw === false) return false;
            $parsed = FrontmatterParser::parse($raw);
            $meta = $parsed['meta'];
            $current = (string)($meta['category'] ?? '');
            $current = $current !== '' ? $current : Post::DEFAULT_CATEGORY;
            $slug = (string)($meta['slug'] ?? '');
            if ($slug === '') {
                $slug = preg_replace('/^\d{4}-\d{2}-\d{2}-/', '', basename($path, '.md'));
            }
            $next = $current === $from ? $target : $current;
            if ($next === $target) {
                if (isset($addresses[$slug])) return false;
                $addresses[$slug] = true;
            }
            if ($current !== $from) continue;
            if (!is_writable($path) || !is_writable($dir)) return false;
            $meta['category'] = $to;
            $changes[$path] = ['raw' => $raw, 'content' => FrontmatterSerializer::serialize($meta, $parsed['body']), 'meta' => $meta, 'slug' => $slug];
        }

        $links = [];
        $prefix = ContentManager::normalizePrefix($this->config['post_prefix'] ?? '');
        $head = '/' . ($prefix !== '' ? $prefix . '/' : '');
        foreach ($changes as $change) {
            $slug = $change['slug'];
            $oldUrl = $head . $from . '/' . $slug . '/';
            $newUrl = $head . $target . '/' . $slug . '/';
            if ($oldUrl === $newUrl) continue;
            $links[$oldUrl] = $newUrl;
            $bare = '/' . $from . '/' . $slug . '/';
            if ($bare !== $oldUrl && $bare !== $newUrl) $links[$bare] = $newUrl;
        }
        $ok = (new RedirectManager())->addMany($links, function () use ($changes, $commit): bool {
            $written = [];
            foreach ($changes as $path => $change) {
                if (!DataFile::writeText($path, $change['content'])) break;
                $written[] = $path;
            }
            if (count($written) === count($changes) && $commit()) return true;
            foreach ($written as $file) {
                if (!DataFile::writeText($file, $changes[$file]['raw'])) error_log('deeno categories: rollback failed');
            }
            return false;
        });
        if (!$ok) return false;
        foreach ($changes as $path => $change) {
            $meta = $change['meta'];
            Hooks::run('post.saved', ['file' => basename($path), 'meta' => $meta, 'new' => false, 'type' => 'post']);
        }
        return true;
    }
}

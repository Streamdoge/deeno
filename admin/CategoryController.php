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
     * $config определяет порядок разделов и приставки адресов при записи редиректов.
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
                'parent'      => $meta['parent'],
                'path'        => trim($this->meta->urlPath((string)$slug, ContentManager::normalizePrefix($this->config['category_prefix'] ?? '')), '/'),
                'icon'        => $meta['icon'],
                'created'     => $meta['created'],
                'modified'    => $meta['modified'],
                'count'       => $count,
            ];
        }
        $ordered = [];
        foreach ($this->meta->hierarchy(array_keys($result), (string)($this->config['category_order'] ?? 'alpha')) as $slug => $depth) {
            if (isset($result[$slug])) $ordered[$slug] = $result[$slug] + ['depth' => $depth];
        }
        return $ordered;
    }

    /**
     * Завести новую категорию без единого поста (только метаданные).
     * Возвращает ['error' => true] или ['ok' => true].
     */
    public function create(string $title, string $slugRaw, string $description, int $position = 0, string $icon = '', string $parent = ''): array
    {
        $slug = Slugger::make($slugRaw);
        if (!SiteLock::acquire()) return ['error' => true];
        try {
            $fresh = new ContentManager($this->config);
            $categories = (new CategoryController($fresh, $this->config))->all();
            if (!$this->validParent($parent, $categories, $slug)) return ['error' => true];
            if ($parent !== '' && ($slug === Post::DEFAULT_CATEGORY || $fresh->postBySlug($parent, $slug) !== null)) return ['error' => true];
            $newMap = $this->meta->project($this->meta->all(), '', $slug, $parent);
            if ($this->conflictsWithPage($fresh, $this->meta->urlPath($slug, '', $newMap))) return ['error' => true];
            if ($slug === '' || ContentManager::reservedSegment($slug, $this->config, true)
                || $fresh->page($slug) !== null || isset($categories[$slug])) {
                return ['error' => true];
            }
            return $this->meta->save($slug, $title, $description, $position, $icon, '', $parent)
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
    public function save(string $from, string $title, string $slugRaw, string $description, int $position = 0, string $icon = '', string $mergeTarget = '', ?string $parent = null): array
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
            if ($from !== $to && isset($fresh[$to])) {
                if (in_array($from, $this->meta->lineage($to), true)) return ['error' => true];
                $parent = $fresh[$to]['parent'];
            }
            $parent ??= $fresh[$from]['parent'];
            if (!$this->validParent($parent, $fresh, $from, $to)) return ['error' => true];
            $commit = fn(): bool => $this->meta->save($to, $title, $description, $position, $icon, $from, $parent);
            $samePath = $to === $from && $parent === $fresh[$from]['parent'];
            $ok = $samePath ? $commit() : $this->reassignPosts($from, $to, $commit, $parent);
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
            if ($this->meta->hasChildren($slug)) return false;
            if ($slug === Post::DEFAULT_CATEGORY || !isset((new CategoryController(new ContentManager($this->config), $this->config))->all()[$slug])) return false;
            return $this->reassignPosts($slug, '', fn(): bool => $this->meta->delete($slug));
        } finally {
            SiteLock::release();
        }
    }

    private function validParent(string $parent, array $categories, string $from, string $to = ''): bool
    {
        if ($parent === '') return true;
        if ($from === Post::DEFAULT_CATEGORY || $to === Post::DEFAULT_CATEGORY) return false;
        if ($parent === Post::DEFAULT_CATEGORY || !isset($categories[$parent])) return false;
        $lineage = $this->meta->lineage($parent);
        return !in_array($from, $lineage, true) && !in_array($to, $lineage, true);
    }

    /** Двухсегментные адреса старых статических страниц тоже сохраняются. */
    private function conflictsWithPage(ContentManager $cms, string $path): bool
    {
        $parts = explode('/', trim($path, '/'));
        return count($parts) === 2 && $cms->page(implode('-', $parts)) !== null;
    }

    /** Перемещение дерева и переименование: сначала проверяем будущие адреса. */
    private function reassignPosts(string $from, string $to, callable $commit, ?string $parent = null): bool
    {
        $dir = $this->cms->postsDir();
        $target = $to !== '' ? $to : Post::DEFAULT_CATEGORY;
        $before = $this->meta->all();
        $after = $this->meta->project($before, $from, $to, $parent);
        $prefix = ContentManager::normalizePrefix($this->config['post_prefix'] ?? '');
        $categoryPrefix = ContentManager::normalizePrefix($this->config['category_prefix'] ?? '');
        $fresh = new ContentManager($this->config);
        $categories = $fresh->adminPostCounts() + $before;
        $categories[$from] ??= true;

        // Меняются адреса самого раздела, всех его потомков и их лент.
        $links = [];
        foreach (array_keys($categories) as $slug) {
            $slug = (string)$slug;
            if ($slug === $from && $to === '') continue;
            $next = $slug === $from ? $target : $slug;
            $oldBare = $this->meta->urlPath($slug, '', $before);
            $newBare = $this->meta->urlPath($next, '', $after);
            if ($oldBare === $newBare) continue;
            if ($this->conflictsWithPage($fresh, $newBare)) return false;
            $oldUrl = $this->meta->urlPath($slug, $categoryPrefix, $before);
            $newUrl = $this->meta->urlPath($next, $categoryPrefix, $after);
            $links[$oldUrl] = $newUrl;
            $links[$oldBare] = $newUrl;
            $links['/' . $slug . '/'] = $newUrl;
            $links['/' . $slug . '/rss.xml/'] = $newBare . 'rss.xml/';
            $links[$oldBare . 'rss.xml/'] = $newBare . 'rss.xml/';
        }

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
            $oldUrl = $this->meta->urlPath($current, $prefix, $before) . $slug . '/';
            $newUrl = $this->meta->urlPath($next, $prefix, $after) . $slug . '/';
            $moved = $oldUrl !== $newUrl;
            if (isset($addresses[$newUrl]) && ($moved || $addresses[$newUrl])) return false;
            $addresses[$newUrl] = $moved;

            // Подраздел и статья с одинаковым слагом в одном разделе
            // получили бы один и тот же адрес (в том числе без приставок).
            if (($after[$slug]['parent'] ?? '') === $next
                && ($moved || ($before[$slug]['parent'] ?? '') !== $current)) return false;

            if ($moved) {
                $oldBare = $this->meta->urlPath($current, '', $before) . $slug . '/';
                $newBare = $this->meta->urlPath($next, '', $after) . $slug . '/';
                if ($oldBare !== $newBare && $this->conflictsWithPage($fresh, $newBare)) return false;
                $links[$oldUrl] = $newUrl;
                $links[$this->meta->urlPath($current, '', $before) . $slug . '/'] = $newUrl;
                $links['/' . $current . '/' . $slug . '/'] = $newUrl;
            }
            if ($current !== $from || $from === $to) continue;
            if (!is_writable($path) || !is_writable($dir)) return false;
            $meta['category'] = $to;
            $changes[$path] = ['raw' => $raw, 'content' => FrontmatterSerializer::serialize($meta, $parsed['body']), 'meta' => $meta];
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

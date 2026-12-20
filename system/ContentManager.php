<?php
declare(strict_types=1);

/**
 * Загрузка и фильтрация постов/страниц из файловой системы.
 * Не знает про HTTP — только работа с файлами.
 */
class ContentManager
{
    private string $postsDir;
    private string $pagesDir;
    private string $siteUrl;
    private string $orderBy;
    private string $dateFormat;
    /** Приставки адресов из настроек: post_prefix / category_prefix */
    private string $postPrefix;
    private string $categoryPrefix;
    private ?CacheManager $cache;

    /** Мемоизация в рамках запроса: посты загружаются с диска один раз */
    private ?array $allPosts = null;
    private ?array $postIndex = null;
    private ?string $postsSignature = null;
    private ?array $allPages = null;
    private ?string $loadedStructureVersion = null;

    public function __construct(array $config, ?CacheManager $cache = null)
    {
        $root = defined('ROOT_DIR') ? ROOT_DIR : dirname(__DIR__);
        $this->postsDir = $root . '/content/posts/';
        $this->pagesDir = $root . '/content/pages/';
        $this->siteUrl  = rtrim((string)($config['site_url'] ?? ''), '/');
        $this->orderBy  = (string)($config['order_by'] ?? 'date');
        $this->dateFormat = (string)($config['date_format'] ?? 'd.m.Y') ?: 'd.m.Y';
        $this->postPrefix     = self::normalizePrefix($config['post_prefix'] ?? '');
        $this->categoryPrefix = self::normalizePrefix($config['category_prefix'] ?? '');
        $this->cache    = $cache;
    }

    // ----------------------------------------------------------------
    // Публичное API для шаблонов ($cms->...)
    // ----------------------------------------------------------------

    /**
     * Служебные первые сегменты адреса: приставка не должна их перехватывать.
     * `admin` берётся из настроек отдельно (admin_path), здесь — значение
     * по умолчанию.
     */
    public const RESERVED_PREFIXES = [
        'admin', 'media', 'tag', 'search', 'author', 'preview', 'page',
        'posts', 'sitemap.xml', 'rss.xml',
    ];

    /**
     * Привести приставку адреса к безопасному виду: один сегмент из строчных
     * букв, цифр и дефисов. Всё остальное (слэши, пробелы, служебные слова,
     * четыре цифры — они читаются как год архива) даёт пустую строку, то есть
     * «без приставки».
     */
    public static function normalizePrefix($value): string
    {
        $prefix = strtolower(trim((string)$value, " \t\n\r/"));
        if ($prefix === '' || preg_match('/^[a-z0-9][a-z0-9-]*$/', $prefix) !== 1) {
            return '';
        }
        if (in_array($prefix, self::RESERVED_PREFIXES, true) || preg_match('/^\d{4}$/', $prefix) === 1) {
            return '';
        }
        return $prefix;
    }

    /** Адрес записи сравниваем по реальной рубрике, включая старое поле без рубрики. */
    public function postAddressTaken(string $category, string $slug, string $except = ''): bool
    {
        $category = $category !== '' ? $category : Post::DEFAULT_CATEGORY;
        if ((new CategoryManager())->get($slug)['parent'] === $category) return true;
        // Проверка перед записью читает фактические файлы и останавливается на коллизии.
        $files = glob($this->postsDir . '*.md');
        if ($files === false || (is_dir($this->postsDir) && !is_readable($this->postsDir))) return true;
        foreach ($files as $file) {
            if (basename($file) === $except) continue;
            $raw = @file_get_contents($file);
            if ($raw === false) return true;
            $meta = FrontmatterParser::parse($raw)['meta'];
            $other = (string)($meta['category'] ?? '');
            if ($other === '') $other = Post::DEFAULT_CATEGORY;
            $otherSlug = (string)($meta['slug'] ?? '');
            if ($otherSlug === '') $otherSlug = self::slugFromFilename($file);
            if ($other === $category && $otherSlug === $slug) return true;
        }
        return false;
    }

    /** Служебные адреса не могут быть адресами новых страниц и рубрик. */
    public static function reservedSegment(string $slug, array $config, bool $isCategory = false): bool
    {
        if ($isCategory && $slug === Post::DEFAULT_CATEGORY) return false;
        return in_array($slug, self::RESERVED_PREFIXES, true)
            || $slug === ($config['admin_path'] ?? 'admin')
            || $slug === self::normalizePrefix($config['post_prefix'] ?? '')
            || $slug === self::normalizePrefix($config['category_prefix'] ?? '');
    }

    /**
     * Вернуть посты. Фильтры: category, tag, author, status, year, month.
     * По умолчанию только published + sticky.
     */
    public function posts(int $limit = 0, array $filters = []): array
    {
        $posts = $this->loadAllPosts();

        // Фильтрация по статусу (по умолчанию — видимые; 'all' — без фильтра, для админки)
        $status = $filters['status'] ?? null;
        if ($status === null) {
            $posts = array_filter($posts, fn(Post $p) => in_array($p->status, ['published', 'sticky'], true));
        } elseif ($status !== 'all') {
            $posts = array_filter($posts, fn(Post $p) => $p->status === $status);
        }

        if (isset($filters['category'])) {
            $cat = $filters['category'] !== '' ? $filters['category'] : Post::DEFAULT_CATEGORY;
            $posts = array_filter($posts, fn(Post $p) => ($p->category !== '' ? $p->category : Post::DEFAULT_CATEGORY) === $cat);
        }
        if (isset($filters['tag'])) {
            $tag = $filters['tag'];
            $posts = array_filter($posts, fn(Post $p) => in_array($tag, $p->tags, true));
        }
        if (isset($filters['author'])) {
            $author = $filters['author'];
            $posts = array_filter($posts, fn(Post $p) => $p->author === $author);
        }
        // Архивы по датам. Сравниваем разобранную дату, а не префикс строки:
        // dateRaw приходит из frontmatter и бывает и «2026-09-02», и с временем
        if (isset($filters['year'])) {
            $year = (int)$filters['year'];
            $posts = array_filter($posts, fn(Post $p) => (int)$p->date('Y') === $year);
        }
        if (isset($filters['month'])) {
            $month = (int)$filters['month'];
            $posts = array_filter($posts, fn(Post $p) => (int)$p->date('n') === $month);
        }

        $posts = array_values($posts);
        $this->sortPosts($posts);

        if ($limit > 0) {
            $posts = array_slice($posts, 0, $limit);
        }

        return $posts;
    }

    /** Количество записей по рубрикам из метаданных, включая все статусы. */
    public function adminPostCounts(?string $author = null): array
    {
        $counts = [];
        $index = $this->loadPostIndex();
        $this->loadedStructureVersion ??= $this->structureVersion($this->postsSignature);
        foreach ($index as $item) {
            $meta = $item['meta'];
            if ($author !== null && (string)($meta['author'] ?? '') !== $author) continue;
            $category = (string)($meta['category'] ?? '');
            if ($category === '') $category = Post::DEFAULT_CATEGORY;
            $counts[$category] = ($counts[$category] ?? 0) + 1;
        }
        return $counts;
    }

    /** Счётчики статусов с учётом наступивших сроков публикации. */
    public function postStatusCounts(?string $author = null): array
    {
        $counts = [];
        foreach ($this->loadPostIndex() as $item) {
            $meta = $item['meta'];
            if ($author !== null && (string)($meta['author'] ?? '') !== $author) continue;
            $status = self::effectiveStatus((string)($meta['status'] ?? 'draft'),
                isset($meta['scheduled_date']) ? (string)$meta['scheduled_date'] : null);
            $counts[$status] = ($counts[$status] ?? 0) + 1;
        }
        return $counts;
    }

    /**
     * Найти пост по категории и slug.
     */
    public function postBySlug(string $category, string $slug): ?Post
    {
        foreach ($this->loadAllPosts() as $post) {
            if ($post->slug === $slug && $post->category === $category) {
                return $post;
            }
        }
        // Посты без категории → /posts/ (Post::DEFAULT_CATEGORY)
        if ($category === Post::DEFAULT_CATEGORY) {
            foreach ($this->loadAllPosts() as $post) {
                if ($post->slug === $slug && $post->category === '') {
                    return $post;
                }
            }
        }
        return null;
    }

    /**
     * Найти страницу по slug.
     */
    public function page(string $slug): ?Post
    {
        // Slug — только буквы, цифры, дефис, подчёркивание (защита от path traversal)
        if (!preg_match('/^[\p{L}\p{N}_-]+$/u', $slug)) return null;

        $file = $this->pagesDir . $slug . '.md';
        if (!file_exists($file)) return null;
        return $this->loadFile($file);
    }

    /**
     * Все статичные страницы.
     */
    public function pages(): array
    {
        if ($this->allPages !== null) return $this->allPages;
        if (!is_dir($this->pagesDir)) return $this->allPages = [];

        $pages = [];
        foreach (glob($this->pagesDir . '*.md') ?: [] as $file) {
            $post = $this->loadFile($file, false);
            if ($post !== null) {
                $pages[] = $post;
            }
        }
        return $this->allPages = $pages;
    }

    /**
     * Страницы для меню навигации: published + show_in_menu, по position.
     */
    public function menuPages(): array
    {
        $pages = array_filter(
            $this->pages(),
            fn(Post $p) => in_array($p->status, ['published', 'sticky'], true) && $p->showInMenu
        );
        usort($pages, fn(Post $a, Post $b) => $a->position <=> $b->position);
        return array_values($pages);
    }

    /**
     * Упорядочить массив постов по режиму (для темы документации):
     * 'manual' (position), 'created' (dateRaw), 'modified' (dateModifiedRaw),
     * 'alpha' (по заголовку). Пустые даты — в конец, тай-брейк по slug.
     */
    public static function orderPostsBy(array $posts, string $mode): array
    {
        $key = function (Post $p) use ($mode): int|string {
            switch ($mode) {
                case 'manual':   return $p->position;
                case 'created':  return $p->dateRaw !== '' ? $p->dateRaw : '9999';
                case 'modified': return $p->dateModifiedRaw !== '' ? $p->dateModifiedRaw : '9999';
                default:         return mb_strtolower($p->title); // alpha
            }
        };
        usort($posts, fn(Post $a, Post $b): int => ($key($a) <=> $key($b)) ?: strcmp($a->slug, $b->slug));
        return array_values($posts);
    }

    /** Группы документации в порядке, заданном настройками сайта. */
    public static function documentationGroups(array $posts, string $categoryOrder, string $articleOrder): array
    {
        $groups = [];
        foreach ($posts as $post) {
            $groups[$post->category !== '' ? $post->category : Post::DEFAULT_CATEGORY][] = $post;
        }
        $ordered = [];
        foreach ((new CategoryManager())->hierarchy(array_keys($groups), $categoryOrder) as $slug => $depth) {
            $ordered[$slug] = self::orderPostsBy($groups[$slug] ?? [], $articleOrder);
        }
        return $ordered;
    }

    /**
     * Все теги с количеством постов.
     */
    public function tags(): array
    {
        $counts = [];
        foreach ($this->posts() as $post) {
            foreach ($post->tags as $tag) {
                $counts[$tag] = ($counts[$tag] ?? 0) + 1;
            }
        }
        arsort($counts);
        return $counts;
    }

    /**
     * Все категории с количеством постов.
     */
    public function categories(): array
    {
        $counts = [];
        foreach ($this->posts() as $post) {
            $cat = $post->category !== '' ? $post->category : Post::DEFAULT_CATEGORY;
            $counts[$cat] = ($counts[$cat] ?? 0) + 1;
        }
        arsort($counts);
        return $counts;
    }

    /**
     * Похожие посты (по тегам).
     */
    public function related(Post $current, int $limit = 3): array
    {
        $all = $this->posts();

        // Ручные ссылки «См. также» идут первыми и в том порядке, в каком их
        // расставил автор: он знает про связь больше, чем совпадение тегов.
        // Слаг, который никуда не ведёт (пост удалили, сняли с публикации),
        // просто пропускается — блок в теме не должен ломаться из-за этого.
        $picked = [];
        $byFile = [];
        $bySlug = [];
        foreach ($all as $post) {
            $byFile[basename($post->filePath)] = $post;
            if (array_key_exists($post->slug, $bySlug)) {
                $bySlug[$post->slug] = null; // старый slug неоднозначен
            } else {
                $bySlug[$post->slug] = $post;
            }
        }
        foreach ($current->relatedSlugs as $key) {
            $candidate = $byFile[$key] ?? $bySlug[$key] ?? null;
            if ($candidate !== null && $candidate->filePath !== $current->filePath) {
                $picked[$candidate->filePath] = $candidate;
            }
        }
        if (count($picked) >= $limit) {
            return array_values(array_slice($picked, 0, $limit));
        }

        // Остаток добираем по общим тегам, как и раньше
        $scored = [];
        foreach ($all as $post) {
            if ($post->filePath === $current->filePath || isset($picked[$post->filePath])) continue;
            $common = count(array_intersect($post->tags, $current->tags));
            if ($common > 0) {
                $scored[] = ['post' => $post, 'score' => $common];
            }
        }
        usort($scored, fn($a, $b) => $b['score'] <=> $a['score']);
        $rest = array_map(fn($s) => $s['post'], array_slice($scored, 0, $limit - count($picked)));

        return array_merge(array_values($picked), $rest);
    }

    /**
     * Пост по имени файла (любой статус) — для админки и предпросмотра.
     */
    public function postByFilename(string $filename): ?Post
    {
        if (!preg_match('/^[\w\-.]+\.md$/u', $filename) || str_contains($filename, '..')) {
            return null;
        }
        $file = $this->postsDir . $filename;
        if (!is_file($file)) return null;

        $post = $this->loadFile($file);
        if ($post !== null) {
            $post->status = self::effectiveStatus($post->status, $post->scheduledDate);
        }
        return $post;
    }

    /** Каталог постов (для записи из админки) */
    public function postsDir(): string
    {
        return $this->postsDir;
    }

    /**
     * Точечно обновить поля frontmatter поста (drag-and-drop: position/category).
     * Остальной frontmatter и тело сохраняются. false — файл не найден/не записан.
     */
    public function updatePostMeta(string $filename, array $changes): bool
    {
        if (!preg_match('/^[\w\-.]+\.md$/u', $filename) || str_contains($filename, '..')) {
            return false;
        }
        $path = $this->postsDir . $filename;
        if (!is_file($path)) return false;
        $raw = @file_get_contents($path);
        if ($raw === false) return false;
        $parsed = FrontmatterParser::parse($raw);
        $meta   = array_merge($parsed['meta'], $changes);
        $ok = DataFile::writeText($path, FrontmatterSerializer::serialize($meta, $parsed['body']));
        if ($ok) $this->invalidatePosts();
        return $ok;
    }

    /** Каталог статичных страниц (для записи из админки) */
    public function pagesDir(): string
    {
        return $this->pagesDir;
    }

    /** Удалить статичную страницу по имени файла */
    public function deletePageFile(string $filename): bool
    {
        if (!preg_match('/^[\w\-.]+\.md$/u', $filename) || str_contains($filename, '..')) {
            return false;
        }
        $path = $this->pagesDir . $filename;
        if (!is_file($path)) return false;

        $ok = @unlink($path);
        if ($ok) {
            $this->allPages = null;
        }
        return $ok;
    }

    /**
     * Удалить пост по имени файла (только имя, без пути).
     * Возвращает true при успехе.
     */
    public function deletePostFile(string $filename): bool
    {
        // Только имя файла вида xxx.md — никаких путей
        if (!preg_match('/^[\w\-.]+\.md$/u', $filename) || str_contains($filename, '..')) {
            return false;
        }
        $path = $this->postsDir . $filename;
        if (!is_file($path)) return false;

        $ok = @unlink($path);
        if ($ok) $this->invalidatePosts();
        return $ok;
    }

    private function invalidatePosts(): void
    {
        $this->allPosts = null;
        $this->postIndex = null;
        $this->postsSignature = null;
        $this->loadedStructureVersion = null;
    }

    // ----------------------------------------------------------------
    // Внутренние методы
    // ----------------------------------------------------------------

    /**
     * Загрузить все посты из /content/posts/.
     * Метаданные берутся из индекса в /cache/ (пересборка при изменении файлов),
     * тела постов загружаются лениво самим Post.
     */
    private function loadAllPosts(): array
    {
        if ($this->allPosts !== null) return $this->allPosts;
        $index = $this->loadPostIndex();
        $this->loadedStructureVersion ??= $this->structureVersion($this->postsSignature);

        $posts = [];
        foreach ($index as $item) {
            $post = $this->makePost($item['meta'], null, $item['file']);
            // Проверка отложенной публикации
            $post->status = self::effectiveStatus($post->status, $post->scheduledDate);
            $posts[] = $post;
        }
        return $this->allPosts = $posts;
    }

    private function loadPostIndex(): array
    {
        if ($this->postIndex !== null) return $this->postIndex;

        $files = glob($this->postsDir . '*.md') ?: [];
        sort($files, SORT_STRING);
        // На Windows ctime означает время создания, а не изменения файла.
        $reuse = $this->cache?->isEnabled() && PHP_OS_FAMILY !== 'Windows';
        $previous = $reuse ? $this->cache->get('posts-index', 'file-digests-v1') : [];
        if (!is_array($previous)) $previous = [];
        $before = time();
        $next = [];
        $parts = [];
        $index = [];
        foreach ($files as $file) {
            $identity = $reuse ? self::fileIdentity($file) : null;
            // ctime имеет секундную точность. Недавно изменённые файлы
            // перечитываем и сохраняем в кэш только после этого окна.
            $stable = $identity !== null && $identity[4] < $before - 1;
            $entry = $previous[$file] ?? null;
            if ($stable && is_array($entry) && ($entry['identity'] ?? null) === $identity
                && is_string($entry['hash'] ?? null) && strlen($entry['hash']) === 64
                && is_array($entry['meta'] ?? null)) {
                $hash = $entry['hash'];
                $meta = $entry['meta'];
                $next[$file] = $entry;
            } else {
                $raw = @file_get_contents($file);
                if ($raw === false) {
                    $parts[] = [$file, false];
                    continue;
                }
                $hash = hash('sha256', $raw);
                $meta = FrontmatterParser::parse($raw)['meta'];
                if ((string)($meta['slug'] ?? '') === '') {
                    $meta['slug'] = self::slugFromFilename($file);
                }
                if ($stable && self::fileIdentity($file) === $identity) {
                    $next[$file] = ['identity' => $identity, 'hash' => $hash, 'meta' => $meta];
                }
            }
            $parts[] = [$file, $hash];
            $index[] = ['file' => $file, 'meta' => $meta, 'hash' => $hash];
        }
        if ($reuse && $next !== $previous) {
            $this->cache->set('posts-index', 'file-digests-v1', $next);
        }
        $this->postsSignature = hash('sha256', serialize($parts));
        return $this->postIndex = $index;
    }

    private static function fileIdentity(string $file): ?array
    {
        clearstatcache(true, $file);
        $stat = @stat($file);
        if ($stat === false || $stat['ino'] <= 0 || $stat['ctime'] <= 0) return null;
        return [$stat['dev'], $stat['ino'], $stat['size'], $stat['mtime'], $stat['ctime']];
    }

    /** SHA-256 исходных файлов, соответствующих текущему индексу постов. */
    public function postDigests(): array
    {
        return array_column($this->loadPostIndex(), 'hash', 'file');
    }

    /** Подпись учитывает и внешние правки с неизменившимся временем и размером. */
    private function filesSignature(array $files): string
    {
        $parts = [];
        sort($files, SORT_STRING);
        foreach ($files as $file) {
            $parts[] = [$file, @hash_file('sha256', $file)];
        }
        return hash('sha256', serialize($parts));
    }

    /** Подпись содержимого, настроек и остального, что влияет на выдачу. */
    public function contentSignature(string|array $themeDirs = []): string
    {
        $root = defined('ROOT_DIR') ? ROOT_DIR : dirname(__DIR__);
        $files = glob($this->pagesDir . '*.md') ?: [];
        foreach ((array)$themeDirs as $dir) {
            if ($dir === '') continue;
            $files = array_merge($files, glob($dir . '*.{php,json,css,js}', GLOB_BRACE) ?: [],
                glob($dir . 'assets/*.{css,js}', GLOB_BRACE) ?: []);
        }
        foreach (['/config.{php,json}', '/system/categories.{php,json}', '/system/plugin-data.{php,json}',
            '/system/redirects.json', '/users/*.{php,json}', '/plugins/*/*.{php,json,css,js}'] as $pattern) {
            $files = array_merge($files, glob($root . $pattern, GLOB_BRACE) ?: []);
        }
        $scheduled = [];
        foreach ($this->loadPostIndex() as $item) {
            $meta = $item['meta'];
            if (($meta['scheduled_date'] ?? '') === '') continue;
            $scheduled[$item['file']] = self::effectiveStatus((string)($meta['status'] ?? 'draft'), (string)$meta['scheduled_date']);
        }
        return hash('sha256', serialize(['visibility-v4', date('Y-m-d'), $scheduled,
            $this->postsSignature, $this->filesSignature($files)]));
    }

    /** Версия дерева для проверки отложенных запросов расстановки. */
    public function structureVersion(?string $postsSignature = null): string
    {
        $root = defined('ROOT_DIR') ? ROOT_DIR : dirname(__DIR__);
        $postsSignature ??= $this->filesSignature(glob($this->postsDir . '*.md') ?: []);
        $settings = $this->filesSignature(array_merge(glob($root . '/system/categories.{php,json}', GLOB_BRACE) ?: [],
            glob($root . '/config.{php,json}', GLOB_BRACE) ?: []));
        return hash('sha256', $postsSignature . $settings);
    }

    public function structureVersionForView(): string
    {
        return $this->loadedStructureVersion ?? $this->structureVersion();
    }

    /**
     * Есть ли посты, ожидающие отложенной публикации.
     * Используется при диагностике планируемых публикаций.
     */
    public function hasScheduled(): bool
    {
        foreach ($this->loadAllPosts() as $post) {
            if ($post->status === 'scheduled') return true;
        }
        return false;
    }

    /** Загрузить и распарсить один .md файл */
    private function loadFile(string $path, bool $loadBody = true): ?Post
    {
        $raw = @file_get_contents($path);
        if ($raw === false) return null;

        $parsed = FrontmatterParser::parse($raw);
        return $this->makePost($parsed['meta'], $loadBody ? $parsed['body'] : null, $path);
    }

    public function makePost(array $meta, ?string $body, string $path): Post
    {
        $post = new Post($meta, $body, $path);
        $post->siteUrl = $this->siteUrl;
        $post->dateFormat = $this->dateFormat;
        $post->postPrefix = $this->postPrefix;
        $post->categoryPrefix = $this->categoryPrefix;

        // Имя файла страницы определяет её публичный адрес.
        if ($post->isPage) {
            $post->slug = basename($path, '.md');
        } elseif ($post->slug === '') {
            $post->slug = self::slugFromFilename($path);
        }

        return $post;
    }

    private static function slugFromFilename(string $path): string
    {
        $base = basename($path, '.md');
        return preg_replace('/^\d{4}-\d{2}-\d{2}-/', '', $base) ?? $base;
    }

    /**
     * Проверить отложенную публикацию.
     * Статус меняется только в памяти: чтение не должно писать в файлы
     * (гонки при параллельных запросах). Файл актуализирует админка при сохранении.
     */
    private static function effectiveStatus(string $status, ?string $scheduledDate): string
    {
        if ($status === 'scheduled' && $scheduledDate !== null) {
            $ts = strtotime($scheduledDate);
            if ($ts !== false && $ts <= time()) return 'published';
        }
        return $status;
    }

    /** Сортировка постов */
    private function sortPosts(array &$posts): void
    {
        if ($this->orderBy === 'position') {
            usort($posts, function (Post $a, Post $b) {
                // sticky всегда первый
                if ($a->isSticky() !== $b->isSticky()) {
                    return $a->isSticky() ? -1 : 1;
                }
                return ($a->position <=> $b->position) ?: strcmp($a->filePath, $b->filePath);
            });
        } else {
            // По дате, новые первыми
            $dates = [];
            foreach ($posts as $post) {
                $dates[$post->dateRaw] ??= strtotime($post->dateRaw ?: '0');
            }
            usort($posts, function (Post $a, Post $b) use ($dates) {
                if ($a->isSticky() !== $b->isSticky()) {
                    return $a->isSticky() ? -1 : 1;
                }
                return ($dates[$b->dateRaw] <=> $dates[$a->dateRaw]) ?: strcmp($a->filePath, $b->filePath);
            });
        }
    }
}

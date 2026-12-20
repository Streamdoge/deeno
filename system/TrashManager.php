<?php
declare(strict_types=1);

/** Deleted materials, their history and working copies stay together for 30 days. */
final class TrashManager
{
    public const TTL = 30 * 86400;

    private static function root(): string { return ROOT_DIR . '/content/trash/'; }

    private static function item(string $id): ?string
    {
        return preg_match('/^[a-f0-9]{32}$/', $id) ? self::root() . $id . '/' : null;
    }

    public static function move(string $type, string $file, ContentManager $cms): bool
    {
        if (!MaterialDraft::valid($type, $file)) return false;
        $source = ($type === 'page' ? $cms->pagesDir() : $cms->postsDir()) . $file;
        if (!is_file($source)) return false;
        $dir = self::item(bin2hex(random_bytes(16)));
        if (!@mkdir($dir, 0755, true)) return false;
        if (!DataFile::write($dir . 'item.php', ['type' => $type, 'file' => $file, 'deleted' => time()])) return false;
        $history = ROOT_DIR . '/content/revisions/' . $type . 's/' . basename($file, '.md');
        $work = MaterialDraft::path($type, $file);
        $moved = [];
        foreach ([$history => $dir . 'history', $work => $dir . 'work.php', $source => $dir . 'material.md'] as $from => $to) {
            if (!file_exists($from)) continue;
            if (!@rename($from, $to)) {
                foreach (array_reverse($moved, true) as $original => $target) @rename($target, $original);
                if (!file_exists($dir . 'history') && !file_exists($dir . 'work.php')) self::remove($dir);
                return false;
            }
            $moved[$from] = $to;
        }
        return is_file($dir . 'material.md');
    }

    public static function read(string $id): ?array
    {
        $dir = self::item($id);
        if ($dir === null || !is_file($dir . 'material.md')) return null;
        $item = DataFile::read($dir . 'item.php');
        if ($item === null || !is_int($item['deleted'] ?? null) || !MaterialDraft::valid((string)($item['type'] ?? ''), (string)($item['file'] ?? ''))) return null;
        $raw = @file_get_contents($dir . 'material.md');
        if ($raw === false) return null;
        return $item + FrontmatterParser::parse($raw) + ['id' => $id, 'raw' => $raw];
    }

    public static function all(string $type, array $user): array
    {
        $items = [];
        foreach (glob(self::root() . '*', GLOB_ONLYDIR) ?: [] as $dir) {
            $item = self::read(basename($dir));
            if ($item !== null && $item['deleted'] > time() - self::TTL && ($type === '' || $item['type'] === $type) && self::allowed($item, $user)) $items[] = $item;
        }
        usort($items, fn($a, $b) => $b['deleted'] <=> $a['deleted']);
        return $items;
    }

    public static function allowed(array $item, array $user): bool
    {
        return in_array($user['role'] ?? '', ['admin', 'editor'], true)
            || ($item['type'] === 'post' && ($user['role'] ?? '') === 'author'
                && ($item['meta']['author'] ?? '') === ($user['username'] ?? ''));
    }

    public static function restore(array $item, ContentManager $cms, array $config): bool
    {
        if ($item['deleted'] <= time() - self::TTL) return false;
        $type = $item['type']; $file = $item['file']; $dir = self::item($item['id']);
        $target = ($type === 'page' ? $cms->pagesDir() : $cms->postsDir()) . $file;
        $history = ROOT_DIR . '/content/revisions/' . $type . 's/' . basename($file, '.md');
        $work = MaterialDraft::path($type, $file);
        if (file_exists($target) || file_exists($history) || file_exists($work)) return false;
        $meta = $item['meta'];
        $slug = $type === 'page' ? basename($file, '.md') : $cms->makePost($meta, $item['body'], $target)->slug;
        $cat = (string)($meta['category'] ?? '');
        if ($type === 'post') {
            $category = $cat !== '' ? $cat : Post::DEFAULT_CATEGORY;
            if ($cms->postAddressTaken($category, $slug) || ContentManager::reservedSegment($category, $config, true) || $cms->page($category) !== null) return false;
        } elseif (ContentManager::reservedSegment($slug, $config) || (new CategoryManager())->exists($slug)
            || isset($cms->adminPostCounts()[$slug]) || (preg_match('/^\d{4}$/', $slug) && $cms->posts(0, ['year' => (int)$slug]) !== [])) return false;
        $meta['status'] = 'draft'; $meta['scheduled_date'] = '';
        $raw = FrontmatterSerializer::serialize($meta, $item['body']);
        $state = is_file($dir . 'work.php') ? DataFile::read($dir . 'work.php') : [];
        if ($state === null) return false;
        unset($state['share']);
        if (isset($state['draft']) && $state['draft']['base'] === hash('sha256', $item['raw'])) {
            $state['draft']['base'] = hash('sha256', $raw);
        }
        if (is_dir($dir . 'history')) {
            if (!is_dir(dirname($history)) && !@mkdir(dirname($history), 0755, true)) return false;
            if (!@rename($dir . 'history', $history)) return false;
        }
        if (!MaterialDraft::write($type, $file, $state) || !DataFile::writeText($target, $raw)) {
            MaterialDraft::write($type, $file, []);
            if (is_dir($history)) @rename($history, $dir . 'history');
            return false;
        }
        self::remove($dir);
        return true;
    }

    /** Remove a trash item without touching active material, even if its old address is reused. */
    public static function purge(string $id): bool
    {
        if (!SiteLock::acquire()) return false;
        try {
            $dir = self::item($id);
            if ($dir === null || self::read($id) === null) return false;
            $pending = self::root() . '.purging-' . $id;
            // Make the item inaccessible to restoration before the recursive removal.
            if (!@rename($dir, $pending)) return false;
            self::remove($pending);
            return !is_dir($pending);
        } finally { SiteLock::release(); }
    }

    public static function prune(): void
    {
        if (!SiteLock::acquire()) return;
        try {
            foreach (glob(self::root() . '.purging-*', GLOB_ONLYDIR) ?: [] as $dir) {
                if (preg_match('/^\.purging-[a-f0-9]{32}$/', basename($dir))) self::remove($dir);
            }
            foreach (glob(self::root() . '*', GLOB_ONLYDIR) ?: [] as $dir) {
                $item = self::read(basename($dir));
                if ($item !== null && $item['deleted'] <= time() - self::TTL) self::purge($item['id']);
                elseif ($item === null && !is_file($dir . '/material.md')) self::repairInterruptedMove($dir);
            }
        } finally { SiteLock::release(); }
    }

    /** A process may have stopped before moving the main Markdown file. */
    private static function repairInterruptedMove(string $dir): void
    {
        $item = DataFile::read($dir . '/item.php');
        if ($item === null || !MaterialDraft::valid((string)($item['type'] ?? ''), (string)($item['file'] ?? ''))) return;
        $type = $item['type']; $file = $item['file'];
        if (!is_file(ROOT_DIR . '/content/' . $type . 's/' . $file)) return;
        $history = ROOT_DIR . '/content/revisions/' . $type . 's/' . basename($file, '.md');
        foreach ([$dir . '/history' => $history, $dir . '/work.php' => MaterialDraft::path($type, $file)] as $from => $to) {
            if (file_exists($from) && (file_exists($to) || !@rename($from, $to))) return;
        }
        self::remove($dir);
    }

    private static function remove(string $dir): void
    {
        $dir = rtrim($dir, '/');
        foreach (glob($dir . '/*') ?: [] as $path) {
            if (basename($path) === 'item.php') continue;
            if (is_dir($path) && !is_link($path)) self::remove($path);
            else @unlink($path);
            if (file_exists($path)) return;
        }
        if (is_file($dir . '/item.php')) @unlink($dir . '/item.php');
        @rmdir($dir);
    }
}

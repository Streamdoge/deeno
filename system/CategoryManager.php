<?php
declare(strict_types=1);

/**
 * Метаданные категорий (Название/Описание) поверх slug-поля постов.
 * Категория как сущность не хранится сама по себе — это опциональная
 * надстройка: slug => ['title' => ..., 'description' => ...].
 * Хранится guard-файлом (см. DataFile), как config/users/stats.
 */
class CategoryManager
{
    private string $base;
    private static array $maps = [];

    public function __construct()
    {
        $root = defined('ROOT_DIR') ? ROOT_DIR : dirname(__DIR__);
        $this->base = $root . '/system/categories';
    }

    public function all(): array
    {
        if (!isset(self::$maps[$this->base])) {
            [$data] = DataFile::readWithLegacy($this->base);
            self::$maps[$this->base] = is_array($data) ? $data : [];
        }
        return self::$maps[$this->base];
    }

    /** Метаданные категории с дефолтами: title = $slug, description = '',
     *  position = 0, created/modified = '' (у неявных категорий их нет) */
    public function get(string $slug): array
    {
        $meta = $this->all()[$slug] ?? [];
        return [
            'title'       => (string)($meta['title'] ?? '') !== '' ? (string)$meta['title'] : $slug,
            'description' => (string)($meta['description'] ?? ''),
            'position'    => (int)($meta['position'] ?? 0),
            'parent'      => (string)($meta['parent'] ?? ''),
            'icon'        => (string)($meta['icon'] ?? ''),
            'created'     => (string)($meta['created'] ?? ''),
            'modified'    => (string)($meta['modified'] ?? ''),
        ];
    }

    /** Есть ли у категории явная запись метаданных (а не только посты) */
    public function exists(string $slug): bool
    {
        return isset($this->all()[$slug]);
    }

    public function save(string $slug, string $title, string $description, int $position = 0, string $icon = '', string $moveFrom = '', ?string $parent = null): bool
    {
        unset(self::$maps[$this->base]);
        return DataFile::update($this->base, function (array $all) use ($slug, $title, $description, $position, $icon, $moveFrom, $parent): array {
            $now = date('c');
            $all = $this->project($all, $moveFrom, $slug, $parent);
            $existing = $all[$slug];
            $all[$slug] = [
                'title'       => $title !== '' ? $title : $slug,
                'description' => $description,
                'position'    => $position,
                'parent'      => $parent ?? (string)($existing['parent'] ?? ''),
                'icon'        => $icon,
                // created сохраняется от первой записи, modified обновляется всегда
                'created'     => (string)($existing['created'] ?? $now),
                'modified'    => $now,
            ];
            return $all;
        });
    }

    /**
     * Упорядочить slug'и категорий по режиму: 'manual' (поле position),
     * 'created' / 'modified' (даты), 'alpha' (по названию). Пустые даты —
     * в конец. Стабильный тай-брейк по slug.
     */
    public function ordered(array $slugs, string $mode): array
    {
        $all = $this->all();
        $key = function (string $slug) use ($all, $mode): int|string {
            $m = $all[$slug] ?? [];
            switch ($mode) {
                case 'manual':
                    return (int)($m['position'] ?? 0);
                case 'created':
                    return ($m['created'] ?? '') !== '' ? (string)$m['created'] : '9999';
                case 'modified':
                    return ($m['modified'] ?? '') !== '' ? (string)$m['modified'] : '9999';
                default: // alpha
                    return mb_strtolower((string)($m['title'] ?? '') !== '' ? (string)$m['title'] : $slug);
            }
        };
        usort($slugs, function (string $a, string $b) use ($key): int {
            return ($key($a) <=> $key($b)) ?: strcmp($a, $b);
        });
        return array_map('strval', $slugs);
    }

    /** Будущая карта разделов, используемая при проверке адресов до записи. */
    public function project(array $all, string $from, string $to, ?string $parent): array
    {
        if ($to === '') {
            unset($all[$from]);
            return $all;
        }
        $existing = $all[$to] ?? ($all[$from] ?? []);
        if ($from !== '' && $from !== $to) {
            unset($all[$from]);
            foreach ($all as &$category) {
                if (($category['parent'] ?? '') === $from) $category['parent'] = $to;
            }
            unset($category);
        }
        if ($parent !== null && $parent !== '' && !isset($all[$parent])) {
            $now = date('c');
            $all[$parent] = ['title' => $parent, 'description' => '', 'position' => 0,
                'parent' => '', 'icon' => '', 'created' => $now, 'modified' => $now];
        }
        $existing['parent'] = $parent ?? (string)($existing['parent'] ?? '');
        $all[$to] = $existing;
        return $all;
    }

    /** Родительские категории от корня до самой категории. */
    public function lineage(string $slug, ?array $metadata = null): array
    {
        $metadata ??= $this->all();
        $path = [];
        $visited = [];
        while ($slug !== '' && !isset($visited[$slug])) {
            $visited[$slug] = true;
            $path[] = $slug;
            $slug = (string)($metadata[$slug]['parent'] ?? '');
        }
        return array_reverse($path);
    }

    public function urlPath(string $slug, string $prefix = '', ?array $metadata = null): string
    {
        $slug = $slug !== '' ? $slug : Post::DEFAULT_CATEGORY;
        return '/' . ($prefix !== '' ? $prefix . '/' : '') . implode('/', $this->lineage($slug, $metadata)) . '/';
    }

    /** Порядок обхода дерева и глубина каждого раздела. */
    public function hierarchy(array $slugs, string $mode): array
    {
        $all = [];
        foreach ($slugs as $slug) {
            foreach ($this->lineage((string)$slug) as $ancestor) {
                $all[$ancestor] = true;
            }
        }
        $byParent = [];
        foreach ($this->ordered(array_keys($all), $mode) as $slug) {
            $parent = $this->get($slug)['parent'];
            $byParent[$parent][] = $slug;
        }
        $result = [];
        $walk = function (string $slug, int $depth) use (&$walk, &$result, $byParent): void {
            if (isset($result[$slug])) return;
            $result[$slug] = $depth;
            foreach ($byParent[$slug] ?? [] as $child) $walk($child, $depth + 1);
        };
        foreach ($byParent[''] ?? [] as $slug) $walk($slug, 0);
        // Старые или повреждённые метаданные не должны скрывать категории.
        foreach (array_keys($all) as $slug) $walk((string)$slug, 0);
        return $result;
    }

    public function hasChildren(string $slug): bool
    {
        foreach ($this->all() as $meta) {
            if (($meta['parent'] ?? '') === $slug) return true;
        }
        return false;
    }

    /** Только позиция (для drag-and-drop): не трогает остальные поля и modified. */
    public function setPosition(string $slug, int $position): void
    {
        unset(self::$maps[$this->base]);
        DataFile::update($this->base, function (array $all) use ($slug, $position): array {
            if (isset($all[$slug])) $all[$slug]['position'] = $position;
            return $all;
        });
    }

    public function setPositions(array $positions): bool
    {
        if ($positions === []) return true;
        unset(self::$maps[$this->base]);
        return DataFile::update($this->base, function (array $all) use ($positions): array {
            foreach ($positions as $slug => $position) {
                if (isset($all[$slug])) $all[$slug]['position'] = $position;
            }
            return $all;
        });
    }

    public function delete(string $slug): bool
    {
        unset(self::$maps[$this->base]);
        return DataFile::update($this->base, function (array $all) use ($slug): array|false {
            foreach ($all as $category) {
                if (($category['parent'] ?? '') === $slug) return false;
            }
            unset($all[$slug]);
            return $all;
        });
    }
}

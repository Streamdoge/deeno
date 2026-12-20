<?php
declare(strict_types=1);

/** Заявки хранятся отдельными защищёнными файлами и входят в полный снимок сайта. */
final class InquiryManager
{
    private const RETENTION = 90 * 86400;
    public const PER_PAGE = 50;

    private static function dir(): string
    {
        return ROOT_DIR . '/system/inquiries/';
    }

    private static function path(string $id): ?string
    {
        return preg_match('/^\d{10}-[a-f0-9]{16}$/D', $id) ? self::dir() . $id . '.php' : null;
    }

    public static function create(array $data): ?string
    {
        if (!SiteLock::acquire()) return null;
        try {
            $dir = self::dir();
            if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) return null;
            $time = time();
            $id = $time . '-' . bin2hex(random_bytes(8));
            $data = ['time' => $time, 'notified' => false] + $data;
            return DataFile::write(self::path($id), $data) ? $id : null;
        } finally {
            SiteLock::release();
        }
    }

    public static function notified(string $id): void
    {
        if (!SiteLock::acquire()) return;
        try {
            $path = self::path($id);
            $data = $path !== null ? DataFile::read($path) : null;
            if ($data !== null) {
                $data['notified'] = true;
                DataFile::write($path, $data);
            }
        } finally {
            SiteLock::release();
        }
    }

    public static function find(string $id): ?array
    {
        $path = self::path($id);
        $data = $path !== null ? DataFile::read($path) : null;
        return $data !== null && (int)($data['time'] ?? 0) > time() - self::RETENTION ? $data : null;
    }

    public static function page(int $page): array
    {
        self::prune();
        $files = array_filter(glob(self::dir() . '*.php') ?: [], static function (string $file): bool {
            $id = basename($file, '.php');
            return self::path($id) !== null && (int)substr($id, 0, 10) > time() - self::RETENTION;
        });
        rsort($files, SORT_STRING);
        $items = [];
        foreach (array_slice($files, ($page - 1) * self::PER_PAGE, self::PER_PAGE) as $path) {
            $id = basename($path, '.php');
            $item = self::find($id);
            if ($item !== null) $items[$id] = $item;
        }
        return ['items' => $items, 'total' => count($files)];
    }

    public static function delete(string $id): bool
    {
        $path = self::path($id);
        if ($path === null || !SiteLock::acquire()) return false;
        try {
            return is_file($path) && @unlink($path);
        } finally {
            SiteLock::release();
        }
    }

    public static function prune(): void
    {
        if (!is_dir(self::dir()) || !SiteLock::acquire()) return;
        try {
            foreach (glob(self::dir() . '*.php') ?: [] as $path) {
                $id = basename($path, '.php');
                if (self::path($id) !== null && (int)substr($id, 0, 10) <= time() - self::RETENTION) {
                    if (!@unlink($path)) error_log('deeno inquiries: expired inquiry could not be removed');
                }
            }
        } finally {
            SiteLock::release();
        }
    }
}

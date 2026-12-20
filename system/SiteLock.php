<?php
declare(strict_types=1);

/** Координирует записи CMS и создание резервной копии на одном сайте. */
final class SiteLock
{
    private static $handle = null;
    private static int $depth = 0;

    public static function acquire(): bool
    {
        if (self::$depth > 0) {
            self::$depth++;
            return true;
        }

        $root = defined('ROOT_DIR') ? ROOT_DIR : dirname(__DIR__);
        $handle = @fopen($root . '/system/.site-write.lock', 'c');
        if ($handle === false) return false;
        if (!@flock($handle, LOCK_EX)) {
            fclose($handle);
            return false;
        }
        self::$handle = $handle;
        self::$depth = 1;
        return true;
    }

    public static function release(): void
    {
        if (self::$depth === 0 || --self::$depth > 0) return;
        fclose(self::$handle);
        self::$handle = null;
    }
}

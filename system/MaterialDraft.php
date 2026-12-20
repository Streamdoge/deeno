<?php
declare(strict_types=1);

/** One server-side working copy and one review link per material. */
final class MaterialDraft
{
    public static function valid(string $type, string $file): bool
    {
        return in_array($type, ['post', 'page'], true)
            && preg_match('/^[\w\-.]+\.md$/u', $file) && !str_contains($file, '..');
    }

    public static function path(string $type, string $file): string
    {
        return ROOT_DIR . '/content/working/' . $type . 's/' . $file . '.php';
    }

    public static function read(string $type, string $file): array
    {
        if (!self::valid($type, $file)) return [];
        $path = self::path($type, $file);
        return is_file($path) ? (DataFile::read($path) ?? ['damaged' => true]) : [];
    }

    public static function write(string $type, string $file, array $data): bool
    {
        if (!self::valid($type, $file)) return false;
        $path = self::path($type, $file);
        if ($data === []) return !is_file($path) || @unlink($path);
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) return false;
        return DataFile::write($path, $data);
    }

    public static function version(array $state): string
    {
        return isset($state['draft']) ? hash('sha256', serialize($state['draft'])) : '';
    }

    public static function prune(): void
    {
        if (!SiteLock::acquire()) return;
        try {
            foreach (['post', 'page'] as $type) {
                foreach (glob(ROOT_DIR . '/content/working/' . $type . 's/*.md.php') ?: [] as $path) {
                    $file = basename($path, '.php');
                    $state = self::read($type, $file);
                    if (isset($state['share']) && $state['share']['expires'] <= time()) {
                        unset($state['share']);
                        self::write($type, $file, $state);
                    }
                }
            }
        } finally { SiteLock::release(); }
    }

    public static function shared(string $type, string $file, string $token): ?string
    {
        if (!self::valid($type, $file) || !preg_match('/^[a-f0-9]{64}$/', $token)) return null;
        if (!is_file(ROOT_DIR . '/content/' . $type . 's/' . $file)) return null;
        $share = self::read($type, $file)['share'] ?? [];
        if (($share['expires'] ?? 0) <= time() || !hash_equals((string)($share['token'] ?? ''), $token)) return null;
        return is_string($share['raw'] ?? null) ? $share['raw'] : null;
    }
}

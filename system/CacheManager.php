<?php
declare(strict_types=1);

/**
 * Файловый кэш: индексы данных и полностраничный HTML-кэш.
 * Формат — PHP-файлы с `return [...]`: их подхватывает OPcache, чтение почти бесплатно.
 * Актуальность проверяется подписью содержимого (signature), TTL не нужен:
 * изменился контент — изменилась подпись — кэш пересобрался.
 */
class CacheManager
{
    private string $cacheDir;
    private bool $enabled;

    public function __construct(array $config)
    {
        $root = defined('ROOT_DIR') ? ROOT_DIR : dirname(__DIR__);
        $this->cacheDir = $root . '/cache/';
        $this->enabled  = (bool)($config['cache_enabled'] ?? true);
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /** Данные по ключу, если подпись совпадает. Иначе null. */
    public function get(string $key, string $signature): mixed
    {
        if (!$this->enabled) return null;
        $data = $this->read($this->cacheDir . $key . '.php');
        return ($data !== null && $data['sig'] === $signature) ? $data['data'] : null;
    }

    public function set(string $key, string $signature, mixed $data): void
    {
        if (!$this->enabled) return;
        $this->write($this->cacheDir . $key . '.php', ['sig' => $signature, 'data' => $data]);
    }

    /** Кэшированная страница: ['status' => int, 'html' => string] или null. */
    public function getPage(string $uri, string $signature): ?array
    {
        if (!$this->enabled) return null;
        $data = $this->read($this->pageFile($uri));
        if ($data === null || $data['sig'] !== $signature || !is_array($data['data'])
            || !is_int($data['data']['status'] ?? null) || !is_string($data['data']['html'] ?? null)) return null;
        return $data['data'];
    }

    public function setPage(string $uri, string $signature, int $status, string $html): void
    {
        if (!$this->enabled) return;
        $this->write($this->pageFile($uri), [
            'sig'  => $signature,
            'data' => ['status' => $status, 'html' => $html],
        ]);
    }

    /** Удалить давно не пересобираемые HTML-копии, включая устаревшие адреса. */
    public function pruneStalePages(): int
    {
        $removed = 0;
        $before = time() - 7 * 86400;
        foreach (glob($this->cacheDir . 'pages/*.php') ?: [] as $file) {
            $mtime = @filemtime($file);
            if ($mtime !== false && $mtime < $before && @unlink($file)) $removed++;
        }
        return $removed;
    }

    // ----------------------------------------------------------------

    private function pageFile(string $uri): string
    {
        return $this->cacheDir . 'pages/' . md5($uri) . '.php';
    }

    private function read(string $file): ?array
    {
        if (!is_file($file)) return null;
        ob_start();
        try {
            $data = @include $file;
        } catch (Throwable $e) {
            error_log('deeno cache: invalid cache file ' . basename($file));
            return null;
        } finally {
            ob_end_clean();
        }
        if (!is_array($data) || !array_key_exists('sig', $data) || !array_key_exists('data', $data)) {
            return null;
        }
        return $data;
    }

    private function write(string $file, array $payload): void
    {
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $code = '<?php return ' . var_export($payload, true) . ';';
        if (DataFile::writeText($file, $code) && function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }
    }
}

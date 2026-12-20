<?php
declare(strict_types=1);

/**
 * 301-редиректы при смене slug/категории (хранятся в /system/redirects.json).
 * Записи добавляет админка при сохранении поста/страницы с новым URL;
 * Router проверяет карту перед отдачей 404.
 */
class RedirectManager
{
    private string $file;

    public function __construct()
    {
        $root = defined('ROOT_DIR') ? ROOT_DIR : dirname(__DIR__);
        $this->file = $root . '/system/redirects.json';
    }

    /** Куда ведёт путь (нормализованный, со слешами по краям) или null */
    public function find(string $path): ?string
    {
        $map    = $this->load();
        $path = $this->normalize($path);
        $target = $map[$path] ?? null;
        if (is_string($target)) return $target;
        // При переносе раздела все его ранее выданные страницы списка
        // переходят вместе с ним, без отдельной записи на каждый номер.
        if (preg_match('~^(.+/)page/(\d+)/$~D', $path, $match)) {
            $target = $map[$match[1]] ?? null;
            if (is_string($target)) return rtrim($target, '/') . '/page/' . $match[2] . '/';
        }
        return null;
    }

    /** Добавить редирект old → new (с расплетением цепочек и защитой от циклов). */
    public function add(string $old, string $new): void
    {
        $this->addMany([$old => $new]);
    }

    /** Применить пакет ссылок и вернуть прежнюю карту при отказе основной операции. */
    public function addMany(array $changes, ?callable $commit = null): bool
    {
        if ($changes === []) return $commit === null || $commit();
        $lock = @fopen($this->file . '.lock', 'c');
        if ($lock === false) return false;
        try {
            if (!flock($lock, LOCK_EX)) return false;
            $exists = is_file($this->file);
            $raw = $exists ? @file_get_contents($this->file) : null;
            if ($raw === false) return false;
            $map = $exists ? json_decode($raw, true) : [];
            if (!is_array($map)) return false;
            foreach ($changes as $old => $new) {
                $old = $this->normalize((string)$old);
                $new = $this->normalize($new);
                if ($old === $new) continue;
                foreach ($map as $from => $to) {
                    if ($to === $old) $map[$from] = $new;
                }
                $map[$old] = $new;
                unset($map[$new]);
            }
            $json = json_encode($map, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json === false || !DataFile::writeText($this->file, $json)) return false;
            if ($commit === null || $commit()) return true;
            if ($exists) {
                if (!DataFile::writeText($this->file, $raw)) error_log('deeno redirects: rollback failed');
            } elseif (!@unlink($this->file)) {
                error_log('deeno redirects: rollback failed');
            }
            return false;
        } finally {
            fclose($lock);
        }
    }

    // ----------------------------------------------------------------

    private function load(): array
    {
        if (!is_file($this->file)) return [];
        $map = json_decode((string)@file_get_contents($this->file), true);
        return is_array($map) ? $map : [];
    }

    /** Нормализация: /path/ — со слешами в начале и в конце */
    private function normalize(string $path): string
    {
        $path = '/' . trim($path, '/');
        return $path === '/' ? '/' : $path . '/';
    }
}

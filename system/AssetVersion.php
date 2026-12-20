<?php
declare(strict_types=1);

/** Единая версия статического файла по его содержимому. */
final class AssetVersion
{
    public static function url(string $url, string $path): string
    {
        $hash = @hash_file('sha256', $path);
        return $hash === false ? $url : $url . '?v=' . substr($hash, 0, 12);
    }
}

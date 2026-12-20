<?php
declare(strict_types=1);

defined('FFC_ADMIN') or exit;

require_once __DIR__ . '/ArchiveInstaller.php';

/**
 * Установка плагинов из ZIP.
 * Вся работа с архивом — в ArchiveInstaller (там же защита от zip slip);
 * здесь только специфика плагинов: манифест, каталог и тексты.
 */
class PluginInstaller extends ArchiveInstaller
{
    protected function manifestName(): string { return 'plugin.json'; }
    protected function dirName(): string      { return 'plugins'; }

    protected function validPackage(string $dir): bool { return is_file($dir . '/plugin.php'); }

    protected function beforeInstall(string $name): bool
    {
        $base = ROOT_DIR . '/config';
        [$config, $path] = DataFile::readWithLegacy($base);
        if ($path === null) return true;
        if ($config === null) return false;
        if (!in_array($name, (array)($config['plugins'] ?? []), true)) return true;
        return DataFile::update($base, function (array $current) use ($name): array {
            $current['plugins'] = array_values(array_diff((array)($current['plugins'] ?? []), [$name]));
            return $current;
        });
    }


    protected function errNoManifest(): string
    {
        return Lang::t('В архиве нет plugin.json — это не плагин deeno.');
    }

    protected function errAlreadyExists(string $name): string
    {
        return sprintf(Lang::t('Плагин «%s» уже установлен. Сначала удалите его.'), $name);
    }

    protected function errNoName(): string
    {
        return Lang::t('Не удалось определить имя плагина.');
    }

    protected function errCannotInstall(): string
    {
        return Lang::t('Не удалось установить файлы плагина.');
    }
}

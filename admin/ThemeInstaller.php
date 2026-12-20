<?php
declare(strict_types=1);

defined('FFC_ADMIN') or exit;

require_once __DIR__ . '/ArchiveInstaller.php';

/**
 * Установка тем из ZIP и список установленных тем.
 * Вся работа с архивом — в ArchiveInstaller (там же защита от zip slip);
 * здесь только специфика тем: манифест, каталог, тексты и список для
 * страницы «Темы».
 */
class ThemeInstaller extends ArchiveInstaller
{
    protected function manifestName(): string { return 'theme.json'; }
    protected function dirName(): string      { return 'themes'; }

    protected function validPackage(string $dir): bool
    {
        if (!is_file($dir . '/assets/style.css') && !is_file($dir . '/style.css')) return false;
        foreach (['index', 'post', 'page', '404'] as $template) {
            if (!is_file($dir . '/' . $template . '.php')
                && !is_file($this->baseDir . 'default/' . $template . '.php')) return false;
        }
        return true;
    }

    public function isValid(string $name): bool
    {
        if (!preg_match('/^[a-z0-9][a-z0-9_-]*$/', $name)) return false;
        $dir = $this->baseDir . $name;
        $meta = json_decode((string)@file_get_contents($dir . '/theme.json'), true);
        return is_array($meta) && is_string($meta['name'] ?? null) && trim($meta['name']) !== '' && $this->validPackage($dir);
    }

    protected function errNoManifest(): string
    {
        return Lang::t('В архиве нет theme.json — это не тема deeno.');
    }

    protected function errAlreadyExists(string $name): string
    {
        return sprintf(Lang::t('Тема «%s» уже установлена. Сначала удалите её.'), $name);
    }

    protected function errNoName(): string
    {
        return Lang::t('Не удалось определить имя темы.');
    }

    protected function errCannotInstall(): string
    {
        return Lang::t('Не удалось установить файлы темы.');
    }

    /** Список тем с метаданными из theme.json */
    public function all(string $activeName): array
    {
        $themes = [];
        foreach (glob($this->baseDir . '*', GLOB_ONLYDIR) ?: [] as $dir) {
            $name = basename($dir);
            $meta = [];
            if (is_file($dir . '/theme.json')) {
                $decoded = json_decode((string)@file_get_contents($dir . '/theme.json'), true);
                $meta = is_array($decoded) ? $decoded : [];
            }
            $themes[] = [
                'dir'         => $name,
                'valid'       => $this->isValid($name),
                'name'        => is_string($meta['name'] ?? null) ? $meta['name'] : $name,
                'version'     => is_string($meta['version'] ?? null) ? $meta['version'] : '',
                'author'      => is_string($meta['author'] ?? null) ? $meta['author'] : '',
                'description' => is_string($meta['description'] ?? null) ? $meta['description'] : '',
                'screenshot'  => is_file($dir . '/screenshot.png') ? '/themes/' . $name . '/screenshot.png' : '',
                'active'      => $name === $activeName,
                'isDefault'   => $name === ThemeManager::FALLBACK_THEME,
            ];
        }
        usort($themes, fn($a, $b) => [$b['active'], $a['dir']] <=> [$a['active'], $b['dir']]);
        return $themes;
    }
}

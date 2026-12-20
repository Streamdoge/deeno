<?php
declare(strict_types=1);

/**
 * Загрузка шаблонов активной темы и рендер страниц.
 * Наследование: если в активной теме нет нужного шаблона, берётся
 * одноимённый из темы default. Минимальная тема — theme.json + style.css.
 */
class ThemeManager
{
    public const FALLBACK_THEME = 'default';

    private string $themeName;
    private string $themeDir;
    private string $defaultDir;
    private string $themeUrl;

    public function __construct(array $config)
    {
        $root             = defined('ROOT_DIR') ? ROOT_DIR : dirname(__DIR__);
        $this->themeName  = (string)($config['theme'] ?? self::FALLBACK_THEME);
        if (!preg_match('/^[a-z0-9_-]+$/', $this->themeName) || !is_dir($root . '/themes/' . $this->themeName)) {
            $this->themeName = self::FALLBACK_THEME;
        }
        $this->themeDir   = $root . '/themes/' . $this->themeName . '/';
        $this->defaultDir = $root . '/themes/' . self::FALLBACK_THEME . '/';
        $siteUrl          = rtrim((string)($config['site_url'] ?? ''), '/');
        $this->themeUrl   = $siteUrl . '/themes/' . $this->themeName;
    }

    /**
     * Объект $theme для шаблонов.
     */
    public function themeObject(): object
    {
        $themeUrl = $this->themeUrl;
        $themeDir = $this->themeDir;
        return new class($themeUrl, $themeDir, $this->defaultDir) {
            public string $url;
            private string $dir;
            private string $defaultDir;
            public function __construct(string $url, string $dir, string $defaultDir) {
                $this->url = $url;
                $this->dir = $dir;
                $this->defaultDir = $defaultDir;
            }
            /** Версия ресурса меняется при изменении его содержимого. */
            public function asset(string $file): string {
                $rel = ltrim($file, '/');
                $path = $this->dir . 'assets/' . $rel;
                $url = $this->url . '/assets/' . $rel;
                if (!is_file($path) && $rel === 'style.css' && is_file($this->dir . $rel)) {
                    $path = $this->dir . $rel;
                    $url = $this->url . '/' . $rel;
                } elseif (!is_file($path) && is_file($this->defaultDir . 'assets/' . $rel)) {
                    $path = $this->defaultDir . 'assets/' . $rel;
                    $url = dirname($this->url) . '/default/assets/' . $rel;
                }
                return AssetVersion::url($url, $path);
            }
        };
    }

    /**
     * Путь к файлу шаблона с учётом наследования от default.
     *
     * Имя шаблона — только простое имя файла. Значение приходит в том числе
     * из поля «Шаблон» редактора (frontmatter `template`), то есть его задаёт
     * автор поста; без проверки `../../install` заставил бы require подключить
     * посторонний .php из дерева проекта. Подкаталоги запрещены сознательно:
     * ими не пользуется ни одна тема, а при необходимости правило расширяется
     * до «разрешить /, запретить .. и ведущий слэш».
     */
    public function resolve(string $template): ?string
    {
        if (!preg_match('/^[a-z0-9_-]+$/i', $template)) return null;

        $file = $this->themeDir . $template . '.php';
        if (is_file($file)) return $file;

        $fallback = $this->defaultDir . $template . '.php';
        return is_file($fallback) ? $fallback : null;
    }

    /** Допустимые шаблоны для материала указанного типа. */
    public function contentTemplates(string $type): array
    {
        $templates = [$type];
        foreach ($this->signatureDirs() as $dir) {
            foreach (glob($dir . '*.php') ?: [] as $file) {
                $name = basename($file, '.php');
                if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]*$/', $name)
                    || in_array($name, ['index', 'layout', '404', 'post', 'page'], true)) continue;
                $templates[] = $name;
            }
        }
        return array_values(array_unique($templates));
    }

    public function contentTemplate(string $requested, string $type): string
    {
        return in_array($requested, $this->contentTemplates($type), true) ? $requested : $type;
    }

    /**
     * Рендер шаблона темы.
     * $template — имя файла без .php (index, post, page, 404)
     * $vars — переменные для шаблона
     */
    public function render(string $template, array $vars = []): void
    {
        $file = $this->resolve($template);
        if ($file === null) {
            http_response_code(500);
            echo 'Theme is broken: no templates found.';
            return;
        }

        // Передаём переменные в область видимости шаблона
        extract($vars, EXTR_SKIP);

        $layoutFile  = $this->resolve('layout');
        $contentFile = $file;

        if ($layoutFile !== null) {
            // layout.php включает $contentFile через require
            require $layoutFile;
        } else {
            require $file;
        }
    }

    /**
     * Рендер только части контента (без layout), возвращает строку.
     */
    public function renderPartial(string $template, array $vars = []): string
    {
        $file = $this->resolve($template);
        if ($file === null) return '';

        extract($vars, EXTR_SKIP);
        ob_start();
        require $file;
        return ob_get_clean() ?: '';
    }

    public function themeDir(): string
    {
        return $this->themeDir;
    }

    /**
     * Каталоги, чьи шаблоны влияют на вывод (для подписи кэша страниц):
     * активная тема + default (наследование).
     */
    public function signatureDirs(): array
    {
        return array_values(array_unique([$this->themeDir, $this->defaultDir]));
    }
}

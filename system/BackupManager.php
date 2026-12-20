<?php
declare(strict_types=1);

/**
 * Полный ZIP-снимок работающего сайта, включая код и статистику.
 * Временные файлы, активные сессии, пересобираемый кэш и архивы исключаются.
 */
class BackupManager
{
    private const INCLUDE_DIRS  = ['content', 'media', 'users', 'themes', 'plugins', 'system', 'admin'];
    private const MANIFEST = 'deeno-backup-manifest.json';
    private const INCLUDE_FILES = [
        'config.php', 'config.json', 'index.php', 'install.php', '.htaccess',
        'nginx.conf.example', 'composer.json', 'config.sample.json', 'LICENSE',
    ];

    /** Расписание автобэкапа: ключ настройки => интервал в секундах */
    public const SCHEDULES = [
        'off'     => 0,
        'daily'   => 86400,
        'weekly'  => 604800,
        'monthly' => 2592000,
    ];

    /** Сколько архивов держать по умолчанию (0 — не удалять ничего) */
    public const DEFAULT_KEEP = 7;

    private array $config;
    private string $root;
    private string $backupsDir;
    /** Старое место внутри сайта: оттуда читаем, но новые архивы туда не пишем */
    private string $legacyDir;

    public function __construct(array $config = [])
    {
        $this->config     = $config;
        $this->root       = (defined('ROOT_DIR') ? ROOT_DIR : dirname(__DIR__)) . '/';
        $this->legacyDir  = $this->root . 'backups/';
        $this->backupsDir = $this->resolveDir($config);
    }

    /** Где сейчас лежат архивы (показывается в админке) */
    public function dir(): string
    {
        return $this->backupsDir;
    }

    /** Legacy ZIP files in the website directory may be served by a front-end web server. */
    public function hasLegacyArchives(): bool
    {
        return (glob($this->legacyDir . '*.zip') ?: []) !== [];
    }

    /** Хранилище вне сайта? (в админке подсказываем, что так безопаснее) */
    public function isOutsideWebRoot(): bool
    {
        return rtrim($this->backupsDir, '/') !== rtrim($this->legacyDir, '/');
    }

    /**
     * Выбрать каталог для архивов.
     *
     * Архив с users/ и config.php не должен лежать в веб-корне: на хостингах,
     * где статику отдаёт nginx мимо Apache, deny-правила из .htaccess к .zip
     * не применяются, и файл скачивается по прямой ссылке. Поэтому по умолчанию
     * уходим выше docroot — в домашний каталог аккаунта, который веб не отдаёт.
     *
     * Порядок: явная настройка → домашний каталог → старое место (фоллбэк).
     * «На уровень выше» вслепую подниматься нельзя: у cPanel родитель сайта —
     * это public_html, то есть docroot основного домена.
     */
    private function resolveDir(array $config): string
    {
        foreach ($this->candidates($config) as $dir) {
            $dir = rtrim($dir, '/') . '/';
            $resolved = realpath($dir);
            if ($resolved === false) {
                $parent = realpath(dirname(rtrim($dir, '/')));
                if ($parent === false) continue;
                $resolved = $parent . '/' . basename(rtrim($dir, '/'));
            }
            $webRoot = rtrim((string)(realpath($this->root) ?: $this->root), '/') . '/';
            if (str_starts_with(rtrim($resolved, '/') . '/', $webRoot)) continue;
            // Каталог НЕ создаём: конструктор вызывается на каждой странице
            // админки (виджет «Последний бэкап»), и пустая папка появлялась бы
            // в домашнем каталоге даже у тех, кто бэкапы ни разу не делал.
            // Достаточно убедиться, что запись возможна; создаст его create().
            if (is_dir($dir) ? is_writable($dir) : is_writable(dirname(rtrim($dir, '/')))) {
                return $dir;
            }
        }
        return $this->legacyDir;
    }

    /** @return string[] пути-кандидаты в порядке предпочтения */
    private function candidates(array $config): array
    {
        $list = [];

        $custom = trim((string)($config['backups_dir'] ?? ''));
        if ($custom !== '') {
            $list[] = $custom;
        }

        // Имя каталога привязано к сайту: на одном аккаунте может быть
        // несколько установок deeno, их архивы не должны смешиваться.
        $suffix = 'deeno-backups-' . substr(md5($this->root), 0, 8);

        $home = getenv('HOME') ?: (string)($_SERVER['HOME'] ?? '');
        if ($home === '' && function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
            $info = @posix_getpwuid(posix_geteuid());
            $home = is_array($info) ? (string)($info['dir'] ?? '') : '';
        }
        if ($home !== '') {
            $list[] = rtrim($home, '/') . '/' . $suffix;
        }

        // Запасной способ определить дом аккаунта, когда HOME недоступен
        // (частый случай под PHP-FPM): всё, что до /public_html/ или /www/.
        foreach (['/public_html/', '/www/', '/htdocs/'] as $marker) {
            $pos = strpos($this->root, $marker);
            if ($pos !== false) {
                $list[] = substr($this->root, 0, $pos) . '/' . $suffix;
                break;
            }
        }

        return $list;
    }

    /** Положить deny-правила рядом с архивами — вдруг каталог всё же в вебе */
    private function protect(string $dir): void
    {
        $file = $dir . '.htaccess';
        if (is_file($file)) return;
        @file_put_contents($file,
            "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\n  Order Allow,Deny\n  Deny from all\n</IfModule>\n");
    }

    /**
     * Создать бэкап. Возвращает ['file' => имя] или ['error' => текст].
     */
    public function create(): array
    {
        if (!SiteLock::acquire()) return $this->recordResult(['error' => 'Не удалось заблокировать данные сайта.']);
        try {
            return $this->recordResult($this->createLocked());
        } finally {
            SiteLock::release();
        }
    }

    private function createLocked(): array
    {
        if (!class_exists('ZipArchive')) {
            return ['error' => 'Расширение PHP zip не установлено на сервере.'];
        }
        if (!$this->isOutsideWebRoot()) {
            return ['error' => 'Нет безопасного каталога бэкапов вне корня сайта.'];
        }
        // Каталог создаётся здесь, а не в конструкторе: пустая папка не должна
        // появляться у тех, кто бэкапы не делает (см. resolveDir).
        if (!is_dir($this->backupsDir) && !@mkdir($this->backupsDir, 0700, true)) {
            return ['error' => 'Нет прав на запись в каталог бэкапов.'];
        }
        $this->protect($this->backupsDir);

        // Имя содержит случайный суффикс: на хостингах, где статику отдаёт nginx
        // мимо Apache, .htaccess в /backups/ не применяется, и архив с
        // предсказуемым именем (backup-ДАТА-ВРЕМЯ.zip) скачивается перебором.
        // 12 hex-символов делают адрес неугадываемым; deny-правила остаются
        // первой линией защиты, это — вторая.
        $name = 'backup-' . date('Y-m-d-His') . '-' . bin2hex(random_bytes(6)) . '.zip';
        $path = $this->backupsDir . $name;

        $tmp = $path . '.tmp';
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            return ['error' => 'Не удалось создать ZIP-файл.'];
        }

        try {
            [$actualConfig] = DataFile::readWithLegacy($this->root . 'config');
            if ($actualConfig === null) throw new RuntimeException('Конфигурация повреждена или отсутствует.');
            $files = [];
            foreach (self::INCLUDE_FILES as $file) {
                if (is_file($this->root . $file)) $this->addFile($zip, $this->root . $file, $file, $files);
            }
            if (!isset($files['config.php']) && !isset($files['config.json'])) {
                throw new RuntimeException('Конфигурация отсутствует.');
            }

            foreach (self::INCLUDE_DIRS as $dir) {
                $this->addDir($zip, $this->root . $dir, $dir, $files);
            }
            $this->addStats($zip, $files);
            if (!empty($actualConfig['installed'])) {
                $required = ['index.php', 'admin/index.php', 'system/Router.php', 'system/version.php',
                    'themes/default/index.php', 'themes/' . ($actualConfig['theme'] ?? 'default') . '/theme.json'];
                foreach ((array)($actualConfig['plugins'] ?? []) as $plugin) {
                    $required[] = 'plugins/' . $plugin . '/plugin.json';
                    $required[] = 'plugins/' . $plugin . '/plugin.php';
                }
                foreach ($required as $requiredFile) {
                    if (!array_key_exists($requiredFile, $files)) {
                        throw new RuntimeException('Отсутствует обязательный файл сайта: ' . $requiredFile);
                    }
                }
            }

            $manifest = json_encode(['version' => 2, 'build' => defined('DEENO_VERSION') ? DEENO_VERSION : '',
                'files' => $files], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if (!$zip->addFromString(self::MANIFEST, $manifest)) {
                throw new RuntimeException('Не удалось добавить манифест.');
            }

            if (!$zip->close()) {
                throw new RuntimeException('Не удалось записать ZIP.');
            }
            if (!$this->verifyArchive($tmp, true)) {
                throw new RuntimeException('Не удалось проверить ZIP.');
            }
            if (!@chmod($tmp, 0600) || !@rename($tmp, $path)) {
                throw new RuntimeException('Не удалось сохранить ZIP.');
            }
        } catch (Throwable $e) {
            unset($zip, $check);
            @unlink($tmp);
            error_log('deeno backup: ' . $e->getMessage());
            return ['error' => 'Не удалось создать полный ZIP-архив.'];
        }

        $this->prune($name);
        return ['file' => $name];
    }

    private function recordResult(array $result): array
    {
        DataFile::write($this->root . 'system/logs/backup-status.php', $result + ['time' => time()]);
        return $result;
    }

    public function lastError(): string
    {
        $status = DataFile::read($this->root . 'system/logs/backup-status.php');
        return (string)($status['error'] ?? '');
    }

    // ----------------------------------------------------------------
    // Расписание
    // ----------------------------------------------------------------

    /** Выбранное расписание из настроек ('off', если задано что-то незнакомое) */
    public function schedule(): string
    {
        $value = (string)($this->config['backup_schedule'] ?? 'off');
        return isset(self::SCHEDULES[$value]) ? $value : 'off';
    }

    /** Сколько архивов хранить: 0 — не удалять */
    public function keep(): int
    {
        $keep = $this->config['backups_keep'] ?? self::DEFAULT_KEEP;
        return max(0, min(100, (int)$keep));
    }

    /**
     * Пора ли делать автобэкап. Смотрим на время последнего архива, а не на
     * отметку в конфиге: файлы и есть состояние, а конфиг тогда пришлось бы
     * переписывать на каждый запрос админки.
     */
    public function scheduleDue(): bool
    {
        $interval = self::SCHEDULES[$this->schedule()];
        if ($interval === 0) {
            return false;
        }
        $last = 0;
        foreach ($this->all() as $item) {
            if (empty($item['verified'])) continue;
            $last = (int)$item['mtime'];
            break;
        }
        return time() - $last >= $interval;
    }

    /**
     * Сделать автобэкап, если пора, и подчистить старые.
     *
     * Возвращает ['file' => имя] при создании, ['skipped' => true] когда не
     * пора, ['error' => текст] при неудаче. Вызывается из админки при заходе
     * и из system/cron.php — на хостингах без крона первое остаётся
     * единственным способом, поэтому оно и есть основной путь.
     *
     * Параллельные запросы разводит файл-замок: без него два одновременных
     * захода в панель сделали бы два архива подряд.
     */
    public function runScheduled(): array
    {
        if (!$this->scheduleDue()) {
            return ['skipped' => true];
        }
        if (!is_dir($this->backupsDir) && !@mkdir($this->backupsDir, 0700, true)) {
            return $this->recordResult(['error' => 'Нет прав на запись в каталог бэкапов.']);
        }
        $lock = $this->backupsDir . '.auto.lock';
        $fh   = @fopen($lock, 'c');
        if ($fh === false) {
            return $this->recordResult(['error' => 'Нет прав на запись в каталог бэкапов.']);
        }
        if (!flock($fh, LOCK_EX | LOCK_NB)) {
            fclose($fh);
            return ['skipped' => true];   // другой запрос уже занят этим
        }
        // Проверяем ещё раз под замком: пока ждали, сосед мог всё сделать
        if (!$this->scheduleDue()) {
            flock($fh, LOCK_UN);
            fclose($fh);
            return ['skipped' => true];
        }

        $result = $this->create();
        flock($fh, LOCK_UN);
        fclose($fh);

        return $result;
    }

    /**
     * Удалить самые старые архивы сверх лимита. Ротация нужна ровно потому,
     * что автобэкап иначе забьёт диск; ручные архивы участвуют наравне —
     * иначе лимит ничего не ограничивает.
     *
     * @return int сколько файлов удалено
     */
    public function prune(string $justCreated = ''): int
    {
        $keep = $this->keep();
        if ($keep === 0) {
            return 0;
        }
        $all = array_values(array_filter($this->all(), fn(array $item) => $item['verified']));
        if ($justCreated !== '') {
            foreach ($all as $index => $item) {
                if ($item['name'] !== $justCreated) continue;
                array_splice($all, $index, 1);
                array_unshift($all, $item);
                break;
            }
        }
        $extra = array_slice($all, $keep);
        $removed = 0;
        foreach ($extra as $item) {
            if ($this->delete((string)$item['name'])) {
                $removed++;
            }
        }
        return $removed;
    }

    /**
     * Список бэкапов: [name, size, mtime], новые сверху.
     * Смотрим и в старом каталоге сайта: после переезда хранилища архивы,
     * созданные до обновления, должны остаться видимыми и скачиваемыми.
     */
    public function all(): array
    {
        $items = [];
        $seen  = [];
        foreach ($this->searchDirs() as $dir) {
            foreach (glob($dir . 'backup-*.zip') ?: [] as $path) {
                $name = basename($path);
                if (isset($seen[$name])) continue;   // активный каталог приоритетнее
                $seen[$name] = true;
                $items[] = [
                    'name'  => $name,
                    'size'  => (int)@filesize($path),
                    'mtime' => (int)@filemtime($path),
                    'verified' => $this->verifyArchive($path),
                ];
            }
        }
        usort($items, fn($a, $b) => $b['mtime'] <=> $a['mtime']);
        return $items;
    }

    /** Абсолютный путь для скачивания (с валидацией имени) */
    public function path(string $name): ?string
    {
        // Старые архивы (без случайного суффикса) тоже должны скачиваться
        if (!preg_match('/^backup-[\d-]+(?:-[0-9a-f]{12})?\.zip$/', $name)) return null;
        foreach ($this->searchDirs() as $dir) {
            if (is_file($dir . $name)) return $dir . $name;
        }
        return null;
    }

    /** Каталоги, где могут лежать архивы: активный, затем старый внутри сайта */
    private function searchDirs(): array
    {
        $dirs = [$this->backupsDir];
        if ($this->isOutsideWebRoot()) $dirs[] = $this->legacyDir;
        return $dirs;
    }

    public function delete(string $name): bool
    {
        $path = $this->path($name);
        return $path !== null && @unlink($path);
    }

    // ----------------------------------------------------------------

    private function addDir(ZipArchive $zip, string $dir, string $local, array &$files): void
    {
        if (!is_dir($dir)) return;

        $entries = new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS);
        $entries = new RecursiveCallbackFilterIterator($entries, function (SplFileInfo $entry) use ($local): bool {
            return !($local === 'system' && $entry->getPathname() === $this->root . 'system/sessions');
        });
        $items = new RecursiveIteratorIterator(
            $entries,
            RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($items as $item) {
            /** @var SplFileInfo $item */
            $rel = $local . '/' . substr($item->getPathname(), strlen($dir) + 1);
            if ($item->isLink()) throw new RuntimeException('Символьная ссылка в данных резервного копирования.');
            if ($item->isDir()) {
                if (!$zip->addEmptyDir($rel)) throw new RuntimeException('Не удалось добавить каталог в ZIP.');
            } else {
                if (str_ends_with($rel, '.lock') || str_ends_with($rel, '.tmp')) continue;
                $this->addFile($zip, $item->getPathname(), $rel, $files);
            }
        }
    }

    private function addFile(ZipArchive $zip, string $path, string $name, array &$files): void
    {
        // Долговременные токены входа — тоже сеансы, их нельзя восстановить из старой копии.
        if (preg_match('~^users/[a-zA-Z0-9_-]+\.(php|json)$~', $name, $match)) {
            $user = DataFile::read($path);
            if ($user === null) throw new RuntimeException('Не удалось прочитать профиль пользователя.');
            if (isset($user['remember'])) $user['remember'] = [];
            $data = DataFile::encode($user, $match[1] === 'php');
            if ($data === null || !$zip->addFromString($name, $data)) {
                throw new RuntimeException('Не удалось добавить профиль пользователя в ZIP.');
            }
            $files[$name] = hash('sha256', $data);
            return;
        }
        if (str_starts_with($name, 'system/logs/') || str_starts_with($name, 'cache/stats')
            || str_starts_with($name, 'system/security-data')) {
            $data = @file_get_contents($path);
            if ($data === false || !$zip->addFromString($name, $data)) {
                throw new RuntimeException('Не удалось прочитать файл для ZIP.');
            }
            $files[$name] = hash('sha256', $data);
            return;
        }
        $hash = @hash_file('sha256', $path);
        if ($hash === false || !$zip->addFile($path, $name)) {
            throw new RuntimeException('Не удалось прочитать файл для ZIP.');
        }
        $files[$name] = $hash;
    }

    private function addStats(ZipArchive $zip, array &$files): void
    {
        $cache = $this->root . 'cache/';
        if (!is_dir($cache)) return;
        $lock = @fopen($cache . 'stats.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            if ($lock !== false) fclose($lock);
            throw new RuntimeException('Не удалось заблокировать статистику.');
        }
        try {
            $names = array_merge(['stats.php', 'stats.json', 'stats-raw.log'], array_map('basename', glob($cache . 'stats-raw.log.*.merging') ?: []));
            foreach ($names as $name) {
                if (is_file($cache . $name)) $this->addFile($zip, $cache . $name, 'cache/' . $name, $files);
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Проверяем состав; при создании дополнительно читаем каждую запись и сверяем хеш. */
    public function verifyArchive(string $path, bool $full = false): bool
    {
        if (!class_exists('ZipArchive') || !is_file($path) || (int)@filesize($path) === 0) return false;
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CHECKCONS) !== true) return false;
        try {
            $manifest = json_decode((string)$zip->getFromName(self::MANIFEST), true);
            $files = $manifest['files'] ?? null;
            if (($manifest['version'] ?? null) !== 2 || !is_array($files)
                || (!isset($files['config.php']) && !isset($files['config.json']))) return false;
            foreach ($files as $name => $hash) {
                if (!is_string($hash) || preg_match('/^[a-f0-9]{64}$/', $hash) !== 1
                    || $zip->locateName((string)$name) === false) return false;
                if (!$full) continue;
                $stream = $zip->getStream((string)$name);
                if ($stream === false) return false;
                $context = hash_init('sha256');
                hash_update_stream($context, $stream);
                fclose($stream);
                if (!hash_equals($hash, hash_final($context))) return false;
            }
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if ($name === false) return false;
                if ($name !== self::MANIFEST && !str_ends_with($name, '/') && !array_key_exists($name, $files)) return false;
            }
            return true;
        } finally {
            $zip->close();
        }
    }
}

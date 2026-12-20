<?php
declare(strict_types=1);

/**
 * Журнал действий в админке: кто, что и когда сделал.
 *
 * Пишется в `/system/logs/activity.log` построчно, одна запись — одна строка
 * JSON. Формат выбран ради двух вещей: дописать строку в конец файла дешевле
 * любой перезаписи (тот же приём, что в StatsManager), а разобрать её потом
 * можно без своего парсера. При 1 МБ файл уезжает в `activity.log.1` — как
 * `login.log` у Security; читаем оба, поэтому ротация не рвёт историю.
 *
 * Класс не знает про HTTP и сессии (правило 6 раздела 19 ТЗ): кто совершил
 * действие, ему сообщают снаружи — в админке это делает admin/index.php.
 */
final class ActivityLog
{
    /** Порог ротации: при превышении текущий журнал уходит в .1 */
    private const MAX_BYTES = 1048576;

    /** Сколько записей отдаёт page() за раз, если не сказано иное */
    public const PER_PAGE = 50;

    private string $dir;
    private string $file;
    private bool $enabled;
    private ?array $rows = null;

    /** @var array{user: string, role: string, ip: string} */
    private array $actor;

    /**
     * @param array $config  настройки сайта; `activity_log => false` выключает запись
     * @param array $actor   ['username' => …, 'role' => …] — кто действует
     * @param string $ip     адрес, с которого пришёл запрос («» — не записывать)
     */
    public function __construct(array $config = [], array $actor = [], string $ip = '')
    {
        $root = defined('ROOT_DIR') ? ROOT_DIR : dirname(__DIR__);
        $this->dir  = $root . '/system/logs/';
        $this->file = $this->dir . 'activity.log';
        // Ключа нет у установок до 1.2 — журнал включён, пока не выключили явно
        $this->enabled = !array_key_exists('activity_log', $config) || !empty($config['activity_log']);
        $this->actor = [
            'user' => (string)($actor['username'] ?? ''),
            'role' => (string)($actor['role'] ?? ''),
            'ip'   => $ip,
        ];
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Записать событие.
     *
     * @param string $event  идентификатор вида `post.saved` (см. eventLabels())
     * @param string $target что затронуто: имя файла, логин, название темы
     * @param array  $meta   мелочи для строки журнала (например, статус)
     */
    public function record(string $event, string $target = '', array $meta = []): void
    {
        if (!$this->enabled || $event === '') {
            return;
        }
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0755, true) && !is_dir($this->dir)) {
            error_log('deeno activity: cannot create journal directory');
            return;
        }
        $row = [
            'ts'     => time(),
            'user'   => $this->actor['user'],
            'role'   => $this->actor['role'],
            'ip'     => $this->actor['ip'],
            'event'  => $event,
            'target' => $target,
        ];
        // Пустые мелочи не пишем — строки журнала и так читают глазами
        $meta = array_filter($meta, static fn($v) => $v !== '' && $v !== null);
        if ($meta !== []) {
            $row['meta'] = $meta;
        }

        $line = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($line === false) {
            return;
        }
        $lock = @fopen($this->file . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            if ($lock !== false) fclose($lock);
            error_log('deeno activity: cannot lock journal');
            return;
        }
        try {
            clearstatcache();
            if (is_file($this->file) && (int)@filesize($this->file) > self::MAX_BYTES) {
                if (!@rename($this->file, $this->file . '.1')) error_log('deeno activity: rotation failed');
            }
            $bytes = $line . "\n";
            clearstatcache();
            $before = (int)@filesize($this->file);
            $written = @file_put_contents($this->file, $bytes, FILE_APPEND);
            if ($written !== strlen($bytes)) {
                if (is_int($written) && $written > 0) {
                    $file = @fopen($this->file, 'c');
                    if ($file !== false) { @ftruncate($file, $before); fclose($file); }
                }
                error_log('deeno activity: journal write failed');
            }
            $this->rows = null;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Страница записей, новые сверху.
     *
     * @param array $filter ['user' => логин, 'group' => префикс события, 'q' => подстрока]
     * @return array{rows: array<int, array>, total: int}
     */
    public function page(int $offset = 0, int $limit = self::PER_PAGE, array $filter = []): array
    {
        $rows = $this->read($filter);
        return [
            'rows'  => array_slice($rows, max(0, $offset), max(1, $limit)),
            'total' => count($rows),
        ];
    }

    /**
     * Логины, встречающиеся в журнале — для выпадающего фильтра.
     *
     * @return string[]
     */
    public function actors(): array
    {
        $seen = [];
        foreach ($this->read() as $row) {
            $u = (string)($row['user'] ?? '');
            if ($u !== '') {
                $seen[$u] = true;
            }
        }
        $list = array_map('strval', array_keys($seen));
        sort($list, SORT_NATURAL | SORT_FLAG_CASE);
        return $list;
    }

    /** Стереть журнал целиком (вместе с архивом ротации) */
    public function clear(): bool
    {
        if (!is_dir($this->dir)) return true;
        $lock = @fopen($this->file . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            if ($lock !== false) fclose($lock);
            return false;
        }
        try {
            $ok = true;
            foreach ([$this->file, $this->file . '.1'] as $path) {
                if (is_file($path) && !@unlink($path)) $ok = false;
            }
            $this->rows = null;
            return $ok;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Все записи, новые сверху, с наложенным фильтром.
     *
     * @return array<int, array>
     */
    private function read(array $filter = []): array
    {
        if ($this->rows === null) {
            $this->rows = [];
            $lock = @fopen($this->file . '.lock', 'c');
            if ($lock === false || !flock($lock, LOCK_SH)) {
                if ($lock !== false) fclose($lock);
                return [];
            }
            try {
                foreach ([$this->file, $this->file . '.1'] as $path) {
                    $lines = is_file($path) ? @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : false;
                    if ($lines === false) continue;
                    foreach (array_reverse($lines) as $line) {
                        $row = json_decode($line, true);
                        if (is_array($row) && isset($row['event'])) $this->rows[] = $row;
                    }
                }
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }

        $user  = (string)($filter['user'] ?? '');
        $group = (string)($filter['group'] ?? '');
        $q     = mb_strtolower(trim((string)($filter['q'] ?? '')), 'UTF-8');

        $rows = [];
        foreach ($this->rows as $row) {
            if ($user !== '' && (string)($row['user'] ?? '') !== $user) {
                continue;
            }
            if ($group !== '' && strpos((string)$row['event'], $group . '.') !== 0) {
                continue;
            }
            if ($q !== '') {
                $hay = mb_strtolower(
                    (string)($row['target'] ?? '') . ' ' . (string)($row['user'] ?? '') . ' ' . (string)$row['event'],
                    'UTF-8'
                );
                if (strpos($hay, $q) === false) {
                    continue;
                }
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * Группы событий для фильтра: префикс => подпись.
     * Подписи переводит вызывающая сторона (в системном слое нет t()).
     *
     * @return array<string, string>
     */
    public static function groups(): array
    {
        return [
            'auth'     => 'Вход и выход',
            'post'     => 'Посты',
            'page'     => 'Страницы',
            'category' => 'Категории',
            'media'    => 'Медиа',
            'user'     => 'Пользователи',
            'theme'    => 'Темы',
            'plugin'   => 'Плагины',
            'settings' => 'Настройки',
            'backup'   => 'Бэкапы',
            'activity' => 'Журнал',
        ];
    }

    /**
     * Подписи событий. Ключ — идентификатор из record().
     *
     * @return array<string, string>
     */
    public static function eventLabels(): array
    {
        return [
            'auth.login'        => 'Вход в панель',
            'auth.logout'       => 'Выход из панели',
            'auth.failed'       => 'Неудачный вход',
            'auth.password_reset' => 'Пароль сменён по ссылке из письма',
            'post.saved'        => 'Пост сохранён',
            'post.deleted'      => 'Пост удалён',
            'post.purged'       => 'Пост удалён окончательно',
            'post.archived'     => 'Пост в архиве',
            'post.unarchived'   => 'Пост из архива',
            'post.restored'     => 'Пост восстановлен из версии',
            'page.saved'        => 'Страница сохранена',
            'page.deleted'      => 'Страница удалена',
            'page.purged'       => 'Страница удалена окончательно',
            'page.restored'     => 'Страница восстановлена из версии',
            'category.saved'    => 'Категория сохранена',
            'category.reordered' => 'Порядок материалов изменён',
            'category.deleted'  => 'Категория удалена',
            'media.uploaded'    => 'Файл загружен',
            'media.deleted'     => 'Файл удалён',
            'media.renamed'     => 'Файл переименован',
            'user.saved'        => 'Пользователь сохранён',
            'user.deleted'      => 'Пользователь удалён',
            'theme.activated'   => 'Тема активирована',
            'theme.installed'   => 'Тема установлена',
            'theme.deleted'     => 'Тема удалена',
            'plugin.enabled'    => 'Плагин включён',
            'plugin.disabled'   => 'Плагин выключен',
            'plugin.installed'  => 'Плагин установлен',
            'plugin.deleted'    => 'Плагин удалён',
            'plugin.settings'   => 'Настройки плагина сохранены',
            'settings.saved'    => 'Настройки сайта сохранены',
            'backup.created'    => 'Бэкап создан',
            'backup.deleted'    => 'Бэкап удалён',
            'activity.cleared'  => 'Журнал очищен',
        ];
    }
}

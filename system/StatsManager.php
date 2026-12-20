<?php
declare(strict_types=1);

/**
 * Лёгкая статистика просмотров (раздел 10.1 ТЗ).
 *
 * Хранение — две части:
 *   1. /cache/stats.php  — агрегат:
 *      ['days' => ['Y-m-d' => ['/path/' => n]], 'uniq' => ['Y-m-d' => [хэш => 1]]];
 *   2. /cache/stats-raw.log — журнал новых просмотров, по строке на просмотр.
 *
 * Почему журнал. Раньше каждый просмотр читал агрегат целиком, менял его и
 * переписывал файл. На заполненном окне (31 день × 500 путей × 5000 хэшей —
 * это ~5 МБ) один просмотр обходился в ~19 мс, причём и при отдаче страницы
 * из полностраничного кэша: кэш экономил рендер темы, а самая дорогая
 * операция запроса оставалась на месте. Плюс параллельные просмотры затирали
 * счётчики друг друга — read-modify-write без блокировки.
 *
 * Теперь просмотр лишь дописывает строку в конец журнала (append) — это O(1)
 * и не требует чтения. Журнал сворачивается в агрегат лениво: при чтении
 * статистики (дашборд) либо когда журнал перерастает LOG_MAX_BYTES.
 *
 * Окно хранения — 31 день (с запасом на самый длинный месяц), старые дни
 * отсекаются при свёртке. На дашборде показывается текущий календарный месяц
 * (с 1-го числа по сегодня) — вызывающий код сам передаёт нужное число дней
 * методам ниже. Каталог /cache/ закрыт от HTTP (.htaccess), наружу файлы
 * не отдаются.
 *
 * Уникальные посетители — БЕЗ cookie и без хранения IP. Считается
 * substr(hmac(IP + User-Agent, секрет дня), 0, 12), где секрет дня — производная
 * от /system/secret.key и календарной даты. Соль меняется каждые сутки, поэтому
 * сопоставить посетителя между днями нельзя даже при доступе к файлу, а по
 * усечённому хэшу нельзя восстановить IP. Следствие, важное для интерпретации:
 * уникальные считаются ТОЛЬКО в пределах дня — сумма за месяц даёт «уникальных
 * в сутки, сложенных по дням», а не число разных людей за месяц.
 */
class StatsManager
{
    /** Хранение (retention): с запасом на месяц из 31 дня */
    public const WINDOW_DAYS = 31;

    /** Не даём одному дню распухнуть от перебора мусорных URL */
    private const MAX_PATHS_PER_DAY = 500;

    /** Потолок хэшей за день: бот-волна не должна раздувать stats.json */
    private const MAX_UNIQUE_PER_DAY = 5000;

    /** Длина усечённого хэша посетителя (48 бит — коллизии единичны на таких объёмах) */
    private const VISITOR_HASH_LEN = 12;

    /**
     * Потолок журнала. При превышении просмотр сам сворачивает его в агрегат —
     * страховка на случай, если статистику долго не открывают. 256 КБ — это
     * примерно 5000 строк, свёртка такого журнала занимает доли секунды.
     */
    private const LOG_MAX_BYTES = 262144;

    private string $base;
    private string $logFile;
    private string $lockFile;

    /**
     * Мемоизация в пределах запроса: дашборд спрашивает статистику 6+ раз
     * (просмотры за месяц, за 7 и 14 дней, топ страниц, уникальные), и раньше
     * каждый вызов читал и разбирал файл заново.
     */
    private ?array $data = null;
    private bool $error = false;

    public function hasError(): bool { return $this->error; }

    public function __construct()
    {
        $root = defined('ROOT_DIR') ? ROOT_DIR : dirname(__DIR__);
        // Guard-файл (см. DataFile)
        $this->base     = $root . '/cache/stats';
        $this->logFile  = $root . '/cache/stats-raw.log';
        $this->lockFile = $root . '/cache/stats.lock';
    }

    /**
     * Засчитать просмотр пути (путь уже нормализован Router-ом).
     *
     * @param string $visitor сырой признак посетителя (IP + User-Agent). В файл
     *                        не попадает — хэшируется солью текущих суток.
     *                        Пустая строка — считаем только просмотр.
     */
    public function track(string $path, string $visitor = ''): void
    {
        if ($path === '' || strlen($path) > 200) {
            return;
        }

        $today = date('Y-m-d');
        $id    = $visitor !== '' ? $this->visitorId($visitor, $today) : '';

        // Табы и переводы строк — разделители формата журнала, в пути их быть
        // не должно; вырезаем, чтобы строка не «разъехалась» на две записи.
        $safePath = str_replace(["\t", "\r", "\n"], '', $path);
        $line     = $today . "\t" . $safePath . "\t" . $id . "\n";

        // Один и тот же замок защищает дозапись и переименование журнала.
        $lock = @fopen($this->lockFile, 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            if ($lock !== false) fclose($lock);
            error_log('deeno stats: cannot lock journal');
            return;
        }
        try {
            clearstatcache();
            $before = (int)@filesize($this->logFile);
            $bytes = @file_put_contents($this->logFile, $line, FILE_APPEND);
            if ($bytes !== strlen($line)) {
                if (is_int($bytes) && $bytes > 0) {
                    $file = @fopen($this->logFile, 'c');
                    if ($file !== false) { @ftruncate($file, $before); fclose($file); }
                }
                error_log('deeno stats: cannot append journal');
                return;
            }
            $this->data = null;
            $large = $before + $bytes > self::LOG_MAX_BYTES;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        if ($large) $this->compact();
    }

    /** Уникальные за окно — сумма ДНЕВНЫХ значений (см. оговорку в шапке класса) */
    public function uniqueVisitors(int $days = self::WINDOW_DAYS): int
    {
        $total = 0;
        foreach ($this->dailyUniques($days) as $n) {
            $total += $n;
        }
        return $total;
    }

    /** Уникальные по дням (включая нулевые) — для графика, от старых к новым */
    public function dailyUniques(int $days = self::WINDOW_DAYS): array
    {
        $uniq = $this->load()['uniq'] ?? [];
        $out  = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $day = date('Y-m-d', strtotime("-$i days"));
            $out[$day] = count($uniq[$day] ?? []);
        }
        return $out;
    }

    /**
     * Идентификатор посетителя в пределах суток: HMAC от IP+UA на секрете дня.
     * Соль привязана к дате, поэтому один и тот же человек в разные дни даёт
     * разные хэши — сквозного отслеживания нет by design.
     */
    private function visitorId(string $visitor, string $day): string
    {
        $salt = hash_hmac('sha256', 'stats-uniq:' . $day, Security::appSecret());
        return substr(hash_hmac('sha256', $visitor, $salt), 0, self::VISITOR_HASH_LEN);
    }

    /** Сумма просмотров за окно */
    public function totalViews(int $days = self::WINDOW_DAYS): int
    {
        return array_sum($this->dailyTotals($days));
    }

    /** Просмотры по дням, включая адреса за пределами детализации. */
    public function dailyTotals(int $days = self::WINDOW_DAYS): array
    {
        $totals = $this->load()['totals'] ?? [];
        $out = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $day = date('Y-m-d', strtotime("-$i days"));
            $out[$day] = (int)($totals[$day] ?? 0);
        }
        return $out;
    }

    /** Топ страниц за окно: ['/path/' => n], по убыванию */
    public function topPages(int $days = self::WINDOW_DAYS, int $limit = 5): array
    {
        $sums = [];
        foreach ($this->window($days) as $paths) {
            foreach ($paths as $path => $n) {
                $sums[$path] = ($sums[$path] ?? 0) + (int)$n;
            }
        }
        arsort($sums);
        return array_slice($sums, 0, $limit, true);
    }

    // ----------------------------------------------------------------

    /**
     * Агрегат со свёрнутым журналом. В пределах запроса читается один раз.
     * Если в журнале есть незасчитанные просмотры — сворачиваем их сейчас,
     * чтобы дашборд показывал свежие числа, а не «до последней свёртки».
     */
    private function load(): array
    {
        if ($this->data !== null) return $this->data;
        clearstatcache();
        if ((int)@filesize($this->logFile) > 0 || (glob($this->logFile . '.*.merging') ?: []) !== []) {
            return $this->data = $this->compact();
        }
        return $this->data = $this->readAggregate() ?? [];
    }

    private function readAggregate(): ?array
    {
        [$data, $path] = DataFile::readWithLegacy($this->base);
        if ($path === null) return ['days' => [], 'uniq' => [], 'totals' => []];
        if (!is_array($data['days'] ?? null) || array_filter($data['days'], fn($day) => !is_array($day)) !== []) {
            $this->error = true;
            error_log('deeno stats: invalid aggregate; journal retained');
            return null;
        }
        if (!is_array($data['uniq'] ?? null)) $data['uniq'] = [];
        if (!is_array($data['totals'] ?? null)) {
            $data['totals'] = array_map('array_sum', $data['days']);
        }
        return $data;
    }

    /** Свёртка сохраняет идентификатор порции вместе с итогом до удаления журнала. */
    private function compact(): array
    {
        $lock = @fopen($this->lockFile, 'c');
        if ($lock === false || !@flock($lock, LOCK_EX)) {
            if ($lock !== false) fclose($lock);
            $this->error = true;
            return $this->readAggregate() ?? [];
        }
        try {
            $data = $this->readAggregate();
            if ($data === null) return [];
            $batches = glob($this->logFile . '.*.merging') ?: [];
            sort($batches, SORT_STRING);
            // Удаляем уже учтённую порцию до публикации следующей отметки.
            foreach ($batches as $key => $batch) {
                if (basename($batch) !== ($data['last_batch'] ?? '')) continue;
                if (!@unlink($batch)) {
                    $this->error = true;
                    return $this->data = $data;
                }
                unset($batches[$key]);
            }
            clearstatcache();
            if ((int)@filesize($this->logFile) > 0) {
                $mine = $this->logFile . '.' . sprintf('%020d', (int)(microtime(true) * 1000000))
                    . '-' . bin2hex(random_bytes(8)) . '.merging';
                if (@rename($this->logFile, $mine)) $batches[] = $mine;
                else $this->error = true;
            }
            foreach ($batches as $batch) {
                $id = basename($batch);
                if (($data['last_batch'] ?? '') !== $id) {
                    $lines = @file($batch, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                    if ($lines === false) { $this->error = true; break; }
                    $next = $data;
                    foreach ($lines as $line) {
                        [$day, $path, $visitor] = array_pad(explode("\t", $line, 3), 3, '');
                        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || $path === '') continue;
                        $next['totals'][$day] = (int)($next['totals'][$day] ?? 0) + 1;
                        if (!isset($next['days'][$day])) $next['days'][$day] = [];
                        if ($visitor !== '' && !isset($next['uniq'][$day][$visitor])
                            && count($next['uniq'][$day] ?? []) < self::MAX_UNIQUE_PER_DAY) {
                            $next['uniq'][$day][$visitor] = 1;
                        }
                        if (isset($next['days'][$day][$path]) || count($next['days'][$day]) < self::MAX_PATHS_PER_DAY) {
                            $next['days'][$day][$path] = (int)($next['days'][$day][$path] ?? 0) + 1;
                        }
                    }
                    foreach (['days', 'uniq', 'totals'] as $key) $next[$key] = $this->prune($next[$key]);
                    $next['last_batch'] = $id;
                    if (!DataFile::writeMigrating($this->base, $next)) {
                        $this->error = true;
                        error_log('deeno stats: aggregate write failed; journal retained');
                        break;
                    }
                    $data = $next;
                }
                if (!@unlink($batch)) {
                    $this->error = true;
                    error_log('deeno stats: processed journal retained');
                    break;
                }
            }
            return $this->data = $data;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Дни внутри окна */
    private function window(int $days): array
    {
        $edge = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));
        return array_filter(
            $this->load()['days'] ?? [],
            fn(string $day) => $day >= $edge,
            ARRAY_FILTER_USE_KEY
        );
    }

    private function prune(array $days): array
    {
        $edge = date('Y-m-d', strtotime('-' . (self::WINDOW_DAYS - 1) . ' days'));
        return array_filter($days, fn(string $d) => $d >= $edge, ARRAY_FILTER_USE_KEY);
    }
}

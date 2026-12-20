<?php
declare(strict_types=1);

/**
 * Безопасность админки: сессии, CSRF-токены, защита от brute-force,
 * токены предпросмотра и восстановления пароля.
 * Правила — раздел 14 ТЗ.
 *
 * Данные (счётчики IP) — в guard-файле /system/security-data.php.
 * Имя с дефисом выбрано сознательно: на case-insensitive ФС (macOS)
 * файл данных "security.php" перезаписал бы класс "Security.php".
 */
class Security
{
    /** Динамический ответ не должен сохраняться в браузере или прокси. */
    public static function preventCaching(): void
    {
        header('Cache-Control: no-store, private');
        header('Vary: *');
        header('X-Accel-Expires: 0');
    }

    private const MAX_ATTEMPTS     = 10;    // неудачных попыток...
    private const ATTEMPT_WINDOW   = 600;   // ...за 10 минут
    private const BLOCK_TIME       = 900;   // блокировка на 15 минут

    /**
     * Второй счётчик — по имени пользователя (лимит выше считается по IP).
     * Нужен против распределённого перебора: ботнет или IPv6-подсеть дают
     * каждому запросу свой адрес, и лимит по IP такую атаку не видит вовсе.
     *
     * Здесь именно ЗАДЕРЖКА, а не блокировка аккаунта. Блокировка была бы
     * подарком атакующему: одна попытка раз в четверть часа — и владелец
     * аккаунта не войдёт никогда. Задержка же тормозит перебор, но живого
     * человека пропускает — он подождёт пару секунд и не заметит.
     *
     * Честная граница: против массово-параллельной атаки задержка помогает
     * ограниченно (каждый запрос ждёт в своём процессе). Она поднимает цену
     * перебора и вместе с лимитом по IP усложняет подбор, но не заменяет
     * длинный пароль. Так и написано в README.
     */
    private const USER_WINDOW     = 900;    // окно счёта по аккаунту: 15 минут
    private const USER_FREE_TRIES = 5;      // столько попыток без задержки
    private const USER_MAX_DELAY  = 3;      // потолок задержки, секунд
    private const SESSION_TIMEOUT  = 3600;  // 1 час неактивности
    private const SESSION_ABSOLUTE = 86400; // жёсткий потолок: 24 часа с момента входа

    /**
     * «Запомнить меня». Потолки сессии выше остаются как есть — долгий вход
     * делает НЕ длинная сессия, а отдельная кука: когда сессия истекла,
     * по ней открывается новая. Так суточный потолок продолжает работать
     * (сессия всё равно умирает), а человек не вводит пароль каждый день.
     *
     * Схема «селектор + валидатор»: в куке лежат оба, в профиле — селектор
     * и sha256 валидатора. Поиск идёт по селектору, сравнение — hash_equals
     * по хешу, поэтому чтение файлов профилей не выдаёт валидатор, а сравнение
     * не зависит от времени. Валидатор одноразовый: при каждом автовходе
     * токен заменяется новым.
     */
    public const  REMEMBER_COOKIE = 'deeno_remember';
    private const REMEMBER_TTL    = 2592000;  // 30 дней
    private const REMEMBER_MAX    = 5;        // столько устройств помним на аккаунт

    private string $securityBase;
    private string $legacyJson;
    private string $logDir;
    private string $sessionDir;

    public function __construct(array $config = [])
    {
        $root = defined('ROOT_DIR') ? ROOT_DIR : dirname(__DIR__);
        $this->securityBase = $root . '/system/security-data';
        $this->legacyJson   = $root . '/system/security.json';
        $this->logDir       = $root . '/system/logs/';
        $this->sessionDir   = $root . '/system/sessions';
    }

    // ----------------------------------------------------------------
    // Сессии
    // ----------------------------------------------------------------

    public function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) return;

        ini_set('session.use_strict_mode', '1');

        // Из админки выбрасывало задолго до нашего таймаута: PHP удаляет файлы
        // сессий по своему session.gc_maxlifetime (по умолчанию 1440 с = 24 мин),
        // а не по SESSION_TIMEOUT. Поднимаем срок до нашего и уводим сессии в
        // собственный каталог: в общем /tmp (типовой save_path на shared-хостинге)
        // файлы подчищает чужой сборщик мусора со своими сроками, и наша
        // настройка там ничего не решает.
        ini_set('session.gc_maxlifetime', (string)self::SESSION_TIMEOUT);
        $this->prepareSessionDir();

        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'secure'   => $this->isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();

        // Таймаут неактивности и абсолютный потолок (раздел 14.1 ТЗ).
        //
        // Привязки к User-Agent здесь БОЛЬШЕ НЕТ (убрана 2026-07-20). Она
        // выбрасывала из админки на ровном месте: эмуляция устройства в DevTools
        // и обновление браузера меняют строку UA — сессия считалась угнанной.
        // Защита при этом почти нулевая: кто сумел забрать httponly-куку, тот
        // подставит и заголовок UA. Сессию держат strict mode, смена ID при
        // входе, httponly+SameSite, таймауты ниже и блокировка перебора.
        if (!empty($_SESSION['user'])) {
            $inactive = time() - (int)($_SESSION['last_activity'] ?? 0);
            $age      = time() - (int)($_SESSION['login_time'] ?? 0);
            if ($inactive > self::SESSION_TIMEOUT || $age > self::SESSION_ABSOLUTE) {
                $this->logout();
            }
        }
        $this->refreshUser();
        $_SESSION['last_activity'] = time();
    }

    /** Данные вошедшего пользователя или null */
    public function currentUser(): ?array
    {
        return $_SESSION['user'] ?? null;
    }

    /** Проверяем права по актуальному профилю, в том числе после ожидания записи. */
    public function refreshUser(): void
    {
        if (empty($_SESSION['user'])) return;
        $key = strtolower((string)($_SESSION['user']['username'] ?? ''));
        $root = defined('ROOT_DIR') ? ROOT_DIR : dirname(__DIR__);
        $user = null;
        if (preg_match('/^[a-z0-9_-]{1,64}$/', $key)) {
            [$user] = DataFile::readWithLegacy($root . '/users/' . $key);
        }
        if (!$user || empty($user['active']) || !in_array($user['role'] ?? '', ['admin', 'editor', 'author'], true)
            || (int)($user['password_changed_at'] ?? 0) > (int)($_SESSION['login_time'] ?? 0)
            || (string)($user['auth_version'] ?? '') !== (string)($_SESSION['auth_version'] ?? '')
            || (isset($_SESSION['password_hash']) && !hash_equals($_SESSION['password_hash'], hash('sha256', (string)($user['password'] ?? ''))))) {
            $this->logout();
            $this->sendRememberCookie('', time() - 3600);
            unset($_COOKIE[self::REMEMBER_COOKIE]);
            return;
        }
        $_SESSION['user']['role'] = $user['role'];
        $_SESSION['user']['display_name'] = (string)($user['display_name'] ?? $key);
        $_SESSION['user_role'] = $user['role'];
        $_SESSION['password_hash'] = hash('sha256', (string)($user['password'] ?? ''));
        $_SESSION['auth_version'] = (string)($user['auth_version'] ?? '');
    }

    /** Зафиксировать вход: новая сессия, данные пользователя */
    public function loginUser(array $user): void
    {
        session_regenerate_id(true);
        $_SESSION['user'] = [
            'username'     => (string)($user['username'] ?? ''),
            'display_name' => (string)($user['display_name'] ?? $user['username'] ?? ''),
            'role'         => (string)($user['role'] ?? 'author'),
        ];
        $_SESSION['last_activity'] = time();
        $_SESSION['login_time']    = time();
        $_SESSION['password_hash'] = hash('sha256', (string)($user['password'] ?? ''));
        $_SESSION['auth_version'] = (string)($user['auth_version'] ?? '');
        // user_role читает Router для режима обслуживания
        $_SESSION['user_role'] = $_SESSION['user']['role'];
    }

    public function logout(): void
    {
        unset($_SESSION['user'], $_SESSION['user_role'], $_SESSION['csrf'], $_SESSION['login_time'], $_SESSION['password_hash'], $_SESSION['auth_version']);
        session_regenerate_id(true);
    }

    // ----------------------------------------------------------------
    // «Запомнить меня»
    // ----------------------------------------------------------------

    /**
     * Выдать токен долгого входа и положить его в куку.
     * Возвращает строку куки — тестам и вызывающему коду она нужна отдельно
     * от setcookie(), которого в CLI и после вывода не существует.
     */
    public function rememberUser(array $user): string
    {
        $cookie = $this->issueRememberToken((string)($user['username'] ?? ''));
        if ($cookie !== '') {
            $this->sendRememberCookie($cookie, time() + self::REMEMBER_TTL);
        }
        return $cookie;
    }

    /**
     * Записать новый токен в профиль. Возвращает значение для куки
     * («селектор:валидатор») или '' — если пользователя нет или профиль
     * не пишется.
     */
    public function issueRememberToken(string $username): string
    {
        $key = $this->userKey($username);
        if ($key === '') {
            return '';
        }
        $selector  = bin2hex(random_bytes(9));
        $validator = bin2hex(random_bytes(32));
        $token = [
            'selector' => $selector,
            'hash'     => hash('sha256', $validator),
            'created'  => time(),
            'expires'  => time() + self::REMEMBER_TTL,
        ];

        $root = defined('ROOT_DIR') ? ROOT_DIR : dirname(__DIR__);
        $ok = DataFile::update($root . '/users/' . $key, function (array $user) use ($token): array|false {
            if (empty($user['active'])) return false;
            $tokens = $this->pruneTokens((array)($user['remember'] ?? []));
            $tokens[] = $token;
            // Держим только последние REMEMBER_MAX устройств: список в профиле
            // не должен расти бесконечно от каждого входа с новой машины
            $user['remember'] = array_slice($tokens, -self::REMEMBER_MAX);
            return $user;
        });

        return $ok ? $selector . ':' . $validator : '';
    }

    /**
     * Чей это токен. Возвращает логин или null — токена нет, он просрочен
     * или подделан. Сам вход не выполняет и токен не трогает.
     */
    public function rememberTokenOwner(string $cookie): ?string
    {
        [$selector, $validator] = $this->splitRememberCookie($cookie);
        if ($selector === '') {
            return null;
        }
        $root = defined('ROOT_DIR') ? ROOT_DIR : dirname(__DIR__);
        foreach (glob($root . '/users/*.{php,json}', GLOB_BRACE) ?: [] as $file) {
            $username = pathinfo($file, PATHINFO_FILENAME);
            [$user] = DataFile::readWithLegacy($root . '/users/' . $username);
            if (!is_array($user) || empty($user['active'])) {
                continue;
            }
            foreach ((array)($user['remember'] ?? []) as $token) {
                if (!is_array($token) || (string)($token['selector'] ?? '') !== $selector) {
                    continue;
                }
                if ((int)($token['expires'] ?? 0) <= time()) {
                    return null;
                }
                // hash_equals, а не ===: сравнение не должно зависеть от того,
                // на каком символе разошлись строки
                return hash_equals((string)($token['hash'] ?? ''), hash('sha256', $validator))
                    ? (string)($user['username'] ?? $username)
                    : null;
            }
        }
        return null;
    }

    /** Убрать один токен (по куке) или все токены пользователя */
    public function revokeRememberToken(string $username, string $cookie = ''): void
    {
        $key = $this->userKey($username);
        if ($key === '') {
            return;
        }
        [$selector] = $this->splitRememberCookie($cookie);
        $root = defined('ROOT_DIR') ? ROOT_DIR : dirname(__DIR__);
        DataFile::update($root . '/users/' . $key, function (array $user) use ($selector): array|false {
            if ($user === []) return false;
            $tokens = $this->pruneTokens((array)($user['remember'] ?? []));
            if ($selector !== '') {
                $tokens = array_values(array_filter(
                    $tokens,
                    fn(array $t) => (string)($t['selector'] ?? '') !== $selector
                ));
            } else {
                $tokens = [];   // «выйти на всех устройствах»
            }
            $user['remember'] = $tokens;
            return $user;
        });
    }

    /**
     * Попытка войти по куке. Возвращает данные пользователя или null.
     * Токен одноразовый: успешный вход сразу заменяет его новым, а неудачный
     * гасит куку — браузер не будет носить мусор ещё месяц.
     */
    public function loginFromCookie(UserManager $users): ?array
    {
        $cookie = (string)($_COOKIE[self::REMEMBER_COOKIE] ?? '');
        if ($cookie === '') {
            return null;
        }
        if (!SiteLock::acquire()) return null;
        try {
            $username = $this->rememberTokenOwner($cookie);
            if ($username === null) {
                $this->sendRememberCookie('', time() - 3600);
                return null;
            }
            $user = $users->find($username);
            if ($user === null || empty($user['active'])) {
                $this->sendRememberCookie('', time() - 3600);
                return null;
            }

            $this->revokeRememberToken($username, $cookie);
            $this->loginUser($user);
            $fresh = $this->issueRememberToken($username);
            $this->sendRememberCookie($fresh, $fresh !== '' ? time() + self::REMEMBER_TTL : time() - 3600);

            return $user;
        } finally {
            SiteLock::release();
        }
    }

    /** Забыть это устройство: убрать токен из профиля и погасить куку */
    public function forgetRemembered(string $username): void
    {
        $cookie = (string)($_COOKIE[self::REMEMBER_COOKIE] ?? '');
        if ($cookie !== '') {
            $this->revokeRememberToken($username, $cookie);
        }
        $this->sendRememberCookie('', time() - 3600);
    }

    /** @param array $tokens @return array живые токены, мусор отброшен */
    private function pruneTokens(array $tokens): array
    {
        $now = time();
        return array_values(array_filter($tokens, static fn($t) =>
            is_array($t)
            && (string)($t['selector'] ?? '') !== ''
            && (string)($t['hash'] ?? '') !== ''
            && (int)($t['expires'] ?? 0) > $now));
    }

    /** @return array{0: string, 1: string} селектор и валидатор из куки */
    private function splitRememberCookie(string $cookie): array
    {
        $parts = explode(':', $cookie, 2);
        $selector  = preg_match('/^[a-f0-9]{18}$/', $parts[0] ?? '') === 1 ? $parts[0] : '';
        $validator = preg_match('/^[a-f0-9]{64}$/', $parts[1] ?? '') === 1 ? $parts[1] : '';
        return $selector !== '' && $validator !== '' ? [$selector, $validator] : ['', ''];
    }

    private function sendRememberCookie(string $value, int $expires): void
    {
        if (headers_sent()) {
            return;
        }
        setcookie(self::REMEMBER_COOKIE, $value, [
            'expires'  => $expires,
            'path'     => '/',
            'secure'   => $this->isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        if ($value === '') {
            unset($_COOKIE[self::REMEMBER_COOKIE]);
        } else {
            $_COOKIE[self::REMEMBER_COOKIE] = $value;
        }
    }

    public function isHttps(): bool
    {
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443;
    }

    /**
     * Свой каталог сессий /system/sessions (0700, закрыт от HTTP как /cache/).
     * Если создать или писать в него нельзя (жёсткие права на хостинге) —
     * молча остаёмся на системном save_path: сессии тогда живут меньше, но
     * админка работает.
     */
    private function prepareSessionDir(): void
    {
        if (!is_dir($this->sessionDir)) {
            @mkdir($this->sessionDir, 0700, true);
        }
        if (!is_dir($this->sessionDir) || !is_writable($this->sessionDir)) {
            return;
        }

        $guard = $this->sessionDir . '/.htaccess';
        if (!is_file($guard)) {
            @file_put_contents(
                $guard,
                "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n"
                . "<IfModule !mod_authz_core.c>\n  Order Allow,Deny\n  Deny from all\n</IfModule>\n"
            );
        }

        session_save_path($this->sessionDir);
    }

    // ----------------------------------------------------------------
    // CSRF
    // ----------------------------------------------------------------

    public function csrfToken(): string
    {
        if (empty($_SESSION['csrf'])) {
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf'];
    }

    /** Скрытое поле для формы */
    public function csrfField(): string
    {
        return '<input type="hidden" name="csrf" value="'
            . htmlspecialchars($this->csrfToken(), ENT_QUOTES, 'UTF-8') . '">';
    }

    public function verifyCsrf(?string $token): bool
    {
        return is_string($token)
            && !empty($_SESSION['csrf'])
            && hash_equals($_SESSION['csrf'], $token);
    }

    // ----------------------------------------------------------------
    // Brute-force (раздел 14.2 ТЗ)
    // ----------------------------------------------------------------

    public function isBlocked(string $ip): bool
    {
        $data  = $this->loadSecurityData();
        $entry = $data['ips'][$ip] ?? null;
        return $entry !== null && ($entry['blocked_until'] ?? 0) > time();
    }

    /** Секунд до снятия блокировки */
    public function blockRemaining(string $ip): int
    {
        $data = $this->loadSecurityData();
        return max(0, (int)($data['ips'][$ip]['blocked_until'] ?? 0) - time());
    }

    /**
     * Зарегистрировать неудачный вход. Возвращает true, если IP теперь заблокирован.
     *
     * Чтение и запись идут под блокировкой (DataFile::update): перебор — это
     * как раз поток параллельных запросов, и без неё попытки затирали друг
     * друга, а счётчик рос медленнее реального числа обращений.
     */
    public function registerFailure(string $ip, string $username): bool
    {
        $now     = time();
        $blocked = false;
        $user    = $this->userKey($username);

        DataFile::update($this->securityBase, function (array $data) use ($ip, $user, $now, &$blocked): array {
            $attempts   = $data['ips'][$ip]['attempts'] ?? [];
            $attempts   = array_values(array_filter($attempts, fn($t) => $t > $now - self::ATTEMPT_WINDOW));
            $attempts[] = $now;

            $entry = ['attempts' => $attempts];
            if (count($attempts) >= self::MAX_ATTEMPTS) {
                $entry['blocked_until'] = $now + self::BLOCK_TIME;
            }
            $data['ips'][$ip] = $entry;
            $blocked = isset($entry['blocked_until']);

            // Счётчик по аккаунту — источник задержки в loginDelay().
            // Пишется и для несуществующих логинов: иначе разница в поведении
            // подсказывала бы, какие имена в системе есть.
            if ($user !== '') {
                $tries = array_values(array_filter(
                    (array)($data['users'][$user] ?? []),
                    fn($t) => $t > $now - self::USER_WINDOW
                ));
                $tries[] = $now;
                $data['users'][$user] = $tries;
            }

            return $this->pruneSecurityData($data);
        });

        $this->logFailure($ip, $username);

        return $blocked;
    }

    /**
     * Успешный вход обнуляет оба счётчика: и по адресу, и по аккаунту —
     * иначе владелец, вспомнивший пароль с шестой попытки, продолжал бы
     * ждать задержку до конца окна.
     */
    public function clearFailures(string $ip, string $username = ''): void
    {
        $user = $this->userKey($username);
        DataFile::update($this->securityBase, function (array $data) use ($ip, $user): array {
            unset($data['ips'][$ip]);
            if ($user !== '') {
                unset($data['users'][$user]);
            }
            return $this->pruneSecurityData($data);
        });
    }

    /**
     * Сколько секунд подождать перед проверкой пароля для этого логина.
     * 0 — пока попыток мало. Дальше растёт на секунду за попытку до потолка.
     *
     * Считать нужно ДО проверки пароля и одинаково для существующих и
     * несуществующих логинов, иначе время ответа выдаёт, какие имена заведены.
     */
    public function loginDelay(string $username): int
    {
        $user = $this->userKey($username);
        if ($user === '') return 0;

        $now   = time();
        $data  = $this->loadSecurityData();
        $tries = array_filter(
            (array)($data['users'][$user] ?? []),
            fn($t) => $t > $now - self::USER_WINDOW
        );

        $extra = count($tries) - self::USER_FREE_TRIES;
        return $extra <= 0 ? 0 : min(self::USER_MAX_DELAY, $extra);
    }

    /** Ключ счётчика по аккаунту: логин в нижнем регистре, только допустимые символы */
    private function userKey(string $username): string
    {
        $key = strtolower(trim($username));
        return preg_match('/^[a-z0-9_-]{1,64}$/', $key) === 1 ? $key : '';
    }

    public function clientIp(): string
    {
        return (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    // ----------------------------------------------------------------
    // Секрет приложения и токены предпросмотра
    // ----------------------------------------------------------------

    /**
     * Секрет приложения: создаётся один раз в /system/secret.key.
     *
     * Если файл не удаётся записать (жёсткие права на хостинге), секрет
     * генерировался бы заново на каждый запрос — и молча ломались бы все
     * подписи: ссылки восстановления пароля, ссылки предпросмотра, суточные
     * хэши уникальных посетителей. Симптом со стороны — «ссылка из письма
     * не работает», причину искать негде. Поэтому неудача записи попадает
     * в лог, а на дашборде появляется пункт чек-листа (см. secretKeyOk()).
     */
    public static function appSecret(): string
    {
        $root = defined('ROOT_DIR') ? ROOT_DIR : dirname(__DIR__);
        $file = $root . '/system/secret.key';
        $secret = is_file($file) ? trim((string)@file_get_contents($file)) : '';
        if ($secret !== '') {
            return $secret;
        }

        $secret = bin2hex(random_bytes(32));
        if (@file_put_contents($file, $secret, LOCK_EX) === false) {
            $logDir = $root . '/system/logs/';
            if (!is_dir($logDir)) {
                @mkdir($logDir, 0755, true);
            }
            @file_put_contents(
                $logDir . 'error.log',
                sprintf("[%s] CANNOT WRITE %s — ссылки сброса пароля и предпросмотра работать не будут\n",
                    date('Y-m-d H:i:s'), $file),
                FILE_APPEND | LOCK_EX
            );
            return $secret;
        }
        // Секрет подписывает токены — читать его посторонним ни к чему
        @chmod($file, 0600);

        return $secret;
    }

    /**
     * Сохранён ли секрет на диске. false — каждый запрос генерирует новый,
     * то есть подписанные ссылки живут ровно один запрос. Для чек-листа
     * безопасности на дашборде.
     */
    public static function secretKeyOk(): bool
    {
        $root = defined('ROOT_DIR') ? ROOT_DIR : dirname(__DIR__);
        $file = $root . '/system/secret.key';
        return is_file($file) && trim((string)@file_get_contents($file)) !== '';
    }

    /** Срок жизни ссылки предпросмотра: 72 часа */
    public const PREVIEW_TTL = 259200;

    /**
     * Токен секретной ссылки предпросмотра.
     * Подписывает и файл, и время истечения — подделать exp в URL нельзя.
     */
    public static function previewToken(string $postFile, int $expires): string
    {
        return hash_hmac('sha256', 'preview:' . $postFile . ':' . $expires, self::appSecret());
    }

    public static function verifyPreviewToken(string $postFile, string $token, int $expires): bool
    {
        return $token !== ''
            && $expires > time()
            && hash_equals(self::previewToken($postFile, $expires), $token);
    }

    // ----------------------------------------------------------------
    // Восстановление пароля
    // ----------------------------------------------------------------

    /** Срок жизни ссылки восстановления: 30 минут */
    public const RESET_TTL = 1800;

    /**
     * Токен сброса пароля. В подпись входит фрагмент текущего хеша:
     * после смены пароля старая ссылка перестаёт работать сама собой.
     */
    public static function resetToken(string $username, int $expires, string $passwordHash): string
    {
        $data = 'reset:' . strtolower($username) . ':' . $expires . ':' . substr(sha1($passwordHash), 0, 16);
        return hash_hmac('sha256', $data, self::appSecret());
    }

    public static function verifyResetToken(string $username, int $expires, string $passwordHash, string $token): bool
    {
        return $token !== ''
            && $expires > time()
            && hash_equals(self::resetToken($username, $expires, $passwordHash), $token);
    }

    /** Не больше 3 писем сброса за 15 минут с одного IP */
    public function allowPasswordReset(string $ip): bool
    {
        $data = $this->loadSecurityData();
        $ts   = array_filter((array)($data['reset'][$ip] ?? []), fn($t) => $t > time() - 900);
        return count($ts) < 3;
    }

    public function registerPasswordReset(string $ip): void
    {
        DataFile::update($this->securityBase, function (array $data) use ($ip): array {
            $ts   = array_values(array_filter((array)($data['reset'][$ip] ?? []), fn($t) => $t > time() - 900));
            $ts[] = time();
            $data['reset'][$ip] = $ts;
            return $this->pruneSecurityData($data);
        });
    }

    // ----------------------------------------------------------------

    private function loadSecurityData(): array
    {
        [$data] = DataFile::readWithLegacy($this->securityBase);
        if ($data === null && is_file($this->legacyJson)) {
            $data = DataFile::read($this->legacyJson);
        }
        return is_array($data) ? $data + ['ips' => []] : ['ips' => []];
    }

    /**
     * Убрать протухшие записи, чтобы файл не рос бесконечно.
     * Только преобразование данных — запись делает DataFile::update()
     * под блокировкой, вызывающий код передаёт результат ему.
     */
    private function pruneSecurityData(array $data): array
    {
        $now = time();
        foreach ((array)($data['ips'] ?? []) as $ip => $entry) {
            $active  = array_filter((array)($entry['attempts'] ?? []), fn($t) => $t > $now - self::ATTEMPT_WINDOW);
            $blocked = ($entry['blocked_until'] ?? 0) > $now;
            if (empty($active) && !$blocked) {
                unset($data['ips'][$ip]);
            }
        }
        foreach ((array)($data['reset'] ?? []) as $ip => $ts) {
            $fresh = array_filter((array)$ts, fn($t) => $t > $now - 900);
            if (empty($fresh)) {
                unset($data['reset'][$ip]);
            }
        }
        // Счётчики по аккаунтам живут своё окно (15 минут), затем исчезают:
        // список логинов не должен копиться в файле дольше необходимого
        foreach ((array)($data['users'] ?? []) as $user => $ts) {
            $fresh = array_values(array_filter((array)$ts, fn($t) => $t > $now - self::USER_WINDOW));
            if (empty($fresh)) {
                unset($data['users'][$user]);
            } else {
                $data['users'][$user] = $fresh;
            }
        }
        if (is_file($this->legacyJson)) {
            @unlink($this->legacyJson);
        }
        return $data + ['ips' => []];
    }

    private function logFailure(string $ip, string $username): void
    {
        if (!is_dir($this->logDir)) {
            @mkdir($this->logDir, 0755, true);
        }
        $file = $this->logDir . 'login.log';

        // Ротация: при 1 МБ текущий лог уходит в login.log.1 (старый архив затирается)
        if (is_file($file) && (int)@filesize($file) > 1048576) {
            @rename($file, $this->logDir . 'login.log.1');
        }

        $line = sprintf("[%s] FAILED LOGIN ip=%s user=%s\n", date('Y-m-d H:i:s'), $ip, $username);
        @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
    }
}

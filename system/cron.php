<?php
declare(strict_types=1);

/**
 * Плановые задачи deeno для системного крона.
 *
 * Запуск (путь к PHP на shared-хостингах обычно свой, см. панель хостинга):
 *   0 4 * * *  /usr/bin/php /home/user/site/system/cron.php
 *
 * Автобэкап по расписанию и очистка устаревших HTML-копий. Без крона он
 * тоже работает: панель проверяет расписание при заходе на «Обзор». Крон
 * лучше тем, что не заставляет ждать человека и срабатывает, даже если в
 * панель месяц никто не заходил.
 *
 * Файл лежит в /system/, закрытом от HTTP через .htaccess, и вдобавок
 * отказывается работать не из командной строки: на nginx без нашего конфига
 * .htaccess не применяется, и один этот запрет остаётся.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("deeno cron: command line only.\n");
}

define('ROOT_DIR', dirname(__DIR__));
spl_autoload_register(function (string $class): void {
    $file = ROOT_DIR . '/system/' . $class . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

require_once ROOT_DIR . '/system/version.php';

[$config] = DataFile::readWithLegacy(ROOT_DIR . '/config');
if (!is_array($config) || $config === []) {
    fwrite(STDERR, "deeno cron: config not found — is deeno installed?\n");
    exit(1);
}
if (!empty($config['timezone'])) {
    date_default_timezone_set((string)$config['timezone']);
}

(new CacheManager($config))->pruneStalePages();
TrashManager::prune();
MaterialDraft::prune();
InquiryManager::prune();
$backups = new BackupManager($config);
$result  = $backups->runScheduled();

if (isset($result['file'])) {
    echo '[' . date('Y-m-d H:i:s') . "] backup created: {$result['file']}\n";
    exit(0);
}
if (isset($result['error'])) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . "] backup failed: {$result['error']}\n");
    exit(1);
}
// Не пора — молчим: крон каждый день, а бэкап, скажем, раз в неделю
exit(0);

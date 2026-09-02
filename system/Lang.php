<?php
declare(strict_types=1);

/**
 * Локализация интерфейса админки (gettext-стиль).
 * Ключ — исходная строка на русском; перевод берётся из /system/lang/<код>.json.
 * Нет перевода — возвращается исходная строка, интерфейс не ломается.
 */
class Lang
{
    private array $map = [];

    public function __construct(string $langCode)
    {
        $langCode = preg_replace('/[^a-z]/', '', strtolower($langCode)) ?: 'ru';
        $root = defined('ROOT_DIR') ? ROOT_DIR : dirname(__DIR__);
        $file = $root . '/system/lang/' . $langCode . '.json';

        if (is_file($file)) {
            $map = json_decode((string)@file_get_contents($file), true);
            if (is_array($map)) {
                $this->map = $map;
            }
        }
    }

    public function get(string $source): string
    {
        $t = $this->map[$source] ?? $source;
        return is_string($t) ? $t : $source;
    }

    /**
     * Название месяца для заголовка архива (/2026/09/).
     *
     * Свой список, а не strftime: та функция объявлена устаревшей в PHP 8.1,
     * а IntlDateFormatter требует расширения intl, которого на shared-хостинге
     * может не быть. Языков в deeno два, поэтому список короткий.
     */
    public static function monthName(int $month, string $langCode = 'ru'): string
    {
        $names = [
            'ru' => ['Январь', 'Февраль', 'Март', 'Апрель', 'Май', 'Июнь',
                     'Июль', 'Август', 'Сентябрь', 'Октябрь', 'Ноябрь', 'Декабрь'],
            'en' => ['January', 'February', 'March', 'April', 'May', 'June',
                     'July', 'August', 'September', 'October', 'November', 'December'],
        ];
        $list = $names[$langCode] ?? $names['ru'];
        return $list[$month - 1] ?? '';
    }

    /**
     * Перевод вне админки: классы вроде PostController/ThemeInstaller работают и
     * без неё (тесты, CLI), где функции t() не существует. Тогда возвращается
     * исходная русская строка — так же, как при отсутствующем переводе.
     */
    public static function t(string $source): string
    {
        $lang = $GLOBALS['ffcLang'] ?? null;
        return $lang instanceof self ? $lang->get($source) : $source;
    }
}

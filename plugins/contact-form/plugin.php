<?php
declare(strict_types=1);

defined('ROOT_DIR') or exit;
define('DEENO_CONTACT_FORM', true);

$contactLang = new Lang((string)($config['language'] ?? 'ru'));
$contactT = static fn(string $text): string => htmlspecialchars($contactLang->get($text), ENT_QUOTES, 'UTF-8');
$contactEndpoint = '/_contact-form/submit/';
$contactAssets = '/plugins/contact-form/';
Hooks::add('post.content', static function (string $html) use ($contactT, $contactEndpoint, $contactAssets): string {
    if (!preg_match('~<p>\s*\[contact-form\]\s*</p>~', $html)) return $html;
    static $assetsAdded = false;
    $assets = '';
    if (!$assetsAdded) {
        $css = AssetVersion::url($contactAssets . 'style.css', __DIR__ . '/style.css');
        $js = AssetVersion::url($contactAssets . 'form.js', __DIR__ . '/form.js');
        $assets = '<link rel="stylesheet" href="' . htmlspecialchars($css, ENT_QUOTES, 'UTF-8') . '">'
            . '<script defer src="' . htmlspecialchars($js, ENT_QUOTES, 'UTF-8') . '"></script>';
        $assetsAdded = true;
    }
    $form = '<form class="deeno-contact" action="' . $contactEndpoint . '" method="post" data-contact-form>'
        . '<label>' . $contactT('Имя') . '<input name="name" autocomplete="name" required maxlength="120"></label>'
        . '<label>Email<input type="email" name="email" autocomplete="email" required maxlength="254"></label>'
        . '<label>' . $contactT('Сообщение') . '<textarea name="message" rows="5" required maxlength="5000"></textarea></label>'
        . '<div hidden><label>Website<input name="website" tabindex="-1" autocomplete="off"></label></div>'
        . '<button type="submit">' . $contactT('Отправить') . '</button>'
        . '<p class="deeno-contact__status" role="status" aria-live="polite" hidden></p></form>';
    return $assets . (preg_replace_callback('~<p>\s*\[contact-form\]\s*</p>~', static fn(): string => $form, $html) ?? $html);
});

PluginManager::route('_contact-form/submit', static function () use ($config, $contactLang): void {
    Security::preventCaching();
    header('Content-Type: application/json; charset=utf-8');
    $respond = static function (int $status, string $message) use ($contactLang): void {
        http_response_code($status);
        echo json_encode(['message' => $contactLang->get($message)], JSON_UNESCAPED_UNICODE);
    };
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        $respond(405, 'Метод не поддерживается.');
        return;
    }
    if (!empty($config['demo_mode'])) {
        $respond(403, 'В демо-режиме это действие отключено.');
        return;
    }
    $url = parse_url((string)($config['site_url'] ?? ''));
    $expectedOrigin = isset($url['scheme'], $url['host'])
        ? $url['scheme'] . '://' . $url['host'] . (isset($url['port']) ? ':' . $url['port'] : '') : '';
    if ($expectedOrigin === '' || !hash_equals($expectedOrigin, (string)($_SERVER['HTTP_ORIGIN'] ?? ''))) {
        $respond(403, 'Доступ запрещён');
        return;
    }
    if (!empty($_POST['website'])) {
        $respond(200, 'Спасибо! Заявка отправлена.');
        return;
    }
    $name = is_string($_POST['name'] ?? null) ? trim($_POST['name']) : '';
    $email = is_string($_POST['email'] ?? null) ? trim($_POST['email']) : '';
    $message = is_string($_POST['message'] ?? null) ? trim($_POST['message']) : '';
    if ($name === '' || mb_strlen($name) > 120 || strlen($email) > 254
        || !filter_var($email, FILTER_VALIDATE_EMAIL) || $message === '' || mb_strlen($message) > 5000) {
        $respond(422, 'Проверьте заполнение формы.');
        return;
    }
    // Короткое окно с ограничением на один источник и сайт в целом. IP не сохраняется.
    $key = hash_hmac('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? ''), Security::appSecret());
    $now = time();
    $limited = false;
    $allowed = DataFile::update(ROOT_DIR . '/system/inquiry-rate', static function (array $data) use ($key, $now, &$limited): array|false {
        $data = array_filter($data, static fn($timestamps): bool => is_array($timestamps));
        foreach ($data as $source => $times) {
            $data[$source] = array_values(array_filter($times, static fn($time): bool => is_int($time) && $time > $now - 600));
            if ($data[$source] === []) unset($data[$source]);
        }
        if (count($data[$key] ?? []) >= 3 || array_sum(array_map('count', $data)) >= 30) {
            $limited = true;
            return false;
        }
        $data[$key][] = $now;
        return $data;
    });
    if (!$allowed) {
        $respond($limited ? 429 : 503, $limited ? 'Слишком много заявок. Попробуйте позже.' : 'Не удалось отправить заявку. Попробуйте позже.');
        return;
    }
    $id = InquiryManager::create(['name' => $name, 'email' => $email, 'message' => $message]);
    if ($id === null) {
        $respond(503, 'Не удалось отправить заявку. Попробуйте позже.');
        return;
    }
    InquiryManager::prune();
    $recipient = trim((string)PluginManager::setting('contact-form', 'recipient'));
    if ($recipient !== '' && filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        $body = $contactLang->get('Имя') . ": $name\nEmail: $email\n\n$message";
        if (Mailer::send($config, $recipient, $contactLang->get('Новая заявка'), $body)) {
            InquiryManager::notified($id);
        }
    }
    $respond(200, 'Спасибо! Заявка отправлена.');
});
